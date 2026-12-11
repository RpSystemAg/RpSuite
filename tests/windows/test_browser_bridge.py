import json
import queue
import subprocess
import sys
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

sys.path.insert(0, str(Path(__file__).resolve().parent))
from rp_local_agent.browser_bridge import BridgeError, BrowserBridgeManager, PendingExtensionCommand, websocket_accept


PROFILE = "11111111-1111-4111-8111-111111111111"
EPOCH = "22222222-2222-4222-8222-222222222222"
EXTENSION = "a" * 32


class Peer:
    def __init__(self, hold_teardown=None):
        self.closed = False
        self.incoming = queue.Queue()
        self.outgoing = queue.Queue()
        self.hold_teardown = hold_teardown

    def close(self, *_):
        if not self.closed:
            self.closed = True
            self.incoming.put(None)

    def recv(self):
        value = self.incoming.get(timeout=3)
        if value is None and self.hold_teardown:
            self.hold_teardown.wait(3)
        return value

    def send_text(self, data):
        self.outgoing.put(data)

    def hello(self, **changes):
        message = {"method":"rpsuite.hello","params":{
            "profile_instance_id":PROFILE,"extension_id":EXTENSION,
            "protocol_version":2,"hello_ack_version":1,
            "connection_epoch":EPOCH,"extension_version":"2.0.9",
            **changes,
        }}
        self.incoming.put(json.dumps(message))


class BrowserBridgeTests(unittest.TestCase):
    def setUp(self):
        manager = BrowserBridgeManager("127.0.0.1", 18777)
        self.info = manager.bootstrap(f"chrome-extension://{EXTENSION}", {
            "profile_instance_id":PROFILE,"extension_id":EXTENSION,
            "browser_family":"chrome","hello_ack_version":1,
        })
        self.session = manager.get(self.info["browser_session_id"])

    def connect(self, peer, **kwargs):
        errors = []

        def serve():
            try:
                self.session.connect_extension(peer, **kwargs)
            except Exception as error:
                errors.append(error)

        thread = threading.Thread(target=serve)
        thread.start()
        self.addCleanup(lambda: thread.join(4))
        self.addCleanup(peer.close)
        return thread, errors

    def test_correlated_ack_and_status(self):
        self.assertEqual(self.info.get("hello_ack_version"), 1)
        peer = Peer()
        self.connect(peer, hello_ack_version=1)
        peer.hello()
        ack = peer.outgoing.get(timeout=2)
        self.assertEqual(ack["method"], "rpsuite.hello_ack")
        self.assertEqual(ack["params"]["connection_epoch"], EPOCH)
        self.assertEqual(ack["params"]["browser_session_id"], self.session.session_id)
        self.assertTrue(self.session.wait_ready(2))
        self.assertEqual(self.session.public_status()["extension_version"], "2.0.9")

    def test_resolution_after_ack_waits_for_committed_readiness(self):
        finish_ack = threading.Event()
        started = threading.Event()
        finished = threading.Event()
        results = []

        class AckPeer(Peer):
            def send_text(self, data):
                super().send_text(data)
                if data.get("method") == "rpsuite.hello_ack":
                    if not finish_ack.wait(3):
                        raise TimeoutError("test did not release the ACK")

        def resolve():
            started.set()
            try:
                results.append(self.session.manager.resolve())
            except Exception as error:
                results.append(error)
            finally:
                finished.set()

        peer = AckPeer()
        _, errors = self.connect(peer, hello_ack_version=1)
        peer.hello()
        self.assertEqual(peer.outgoing.get(timeout=2)["method"], "rpsuite.hello_ack")
        observer = threading.Thread(target=resolve)
        observer.start()
        try:
            self.assertTrue(started.wait(2))
            self.assertFalse(finished.wait(0.1), "an acknowledged peer was resolved before readiness was committed")
        finally:
            finish_ack.set()
            observer.join(3)
        self.assertEqual(results, [self.session])
        self.assertFalse(errors)

    def test_displaced_socket_teardown_keeps_replacement_pending(self):
        leave = threading.Event()
        older = Peer(hold_teardown=leave)
        previous, previous_errors = self.connect(older)
        older.hello(hello_ack_version=0, connection_epoch="")
        self.assertTrue(self.session.wait_ready(2))

        newer = Peer()
        _, newer_errors = self.connect(newer, hello_ack_version=1)
        newer.hello()
        newer.outgoing.get(timeout=2)
        self.assertTrue(self.session.wait_ready(2))
        pending = PendingExtensionCommand()
        with self.session._lock:
            self.session._pending[10] = pending
        leave.set()
        previous.join(2)
        self.assertFalse(previous.is_alive())
        self.assertFalse(pending.event.is_set(), "old teardown completed the replacement command")
        self.assertFalse(previous_errors)
        self.assertFalse(newer_errors)

    def test_wrong_negotiation_never_becomes_ready(self):
        peer = Peer()
        thread, errors = self.connect(peer, hello_ack_version=1)
        peer.hello(hello_ack_version=0)
        thread.join(2)
        self.assertFalse(self.session.ready)
        self.assertIsInstance(errors[0], BridgeError)

    def test_virtual_target_identity_sessions_are_read_only_and_owned(self):
        from rp_local_agent.browser_bridge import BrowserModel,TabSession
        forwarded=[]
        model=BrowserModel(lambda method,args:forwarded.append((method,args)))
        model.add_known_tab({"id":17})
        model._tab_sessions[17]=TabSession(17,"root-tab-17",{"targetId":"allowed","type":"page","url":"https://fixture.invalid"})
        model.connect_over_cdp(lambda msg:None)
        def request(method,params=None,session_id=None):
            data={"id":1,"method":method,"params":params or {}}
            if session_id:data["sessionId"]=session_id
            return self.session._handle_cdp_command(data,model)
        self.assertEqual(request("Target.getTargetInfo")["result"],{})
        self.assertIn("error",request("Target.getTargetInfo",{"targetId":"forbidden"}))
        browser=request("Target.attachToBrowserTarget")["result"]["sessionId"]
        self.assertIn("error",request("Target.attachToTarget",{"targetId":"forbidden","flatten":True},browser))
        alias=request("Target.attachToTarget",{"targetId":"allowed","flatten":True},browser)["result"]["sessionId"]
        self.assertEqual(request("Target.getTargetInfo",session_id=alias)["result"]["targetInfo"]["targetId"],"allowed")
        self.assertEqual(request("Target.getTargetInfo",session_id="root-tab-17")["result"]["targetInfo"]["targetId"],"allowed")
        for method,params in (("Runtime.evaluate",{"expression":"42"}),("Target.createTarget",{"url":"about:blank"}),
                              ("Browser.getVersion",{}),("Target.getTargetInfo",{"targetId":"forbidden"})):
            self.assertIn("error",request(method,params,alias),method)
        self.assertIn("error",request("Target.createTarget",{"url":"about:blank"},browser))
        self.assertIn("error",request("Target.detachFromTarget",{"sessionId":"root-tab-17"},browser))
        self.assertEqual(request("Target.detachFromTarget",{"sessionId":alias},browser)["result"],{})
        self.assertIn("error",request("Target.getTargetInfo",session_id=alias))
        self.assertIsNotNone(model.target_info_for_tab(17))
        alias=request("Target.attachToTarget",{"targetId":"allowed","flatten":True},browser)["result"]["sessionId"]
        model.remove_tab(17)
        self.assertIn("error",request("Target.getTargetInfo",session_id=alias))
        model.disconnect_cdp()
        model.connect_over_cdp(lambda msg:None)
        self.assertIn("error",request("Target.attachToTarget",{"targetId":"allowed","flatten":True},browser))
        self.assertEqual(forwarded,[])

    def test_wire_exchange_with_javascript_bridge(self):
        class FixtureServer(ThreadingHTTPServer):
            daemon_threads = True

        class FixtureHandler(BaseHTTPRequestHandler):
            protocol_version = "HTTP/1.1"

            def log_message(self, *_):
                pass

            def do_POST(self):
                if self.path == "/fixture-native-bootstrap":
                    n = int(self.headers["Content-Length"])
                    message = json.loads(self.rfile.read(n))
                    result = manager.bootstrap(f"chrome-extension://{EXTENSION}", message)
                else:
                    session = manager.resolve()
                    result = session.send_extension("rpsuite.executeAction", [{"action":"fixture.read"}], timeout=5)
                body = json.dumps(result).encode()
                self.send_response(200)
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            def do_GET(self):
                parsed = urlsplit(self.path)
                session = manager.get(parsed.path.rsplit("/", 1)[-1])
                token = parse_qs(parsed.query)["token"][0]
                # Native port and Origin policy use Chrome APIs. This fixture
                # substitutes only the port and origin, keeping real WS frames.
                ws = websocket_accept(self, expected_origin=None)
                self.close_connection = True
                session.connect_extension(ws, hello_ack_version=session.hello_ack_version, token=token)

        with FixtureServer(("127.0.0.1", 0), FixtureHandler) as server:
            manager = BrowserBridgeManager(*server.server_address)
            thread = threading.Thread(target=server.serve_forever)
            thread.start()
            try:
                here = Path(__file__).resolve().parent
                process = subprocess.run([
                    "node",
                    str(here / "native-wire-fixture.mjs"),
                    f"http://127.0.0.1:{server.server_port}",
                    str(here.parents[1] / "apps/chrome/lib/rp-playwright-extension-bridge.js"),
                ], capture_output=True, text=True, timeout=20)
                self.assertEqual(process.returncode, 0, process.stderr)
            finally:
                server.shutdown()
                thread.join(3)


if __name__ == "__main__":
    unittest.main()
