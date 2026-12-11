from __future__ import annotations

"""RpSuite existing-browser Playwright bridge.

The relay model in this module is derived from the architecture of Microsoft
Playwright 1.63.0 packages/playwright-core/src/tools/mcp/{cdpRelay.ts,
cdpRelayV2.ts,browserModel.ts} and packages/extension/src/relayConnection.ts.
Those upstream files are Apache-2.0. RpSuite keeps the protocol surface small
and adds deterministic RP tab binding, native-messaging bootstrap and fail-
closed session ownership; semantic planning remains in ChatGPT/model; DurableObjectiveSupervisor handles only exact-operation durability/retry.
"""

import base64
import hashlib
import json
import os
import secrets
import socket
import struct
import threading
import time
import urllib.parse
import uuid
from dataclasses import dataclass, field
from typing import Any, Callable

from .util import playwright_version

PLAYWRIGHT_EXTENSION_PROTOCOL_VERSION = 2
HELLO_ACK_VERSION = 1
MAX_WS_MESSAGE_BYTES = 16 * 1024 * 1024


class BridgeError(RuntimeError):
    pass


class BridgeUnavailable(BridgeError):
    pass


class BridgeOwnershipError(BridgeError):
    pass


class WebSocketConnection:
    """Minimal RFC 6455 text WebSocket used by the loopback-only relay.

    It intentionally supports only the frame shapes needed by Playwright and
    the RP extension: text/binary messages, fragmentation, ping/pong and close.
    No compression/extensions are negotiated.
    """

    def __init__(self, sock: socket.socket):
        self.sock = sock
        self._send_lock = threading.RLock()
        self._closed = threading.Event()

    @property
    def closed(self) -> bool:
        return self._closed.is_set()

    def _read_exact(self, size: int) -> bytes:
        out = bytearray()
        while len(out) < size:
            chunk = self.sock.recv(size - len(out))
            if not chunk:
                raise EOFError("websocket_closed")
            out.extend(chunk)
        return bytes(out)

    def _protocol_error(self, reason, code=1002):
        self.close(code, reason)
        raise BridgeError("websocket_" + reason)

    def recv(self) -> str | bytes | None:
        fragments = bytearray()
        fragment_opcode: int | None = None
        while not self._closed.is_set():
            head = self._read_exact(2)
            fin = bool(head[0] & 0x80)
            opcode = head[0] & 0x0F
            masked = bool(head[1] & 0x80)
            length = head[1] & 0x7F
            if not masked:
                self._protocol_error("unmasked_client_frame")
            if head[0] & 0x70:
                self._protocol_error("unexpected_reserved_bits")
            if opcode not in (0, 1, 2, 8, 9, 10):
                self._protocol_error("unsupported_opcode")
            if opcode >= 8 and (not fin or length > 125):
                self._protocol_error("invalid_control_frame")
            if opcode == 0 and fragment_opcode is None:
                self._protocol_error("unexpected_continuation")
            if opcode in (1, 2) and fragment_opcode is not None:
                self._protocol_error("interleaved_message")
            if length == 126:
                length = struct.unpack("!H", self._read_exact(2))[0]
                if length < 126:
                    self._protocol_error("nonminimal_length")
            elif length == 127:
                length = struct.unpack("!Q", self._read_exact(8))[0]
                if length < 65536 or length >= 1 << 63:
                    self._protocol_error("invalid_extended_length")
            if length > MAX_WS_MESSAGE_BYTES or (opcode == 0 and len(fragments) + length > MAX_WS_MESSAGE_BYTES):
                self.close(1009, "message_too_large")
                raise BridgeError("websocket_message_too_large")
            mask = self._read_exact(4) if masked else b""
            payload = self._read_exact(length) if length else b""
            if masked:
                payload = bytes(b ^ mask[i % 4] for i, b in enumerate(payload))
            if opcode == 0x8:
                if len(payload) == 1:
                    self._protocol_error("invalid_close_payload")
                if len(payload) >= 2:
                    code = struct.unpack("!H", payload[:2])[0]
                    if not (code in (1000,1001,1002,1003,1007,1008,1009,1010,1011,1012,1013,1014) or 3000 <= code < 5000):
                        self._protocol_error("invalid_close_code")
                    try:
                        payload[2:].decode("utf-8")
                    except UnicodeDecodeError:
                        self._protocol_error("invalid_close_utf8", 1007)
                    self.close(code, "peer_closed")
                else:
                    self.close(1000, "peer_closed")
                return None
            if opcode == 0x9:
                self._send_frame(0xA, payload)
                continue
            if opcode == 0xA:
                continue
            if opcode in (0x1, 0x2):
                fragment_opcode = opcode
                fragments = bytearray(payload)
            elif opcode == 0x0 and fragment_opcode is not None:
                fragments.extend(payload)
            else:
                self.close(1002, "unsupported_frame")
                raise BridgeError(f"websocket_unsupported_opcode:{opcode}")
            if len(fragments) > MAX_WS_MESSAGE_BYTES:
                self.close(1009, "message_too_large")
                raise BridgeError("websocket_message_too_large")
            if not fin:
                continue
            data = bytes(fragments)
            op = fragment_opcode
            fragment_opcode = None
            fragments.clear()
            if op == 0x1:
                try:
                    return data.decode("utf-8")
                except UnicodeDecodeError:
                    self._protocol_error("invalid_text_utf8", 1007)
            return data
        return None

    def _send_frame(self, opcode: int, payload: bytes = b"") -> None:
        if self._closed.is_set() and opcode != 0x8:
            raise EOFError("websocket_closed")
        with self._send_lock:
            n = len(payload)
            head = bytearray([0x80 | (opcode & 0x0F)])
            if n < 126:
                head.append(n)
            elif n <= 0xFFFF:
                head.append(126)
                head.extend(struct.pack("!H", n))
            else:
                head.append(127)
                head.extend(struct.pack("!Q", n))
            self.sock.sendall(bytes(head) + payload)

    def send_text(self, value: str | dict | list) -> None:
        text = value if isinstance(value, str) else json.dumps(value, ensure_ascii=False, separators=(",", ":"))
        self._send_frame(0x1, text.encode("utf-8"))

    def close(self, code: int = 1000, reason: str = "") -> None:
        if self._closed.is_set():
            return
        self._closed.set()
        payload = struct.pack("!H", int(code)) + str(reason).encode("utf-8")[:123]
        try:
            with self._send_lock:
                head = bytearray([0x88])
                n = len(payload)
                head.append(n)
                self.sock.sendall(bytes(head) + payload)
        except Exception:
            pass
        try:
            self.sock.shutdown(socket.SHUT_RDWR)
        except Exception:
            pass
        try:
            self.sock.close()
        except Exception:
            pass


def websocket_accept(handler, expected_origin: str | None = None) -> WebSocketConnection:
    """Upgrade an already parsed BaseHTTPRequestHandler request."""
    upgrade = str(handler.headers.get("Upgrade", "")).lower()
    connection = str(handler.headers.get("Connection", "")).lower()
    key = str(handler.headers.get("Sec-WebSocket-Key", ""))
    version = str(handler.headers.get("Sec-WebSocket-Version", ""))
    origin = str(handler.headers.get("Origin", ""))
    connection_tokens = {token.strip() for token in connection.split(",")}
    try:
        valid_key = len(base64.b64decode(key, validate=True)) == 16
    except (ValueError, TypeError):
        valid_key = False
    if upgrade.strip() != "websocket" or "upgrade" not in connection_tokens or not valid_key or version.strip() != "13":
        raise BridgeError("invalid_websocket_upgrade")
    if expected_origin is not None and origin != expected_origin:
        raise PermissionError("websocket_origin_mismatch")
    accept = base64.b64encode(hashlib.sha1((key + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11").encode("ascii"), usedforsecurity=False).digest()).decode("ascii")
    handler.send_response(101, "Switching Protocols")
    handler.send_header("Upgrade", "websocket")
    handler.send_header("Connection", "Upgrade")
    handler.send_header("Sec-WebSocket-Accept", accept)
    handler.end_headers()
    try:
        handler.wfile.flush()
    except Exception:
        pass
    return WebSocketConnection(handler.connection)


@dataclass
class TabSession:
    tab_id: int
    session_id: str
    target_info: dict[str, Any]
    child_sessions: set[str] = field(default_factory=set)


class BrowserModel:
    """Deterministic tab/CDP model compatible with Playwright extension v2."""

    def __init__(self, send_to_extension: Callable[[str, list[Any]], Any]):
        self._send_to_extension = send_to_extension
        self._send_to_cdp: Callable[[dict[str, Any]], None] | None = None
        self._known_tabs: dict[int, dict[str, Any]] = {}
        self._tab_sessions: dict[int, TabSession] = {}
        self._auto_attach = False
        self._next_session_id = 1
        self._identity_browser: str | None = None
        self._identity_aliases: dict[str, tuple[int,str]] = {}
        self._lock = threading.RLock()

    def connect_over_cdp(self, sink: Callable[[dict[str, Any]], None]) -> None:
        with self._lock:
            self._send_to_cdp = sink
            self._identity_browser = None
            self._identity_aliases.clear()

    def disconnect_cdp(self) -> None:
        with self._lock:
            self._send_to_cdp = None
            self._auto_attach = False
            self._identity_browser = None
            self._identity_aliases.clear()

    def reset_known_tabs(self, tabs: list[dict[str, Any]]) -> None:
        with self._lock:
            if self._tab_sessions:
                raise BridgeOwnershipError("cannot_reset_binding_while_cdp_attached")
            self._known_tabs = {int(t["id"]): dict(t) for t in tabs if t.get("id") is not None}
            self._auto_attach = False

    def add_known_tab(self, tab: dict[str, Any]) -> None:
        tid = int(tab.get("id") or 0)
        if not tid:
            return
        with self._lock:
            self._known_tabs[tid] = dict(tab)
            auto = self._auto_attach
        if auto:
            self._attach_tab(tid)

    def remove_tab(self, tab_id: int) -> None:
        with self._lock:
            self._known_tabs.pop(int(tab_id), None)
        self._detach_tab(int(tab_id))

    def _emit(self, message: dict[str, Any]) -> None:
        sink = self._send_to_cdp
        if sink:
            sink(message)

    def on_debugger_event(self, source: dict[str, Any], method: str, params: Any) -> None:
        tab_id = source.get("tabId")
        if tab_id is None:
            return
        with self._lock:
            session = self._tab_sessions.get(int(tab_id))
            if not session:
                return
            child = params.get("sessionId") if isinstance(params, dict) else None
            if method == "Target.attachedToTarget" and child:
                session.child_sessions.add(str(child))
            elif method == "Target.detachedFromTarget" and child:
                session.child_sessions.discard(str(child))
            session_id = str(source.get("sessionId") or session.session_id)
        self._emit({"sessionId": session_id, "method": method, "params": params})

    def on_debugger_detach(self, source: dict[str, Any]) -> None:
        if source.get("tabId") is not None:
            self._detach_tab(int(source["tabId"]))

    def enable_auto_attach(self) -> None:
        with self._lock:
            self._auto_attach = True
            tab_ids = list(self._known_tabs)
        for tab_id in tab_ids:
            self._attach_tab(tab_id)

    def create_target(self, url: str | None) -> dict[str, Any]:
        tab = self._send_to_extension("chrome.tabs.create", [{"url": url}]) or {}
        if tab.get("id") is None:
            raise BridgeError("failed_to_create_tab")
        self.add_known_tab(tab)
        session = self._attach_tab(int(tab["id"]))
        return {"targetId": session.target_info.get("targetId")}

    def close_target(self, target_id: str | None) -> dict[str, Any]:
        session = self._find(lambda s: s.target_info.get("targetId") == target_id) if target_id else None
        if not session:
            return {"success": False}
        self._send_to_extension("chrome.tabs.remove", [session.tab_id])
        return {"success": True}

    def identity_command(self, session_id: str | None, method: str, params: Any) -> tuple[bool,Any]:
        """Emulate only the read-only CDP handshake used by new_cdp_session.
        Never forward a browser-level attach or use an identity alias for execution.
        The alias remains bound to the exact live original tab session, not a URL.
        """
        with self._lock:
            if method == "Target.attachToBrowserTarget":
                if session_id or params != {} or self._send_to_cdp is None:
                    raise BridgeOwnershipError("browser_identity_attach_invalid")
                if self._identity_browser is None:
                    self._identity_browser = "pw-identity-browser-"+uuid.uuid4().hex
                return True,{"sessionId":self._identity_browser}
            if session_id and session_id == self._identity_browser:
                if method == "Target.attachToTarget":
                    if not isinstance(params,dict) or set(params)!={"targetId","flatten"} or params["flatten"] is not True:
                        raise BridgeOwnershipError("browser_identity_target_attach_invalid")
                    matches=[s for s in self._tab_sessions.values() if s.target_info.get("targetId")==params["targetId"] and s.tab_id in self._known_tabs]
                    if len(matches)!=1:
                        raise BridgeOwnershipError("browser_identity_target_not_owned")
                    if len(self._identity_aliases)>=128:
                        raise BridgeError("browser_identity_session_limit")
                    original=matches[0]
                    alias="pw-identity-tab-"+uuid.uuid4().hex
                    self._identity_aliases[alias]=(original.tab_id,original.session_id)
                    return True,{"sessionId":alias}
                if method == "Target.detachFromTarget":
                    if not isinstance(params,dict) or set(params)!={"sessionId"} or params["sessionId"] not in self._identity_aliases:
                        raise BridgeOwnershipError("browser_identity_detach_invalid")
                    self._identity_aliases.pop(params["sessionId"])
                    return True,{}
                raise BridgeOwnershipError("browser_identity_session_read_only")
            if session_id in self._identity_aliases:
                if method!="Target.getTargetInfo" or params!={}:
                    raise BridgeOwnershipError("browser_identity_session_read_only")
                tab_id,original_id=self._identity_aliases[session_id]
                original=self._tab_sessions.get(tab_id)
                if original is None or original.session_id!=original_id or tab_id not in self._known_tabs:
                    raise BridgeOwnershipError("browser_identity_target_detached")
                return True,{"targetInfo":dict(original.target_info)}
            if session_id and str(session_id).startswith("pw-identity-"):
                raise BridgeOwnershipError("browser_identity_session_expired")
            return False,None

    def get_target_info(self, session_id: str | None) -> Any:
        if not session_id:
            return None
        session = self._find(lambda s: s.session_id == session_id)
        return session.target_info if session else None

    def target_info_for_tab(self, tab_id: int) -> dict[str, Any] | None:
        with self._lock:
            s = self._tab_sessions.get(int(tab_id))
            return dict(s.target_info) if s else None

    def send_browser_command(self, method: str, params: Any) -> Any:
        with self._lock:
            session = next(iter(self._tab_sessions.values()), None)
        if not session:
            raise BridgeError(f"no_attached_tab_for_browser_command:{method}")
        return self._send_to_extension("chrome.debugger.sendCommand", [{"tabId": session.tab_id}, method, params or {}])

    def send_command(self, session_id: str, method: str, params: Any) -> Any:
        with self._lock:
            session = next((s for s in self._tab_sessions.values() if s.session_id == session_id), None)
            child = None
            if session is None:
                session = next((s for s in self._tab_sessions.values() if session_id in s.child_sessions), None)
                child = session_id if session else None
        if not session:
            raise BridgeError(f"no_tab_for_session:{session_id}")
        target: dict[str, Any] = {"tabId": session.tab_id}
        if child:
            target["sessionId"] = child
        return self._send_to_extension("chrome.debugger.sendCommand", [target, method, params or {}])

    def _attach_tab(self, tab_id: int) -> TabSession:
        with self._lock:
            existing = self._tab_sessions.get(int(tab_id))
            if existing:
                return existing
        self._send_to_extension("chrome.debugger.attach", [{"tabId": int(tab_id)}, "1.3"])
        result = self._send_to_extension("chrome.debugger.sendCommand", [{"tabId": int(tab_id)}, "Target.getTargetInfo", {}]) or {}
        target_info = dict(result.get("targetInfo") or {})
        with self._lock:
            existing = self._tab_sessions.get(int(tab_id))
            if existing:
                return existing
            sid = f"pw-tab-{self._next_session_id}"
            self._next_session_id += 1
            session = TabSession(int(tab_id), sid, target_info)
            self._tab_sessions[int(tab_id)] = session
        self._emit({
            "method": "Target.attachedToTarget",
            "params": {
                "sessionId": sid,
                "targetInfo": {**target_info, "attached": True},
                "waitingForDebugger": False,
            },
        })
        return session

    def _detach_tab(self, tab_id: int) -> None:
        with self._lock:
            session = self._tab_sessions.pop(int(tab_id), None)
        if not session:
            return
        self._emit({"method": "Target.detachedFromTarget", "params": {"sessionId": session.session_id, "targetId": session.target_info.get("targetId")}})

    def detach_all(self) -> None:
        with self._lock:
            sessions = list(self._tab_sessions.values())
            self._tab_sessions.clear()
            self._auto_attach = False
        for s in sessions:
            try:
                self._send_to_extension("chrome.debugger.detach", [{"tabId": s.tab_id}])
            except Exception:
                pass

    def _find(self, predicate: Callable[[TabSession], bool]) -> TabSession | None:
        with self._lock:
            return next((s for s in self._tab_sessions.values() if predicate(s)), None)


@dataclass
class PendingExtensionCommand:
    event: threading.Event = field(default_factory=threading.Event)
    result: Any = None
    error: str | None = None


class BrowserBridgeSession:
    def __init__(self, manager: "BrowserBridgeManager", profile_instance_id: str, extension_id: str, origin: str, browser_family: str):
        self.manager = manager
        self.session_id = str(uuid.uuid4())
        self.profile_instance_id = profile_instance_id
        self.extension_id = extension_id
        self.origin = origin
        self.browser_family = browser_family
        self.extension_token = secrets.token_urlsafe(32)
        self.hello_ack_version = 0
        self.cdp_token = secrets.token_urlsafe(32)
        self.extension_ws: WebSocketConnection | None = None
        self.cdp_ws: WebSocketConnection | None = None
        self.extension_connected_at = 0.0
        self.last_seen_at = time.time()
        self.hello: dict[str, Any] = {}
        self._cmd_id = 0
        self._pending: dict[int, PendingExtensionCommand] = {}
        self._lock = threading.RLock()
        self._extension_ready = threading.Event()
        self.model = BrowserModel(self.send_extension)
        self.bound_tabs: dict[int, dict[str, Any]] = {}
        # Ephemeral proof: tabs created by this bridge session, never manually adopted.
        self.bridge_created_tab_ids: set[int] = set()

    @property
    def ready(self) -> bool:
        # The hello handler sends its ACK and commits readiness under this lock.
        with self._lock:
            return bool(self.extension_ws and not self.extension_ws.closed and self._extension_ready.is_set())

    def public_status(self) -> dict[str, Any]:
        with self._lock:
            return {
                "browser_session_id": self.session_id,
                "profile_instance_id": self.profile_instance_id,
                "extension_id": self.extension_id,
                "browser_family": self.browser_family,
                "connected": self.ready,
                "extension_version": self.hello.get("extension_version"),
                "connection_epoch": self.hello.get("connection_epoch"),
                "worker_instance_id": self.hello.get("worker_instance_id"),
                "extension_connected_at": self.extension_connected_at or None,
                "last_seen_at": self.last_seen_at,
                "bound_tab_ids": sorted(self.bound_tabs),
                "cdp_connected": bool(self.cdp_ws and not self.cdp_ws.closed),
                "protocol_version": PLAYWRIGHT_EXTENSION_PROTOCOL_VERSION,
            }

    def _reset_transport(self) -> tuple[list[PendingExtensionCommand], WebSocketConnection | None]:
        self._extension_ready.clear()
        self.hello = {}
        self.bridge_created_tab_ids.clear()
        self.bound_tabs.clear()
        pending = list(self._pending.values())
        self._pending.clear()
        cdp = self.cdp_ws
        self.cdp_ws = None
        return pending, cdp

    @staticmethod
    def _notify_transport_closed(pending: list[PendingExtensionCommand], cdp: WebSocketConnection | None) -> None:
        for command in pending:
            command.error = "extension_disconnected"
            command.event.set()
        if cdp:
            cdp.close(1011, "extension_disconnected")

    def connect_extension(self, ws: WebSocketConnection, *, hello_ack_version: int = 0, token: str | None = None) -> None:
        with self._lock:
            if token is not None and not secrets.compare_digest(token, self.extension_token):
                ws.close(1008, "extension_bootstrap_superseded")
                return
            old = self.extension_ws
            pending, cdp = self._reset_transport()
            self.model = BrowserModel(lambda method, params: self.send_extension(method, params, expected_ws=ws))
            self.extension_ws = ws
            self.extension_connected_at = time.time()
            self.last_seen_at = time.time()
        if old and old is not ws:
            old.close(1000, "replaced")
        self._notify_transport_closed(pending, cdp)
        try:
            while True:
                try:
                    raw = ws.recv()
                except (EOFError, ConnectionError):
                    # Peer closed/reset the upgraded socket. Finish the WS
                    # session cleanly; an HTTP error cannot be sent now.
                    break
                if raw is None:
                    break
                if isinstance(raw, bytes):
                    raw = raw.decode("utf-8")
                message = json.loads(raw)
                if not isinstance(message, dict):
                    raise BridgeError("extension_message_invalid")
                self._handle_extension_message(message, ws, hello_ack_version)
        finally:
            ws.close(1000, "peer_disconnected")
            with self._lock:
                if self.extension_ws is ws:
                    self.extension_ws = None
                    pending, cdp = self._reset_transport()
                else:
                    pending, cdp = [], None
            self._notify_transport_closed(pending, cdp)

    def _handle_extension_message(self, message: dict[str, Any], ws: WebSocketConnection, hello_ack_version: int) -> None:
        method = message.get("method")
        params = message.get("params")
        with self._lock:
            if ws is not self.extension_ws or ws.closed:
                return
            self.last_seen_at = time.time()
            if not self._extension_ready.is_set():
                if method != "rpsuite.hello":
                    raise BridgeError("extension_hello_required")
                self._confirm_hello(ws, params, hello_ack_version)
                return
            if method == "rpsuite.hello":
                raise BridgeError("extension_hello_already_received")
            ident = message.get("id")
            if type(ident) is int:
                pending = self._pending.pop(ident, None)
                if pending:
                    pending.result = message.get("result")
                    err = message.get("error")
                    pending.error = str(err) if err else None
                    pending.event.set()
                return
            model = self.model
        if method == "chrome.debugger.onEvent":
            values = params if isinstance(params, list) else []
            if len(values) >= 2:
                model.on_debugger_event(values[0] or {}, str(values[1]), values[2] if len(values) > 2 else {})
            return
        if method == "chrome.debugger.onDetach":
            values = params if isinstance(params, list) else []
            if values:
                model.on_debugger_detach(values[0] or {})
            return
        if method == "chrome.tabs.onCreated":
            values = params if isinstance(params, list) else []
            if values and isinstance(values[0], dict):
                tab = values[0]
                tid = int(tab.get("id") or 0)
                if tid:
                    with self._lock:
                        if ws is not self.extension_ws:
                            return
                        self.bound_tabs[tid] = dict(tab)
                    model.add_known_tab(tab)
            return
        if method == "chrome.tabs.onRemoved":
            values = params if isinstance(params, list) else []
            if values:
                tid = int(values[0])
                with self._lock:
                    if ws is not self.extension_ws:
                        return
                    self.bound_tabs.pop(tid, None)
                model.remove_tab(tid)
            return

    def _confirm_hello(self, ws: WebSocketConnection, params: Any, hello_ack_version: int) -> None:
        payload = params if isinstance(params, dict) else {}
        if payload.get("extension_id") != self.extension_id:
            raise PermissionError("extension_identity_mismatch")
        if payload.get("profile_instance_id") != self.profile_instance_id:
            raise PermissionError("browser_profile_identity_mismatch")
        protocol = payload.get("protocol_version")
        if protocol != PLAYWRIGHT_EXTENSION_PROTOCOL_VERSION:
            raise BridgeError(f"extension_protocol_mismatch:{protocol}")
        if payload.get("browser_family", self.browser_family) != self.browser_family:
            raise BridgeError("extension_browser_family_mismatch")
        version = payload.get("extension_version")
        version = version if isinstance(version, str) and len(version) <= 32 else None
        worker_id = payload.get("worker_instance_id")
        if "worker_instance_id" in payload:
            try:
                if not isinstance(worker_id, str) or len(worker_id) != 36:
                    raise ValueError("worker UUID expected")
                parsed_id = uuid.UUID(worker_id)
                if parsed_id.version != 4 or str(parsed_id) != worker_id:
                    raise ValueError("canonical v4 UUID expected")
            except ValueError as exc:
                raise BridgeError("extension_worker_instance_id_invalid") from exc
        epoch = None
        if hello_ack_version:
            if type(payload.get("hello_ack_version")) is not int or payload["hello_ack_version"] != hello_ack_version:
                raise BridgeError("extension_hello_ack_version_mismatch")
            epoch = payload.get("connection_epoch")
            try:
                if not isinstance(epoch, str) or str(uuid.UUID(epoch)) != epoch:
                    raise ValueError("non-canonical epoch")
            except ValueError as exc:
                raise BridgeError("extension_connection_epoch_invalid") from exc
            ws.send_text({"method": "rpsuite.hello_ack", "params": {
                "hello_ack_version": hello_ack_version,
                "protocol_version": protocol,
                "browser_session_id": self.session_id,
                "profile_instance_id": self.profile_instance_id,
                "extension_id": self.extension_id,
                "connection_epoch": epoch,
            }})
        self.hello = {"extension_version": version, "connection_epoch": epoch, "worker_instance_id": worker_id}
        self._extension_ready.set()

    def wait_ready(self, timeout: float = 10.0) -> bool:
        return self._extension_ready.wait(timeout) and self.ready

    def send_extension(self, method: str, params: list[Any], timeout: float = 20.0, *, expected_ws: WebSocketConnection | None = None) -> Any:
        if expected_ws is not None and expected_ws is not self.extension_ws:
            raise BridgeUnavailable("extension_disconnected")
        if not self.wait_ready(min(timeout, 10.0)):
            raise BridgeUnavailable("browser_extension_required")
        with self._lock:
            ws = self.extension_ws
            if not self.ready:
                raise BridgeUnavailable("browser_extension_required")
            if expected_ws is not None and ws is not expected_ws:
                raise BridgeUnavailable("extension_disconnected")
            self._cmd_id += 1
            ident = self._cmd_id
            pending = PendingExtensionCommand()
            self._pending[ident] = pending
            try:
                ws.send_text({"id": ident, "method": method, "params": params})
            except Exception:
                self._pending.pop(ident, None)
                raise
        if not pending.event.wait(timeout):
            with self._lock:
                self._pending.pop(ident, None)
            raise TimeoutError(f"extension_command_timeout:{method}")
        if pending.error:
            raise BridgeError(pending.error)
        return pending.result

    def list_tabs(self) -> list[dict[str, Any]]:
        result = self.send_extension("rpsuite.listTabs", [], timeout=10.0) or {}
        tabs = result.get("tabs") if isinstance(result, dict) else None
        return [dict(x) for x in (tabs or []) if isinstance(x, dict)]

    def bind(self, binding: dict[str, Any], *, action: str = "", arguments: dict[str, Any] | None = None) -> dict[str, Any]:
        if not isinstance(binding, dict):
            raise BridgeOwnershipError("deterministic_tab_binding_required")
        raw_tab_id = binding.get("chrome_tab_id", binding.get("tab_id"))
        mode = str(binding.get("mode") or ("tab_id" if raw_tab_id else "")).lower()
        if action == "playwright_new_page" or mode == "new":
            mode = "new"
        if mode not in ("tab_id", "active", "selected", "new"):
            raise BridgeOwnershipError("deterministic_tab_binding_required")
        request: dict[str, Any] = {"mode": mode}
        if raw_tab_id is not None:
            request["tab_id"] = int(raw_tab_id)
        raw_window_id = binding.get("window_id")
        if raw_window_id is not None:
            request["window_id"] = int(raw_window_id)
        if mode == "new":
            # For playwright_new_page the extension may create directly at the
            # requested URL. For playwright_goto, create a neutral owned tab and
            # let Playwright perform the navigation so browser automation has one
            # authoritative execution path.
            url = str((arguments or {}).get("url") or binding.get("url") or "about:blank") if action == "playwright_new_page" else "about:blank"
            request["url"] = url
            request["active"] = bool((arguments or {}).get("active", True))
        with self._lock:
            ws, model = self.extension_ws, self.model
        if ws is None:
            raise BridgeUnavailable("browser_extension_required")
        result = self.send_extension("rpsuite.bind", [request], timeout=15.0, expected_ws=ws) or {}
        tab = result.get("tab") if isinstance(result, dict) else None
        if not isinstance(tab, dict) or tab.get("id") is None:
            raise BridgeOwnershipError("browser_tab_binding_failed")
        tid = int(tab["id"])
        if mode == "tab_id" and tid != int(raw_tab_id):
            raise BridgeOwnershipError("browser_tab_binding_mismatch")
        if raw_window_id is not None and int(tab.get("windowId") or -1) != int(raw_window_id):
            raise BridgeOwnershipError("browser_window_binding_mismatch")
        with self._lock:
            if ws is not self.extension_ws or not self.ready:
                raise BridgeUnavailable("extension_disconnected")
            self.bound_tabs[tid] = dict(tab)
            enable_auto_attach = bool(self.cdp_ws and not self.cdp_ws.closed)
        # The Playwright connection is long-lived. Add a newly bound tab to the
        # model; never reset/guess by URL while a CDP client is attached.
        model.add_known_tab(tab)
        if enable_auto_attach:
            model.enable_auto_attach()
        return {"tab": dict(tab), "browser_session_id": self.session_id, "ownership": "exact_tab_id"}

    def handle_cdp(self, ws: WebSocketConnection, *, token: str | None = None) -> None:
        with self._lock:
            if not self.ready or (token is not None and not secrets.compare_digest(token, self.cdp_token)):
                ws.close(1008, "browser_extension_required")
                return
            if self.cdp_ws is not None:
                ws.close(1008, "another_cdp_client_connected")
                return
            self.cdp_ws = ws
            model = self.model
            model.connect_over_cdp(lambda msg: ws.send_text(msg))
        try:
            while True:
                try:
                    raw = ws.recv()
                except (EOFError, ConnectionError):
                    # Peer closed/reset the upgraded socket. Finish the WS
                    # session cleanly; an HTTP error cannot be sent now.
                    break
                if raw is None:
                    break
                if isinstance(raw, bytes):
                    raw = raw.decode("utf-8")
                message = json.loads(raw)
                response = self._handle_cdp_command(message, model)
                ws.send_text(response)
        finally:
            ws.close(1000, "peer_disconnected")
            model.disconnect_cdp()
            # Extension-epoch replacement constructs a new model, so this
            # cleanup can only detach the old model's debugger sessions.
            model.detach_all()
            with self._lock:
                if self.cdp_ws is ws:
                    self.cdp_ws = None

    def _handle_cdp_command(self, message: dict[str, Any], model: BrowserModel) -> dict[str, Any]:
        ident = message.get("id")
        session_id = message.get("sessionId")
        method = str(message.get("method") or "")
        params = message.get("params") or {}
        try:
            handled,result=model.identity_command(session_id,method,params)
            if handled:
                return {"id":ident,**({"sessionId":session_id} if session_id else {}),"result":result}
            if method == "Browser.getVersion":
                result = {"protocolVersion": "1.3", "product": "Chrome/RpSuite-Extension-Bridge", "userAgent": "RpSuite-Playwright-Bridge/3.1.0"}
            elif method == "Browser.setDownloadBehavior":
                # Same limitation as upstream extension relay. RpSuite keeps its
                # chrome.downloads evidence lane for deterministic download receipts.
                result = {}
            elif method == "Target.setAutoAttach" and not session_id:
                model.enable_auto_attach(); result = {}
            elif method == "Target.createTarget":
                result = model.create_target(params.get("url"))
            elif method == "Target.closeTarget":
                result = model.close_target(params.get("targetId"))
            elif method == "Target.getTargetInfo":
                if params != {}:
                    raise BridgeOwnershipError("browser_identity_target_info_params_forbidden")
                info=model.get_target_info(str(session_id) if session_id else None)
                # Playwright's root connection probes this method before it
                # creates its client CDP session. Do not expose browser-global
                # identity: an empty result is compatible with the upstream relay.
                if not session_id:
                    result={}
                elif info is None:
                    raise BridgeOwnershipError("browser_identity_target_not_owned")
                else:
                    result={"targetInfo":dict(info)}
            elif not session_id:
                result = model.send_browser_command(method, params)
            else:
                result = model.send_command(str(session_id), method, params)
            return {"id": ident, **({"sessionId": session_id} if session_id else {}), "result": result}
        except Exception as exc:
            return {"id": ident, **({"sessionId": session_id} if session_id else {}), "error": {"message": str(exc)}}


class BrowserBridgeManager:
    """Owns browser-profile bridge sessions and loopback relay credentials."""

    def __init__(self, host: str = "127.0.0.1", port: int = 18887):
        self.host = host
        self.port = int(port)
        self._sessions_by_profile: dict[str, BrowserBridgeSession] = {}
        self._sessions_by_id: dict[str, BrowserBridgeSession] = {}
        self._lock = threading.RLock()

    @staticmethod
    def _extension_origin(extension_id: str) -> str:
        return f"chrome-extension://{extension_id}"

    @staticmethod
    def parse_native_origin(origin: str) -> tuple[str, str]:
        value = str(origin or "").strip().rstrip("/")
        parsed = urllib.parse.urlparse(value)
        if parsed.scheme != "chrome-extension" or not parsed.netloc:
            raise PermissionError("native_messaging_origin_invalid")
        extension_id = parsed.netloc.lower()
        if not all(c in "abcdefghijklmnop" for c in extension_id) or len(extension_id) != 32:
            raise PermissionError("native_messaging_extension_id_invalid")
        return value, extension_id

    def validate_bootstrap(self, native_origin: str, message: dict[str, Any]) -> tuple[str, str, str, str]:
        if not isinstance(message, dict):
            raise PermissionError("native_invalid_bootstrap")
        origin, extension_id = self.parse_native_origin(native_origin)
        if str(message.get("extension_id") or "").lower() != extension_id:
            raise PermissionError("native_extension_identity_mismatch")
        profile_id = str(message.get("profile_instance_id") or "").strip()
        try:
            uuid.UUID(profile_id)
        except Exception as exc:
            raise PermissionError("browser_profile_instance_id_invalid") from exc
        family = str(message.get("browser_family") or "chromium").lower()
        if family not in ("chrome", "edge", "chromium"):
            family = "chromium"
        with self._lock:
            session = self._sessions_by_profile.get(profile_id)
            if session and (session.extension_id != extension_id or session.origin != origin):
                raise PermissionError("browser_profile_origin_changed")
            if session and session.browser_family != family:
                raise PermissionError("browser_profile_family_ownership_changed")
        return origin, extension_id, profile_id, family

    def bootstrap(self, native_origin: str, message: dict[str, Any]) -> dict[str, Any]:
        requested_ack = message.get("hello_ack_version") if isinstance(message, dict) else None
        hello_ack_version = HELLO_ACK_VERSION if type(requested_ack) is int and requested_ack == HELLO_ACK_VERSION else 0
        with self._lock:
            origin, extension_id, profile_id, family = self.validate_bootstrap(native_origin, message)
            session = self._sessions_by_profile.get(profile_id)
            if not session:
                session = BrowserBridgeSession(self, profile_id, extension_id, origin, family)
                self._sessions_by_profile[profile_id] = session
                self._sessions_by_id[session.session_id] = session
            with session._lock:
                session.browser_family = family
                session.extension_token = secrets.token_urlsafe(32)
                session.cdp_token = secrets.token_urlsafe(32)
                session.hello_ack_version = hello_ack_version
                extension_token, cdp_token = session.extension_token, session.cdp_token
        base = f"ws://{self.host}:{self.port}/browser-bridge"
        return {
            "ok": True,
            "type": "bootstrap",
            "protocol_version": PLAYWRIGHT_EXTENSION_PROTOCOL_VERSION,
            **({"hello_ack_version": hello_ack_version} if hello_ack_version else {}),
            "browser_session_id": session.session_id,
            "extension_ws_url": f"{base}/extension/{session.session_id}?token={urllib.parse.quote(extension_token)}",
            "cdp_ws_url": f"{base}/cdp/{session.session_id}?token={urllib.parse.quote(cdp_token)}",
            "browser_family": family,
            "ownership_policy": "exact_tab_id_fail_closed",
        }

    def get(self, session_id: str) -> BrowserBridgeSession:
        with self._lock:
            session = self._sessions_by_id.get(str(session_id))
        if not session:
            raise BridgeUnavailable("browser_extension_required")
        return session

    def by_profile(self, profile_instance_id: str) -> BrowserBridgeSession:
        with self._lock:
            session = self._sessions_by_profile.get(str(profile_instance_id))
        if not session:
            raise BridgeUnavailable("browser_extension_required")
        return session

    def connected_for_family(self, browser_family: str | None = None) -> list[BrowserBridgeSession]:
        family = str(browser_family or "").lower()
        with self._lock:
            sessions = list(self._sessions_by_id.values())
        return [s for s in sessions if s.ready and (not family or s.browser_family == family)]

    def resolve(self, *, profile_instance_id: str | None = None, browser_family: str | None = None) -> BrowserBridgeSession:
        if profile_instance_id:
            session = self.by_profile(profile_instance_id)
            if not session.ready:
                raise BridgeUnavailable("browser_extension_required")
            if browser_family and session.browser_family != str(browser_family).lower():
                raise BridgeUnavailable(f"browser_extension_required:{browser_family}")
            return session
        candidates = self.connected_for_family(browser_family)
        if not candidates:
            raise BridgeUnavailable("browser_extension_required")
        if len(candidates) > 1:
            raise BridgeOwnershipError("multiple_browser_profiles_require_explicit_browser_session")
        return candidates[0]

    def cdp_endpoint(self, session: BrowserBridgeSession) -> str:
        return f"ws://{self.host}:{self.port}/browser-bridge/cdp/{session.session_id}?token={urllib.parse.quote(session.cdp_token)}"

    def status(self) -> dict[str, Any]:
        with self._lock:
            sessions = [s.public_status() for s in self._sessions_by_id.values()]
        connected = [s for s in sessions if s["connected"]]
        return {
            "configured": True,
            "available": bool(connected),
            "running": bool(connected),
            "ready": bool(connected),
            "engine": "microsoft/playwright-python+rp-extension-protocol-v2",
            "playwright_version": playwright_version(),
            "extension_protocol_version": PLAYWRIGHT_EXTENSION_PROTOCOL_VERSION,
            "exact_extension_tab_binding": True,
            "sessions": sessions,
            "connected_sessions": len(connected),
        }

    def handle_websocket(self, handler, path: str, query: dict[str, list[str]]) -> bool:
        parts = [x for x in path.split("/") if x]
        if len(parts) != 3 or parts[0] != "browser-bridge" or parts[1] not in ("extension", "cdp"):
            return False
        session = self.get(parts[2])
        token = str((query.get("token") or [""])[0])
        if parts[1] == "extension":
            with session._lock:
                if not secrets.compare_digest(token, session.extension_token):
                    raise PermissionError("browser_bridge_extension_token_invalid")
                hello_ack_version = session.hello_ack_version
            ws = websocket_accept(handler, expected_origin=session.origin)
            session.connect_extension(ws, hello_ack_version=hello_ack_version, token=token)
            return True
        if not secrets.compare_digest(token, session.cdp_token):
            raise PermissionError("browser_bridge_cdp_token_invalid")
        # Playwright's node/python ws client may omit Origin. If present, only
        # loopback HTTP origins are accepted.
        origin = str(handler.headers.get("Origin", ""))
        if origin:
            parsed = urllib.parse.urlparse(origin)
            if parsed.scheme not in ("http", "https") or parsed.hostname not in ("127.0.0.1", "localhost", "::1"):
                raise PermissionError("browser_bridge_cdp_origin_invalid")
        ws = websocket_accept(handler, expected_origin=None)
        session.handle_cdp(ws, token=token)
        return True
