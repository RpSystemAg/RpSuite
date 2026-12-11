"""Verify that new installs use only the operator's own MCP URL."""
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import patch
from zipfile import ZipFile

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
from configure_chatgpt import configure_archive
from release import chatgpt_files, write_archive


class ChatGPTDistributionTests(unittest.TestCase):
    def test_public_zip_has_skills_and_no_connection(self):
        with TemporaryDirectory() as temporary:
            archive = Path(temporary) / "RpConnector-ChatGPT.zip"
            write_archive(archive, chatgpt_files())
            with ZipFile(archive) as bundle:
                self.assertIsNone(bundle.testzip())
                names = bundle.namelist()
                self.assertIn("README.md", names)
                self.assertTrue(any(name.endswith("/SKILL.md") for name in names))
                self.assertFalse(any(name.endswith(("mcp.json", ".app.json")) for name in names))
                manifest = json.loads(bundle.read("plugin.json"))
                self.assertNotIn("apps", manifest)
                openai = manifest["extensions"]["com.openai"]
                self.assertNotIn("apps", openai)
                self.assertIn(openai["onboardingSkill"].removeprefix("./"), names)
                self.assertTrue(all(b"idealmarket1987.com" not in bundle.read(name) for name in names))

    def test_generated_package_preserves_the_selected_endpoint(self):
        for endpoint in (
            "https://shop.example.net/store/wp-json/prstudio-unified/v1/mcp",
            "https://wp.example.org/?rest_route=%2Fprstudio-unified%2Fv1%2Fmcp",
        ):
            with self.subTest(endpoint=endpoint):
                metadata = {
                    "authorization_endpoint": "https://login.example.org/authorize",
                    "token_endpoint": "https://login.example.org/token",
                    "registration_endpoint": "https://login.example.org/register",
                }
                with patch("configure_chatgpt.read_oauth_discovery", return_value=metadata):
                    server = json.loads(chatgpt_files(endpoint)["mcp.json"])["mcpServers"]["rpconnector"]
                self.assertEqual(server["url"], endpoint)
                self.assertEqual(server["type"], "streamable-http")
                auth = server["extensions"]["com.openai"]["auth"]
                self.assertEqual(auth["client"], {"mode": "dcr"})
                self.assertEqual(auth["authorizationUrl"], metadata["authorization_endpoint"])
                self.assertEqual(auth["tokenUrl"], metadata["token_endpoint"])
                self.assertEqual(auth["registrationUrl"], metadata["registration_endpoint"])
                self.assertNotIn("headers", server)

    def test_configurator_keeps_the_base_zip_and_writes_the_browser_archive(self):
        endpoint = "https://wp.example.org/wp-json/prstudio-unified/v1/mcp"
        metadata = {name: f"https://wp.example.org/oauth/{name}" for name in (
            "authorization_endpoint", "token_endpoint", "registration_endpoint",
        )}
        with TemporaryDirectory() as temporary, patch(
            "configure_chatgpt.read_oauth_discovery", return_value=metadata,
        ):
            base = Path(temporary) / "RpConnector-ChatGPT.zip"
            configured = Path(temporary) / "RpConnector-ChatGPT-Collegato.zip"
            expected = chatgpt_files()
            write_archive(base, expected)
            original = base.read_bytes()
            configure_archive(base, configured, endpoint)
            self.assertEqual(base.read_bytes(), original)
            with ZipFile(configured) as archive:
                self.assertEqual(set(archive.namelist()), set(expected) | {"mcp.json"})
                for name, value in expected.items():
                    self.assertEqual(archive.read(name), value)
                self.assertEqual(archive.read("mcp.json"), chatgpt_files(endpoint)["mcp.json"])
            with self.assertRaises(FileExistsError):
                configure_archive(base, configured, endpoint)

    def test_real_https_discovery_and_configured_archive(self):
        # TLS is verified against a disposable CA; no mock of urllib or OAuth
        # discovery. This tests the configurator, not token issuance by WP.
        import http.server
        import os
        import shutil
        import ssl
        import subprocess
        import threading
        openssl=shutil.which('openssl')
        if not openssl and os.name=='nt':
            git=Path(shutil.which('git') or '')
            candidate=git.parent.parent/'usr/bin/openssl.exe'
            if candidate.is_file():openssl=str(candidate)
        self.assertIsNotNone(openssl,'OpenSSL required for the local TLS fixture')
        with TemporaryDirectory(prefix='rpsuite-connector-tls-') as temporary:
            root=Path(temporary);cert=root/'cert.pem';key=root/'key.pem'
            env=dict(os.environ)
            if os.name=='nt' and 'OPENSSL_CONF' not in env:
                config=Path(openssl).parent.parent/'ssl/openssl.cnf'
                if config.is_file():env['OPENSSL_CONF']=str(config)
            subprocess.run([openssl,'req','-x509','-newkey','rsa:2048','-nodes',
                '-days','1','-subj','/CN=127.0.0.1','-addext','subjectAltName=IP:127.0.0.1',
                '-keyout',str(key),'-out',str(cert)],env=env,check=True,capture_output=True,timeout=30)
            calls=[];state={'mode':'good'}
            class Handler(http.server.BaseHTTPRequestHandler):
                def log_message(self,*args):pass
                def reply(self,status,data):
                    raw=json.dumps(data).encode()
                    self.send_response(status);self.send_header('Content-Type','application/json')
                    self.send_header('Content-Length',str(len(raw)));self.end_headers();self.wfile.write(raw)
                def do_POST(self):
                    body=json.loads(self.rfile.read(int(self.headers['Content-Length'])))
                    calls.append(('POST',self.path,body.get('method')))
                    if self.path!='/wp-json/prstudio-unified/v1/mcp':
                        self.reply(404,{});return
                    self.send_response(401)
                    self.send_header('WWW-Authenticate','Bearer resource_metadata="'+origin+'/resource"')
                    self.send_header('Content-Length','0');self.end_headers()
                def do_GET(self):
                    calls.append(('GET',self.path,None))
                    if self.path=='/resource':
                        self.reply(200,{'resource':endpoint if state['mode']!='resource' else origin+'/wrong',
                            'authorization_servers':[origin]})
                    elif self.path=='/.well-known/oauth-authorization-server':
                        self.reply(200,{'issuer':origin if state['mode']!='issuer' else origin+'/wrong',
                            'code_challenge_methods_supported':['S256'] if state['mode']!='pkce' else ['plain'],
                            'authorization_endpoint':origin+'/authorize','token_endpoint':origin+'/token',
                            'registration_endpoint':origin+'/register'})
                    else:self.reply(404,{})
            server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler)
            origin='https://127.0.0.1:'+str(server.server_port)
            endpoint=origin+'/wp-json/prstudio-unified/v1/mcp'
            tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);tls.load_cert_chain(cert,key)
            server.socket=tls.wrap_socket(server.socket,server_side=True)
            thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
            base=root/'RpConnector-ChatGPT.zip';target=root/'connected.zip'
            write_archive(base,chatgpt_files());before=base.read_bytes()
            try:
                with patch.dict(os.environ,{'SSL_CERT_FILE':str(cert),'NO_PROXY':'127.0.0.1,localhost','no_proxy':'127.0.0.1,localhost'}):
                    configure_archive(base,target,endpoint)
                    self.assertEqual(base.read_bytes(),before)
                    self.assertEqual(calls,[('POST','/wp-json/prstudio-unified/v1/mcp','tools/list'),
                        ('GET','/resource',None),('GET','/.well-known/oauth-authorization-server',None)])
                    with ZipFile(target) as bundle:
                        auth=json.loads(bundle.read('mcp.json'))['mcpServers']['rpconnector']
                        self.assertEqual(auth['url'],endpoint)
                        self.assertEqual(auth['extensions']['com.openai']['auth']['tokenUrl'],origin+'/token')
                        self.assertEqual(auth['extensions']['com.openai']['auth']['client'],{'mode':'dcr'})
                        self.assertEqual(set(bundle.namelist()),set(chatgpt_files())|{'mcp.json'})
                    for mode in ('resource','issuer','pkce'):
                        state['mode']=mode
                        denied=root/(mode+'.zip')
                        with self.assertRaises(ValueError):configure_archive(base,denied,endpoint)
                        self.assertFalse(denied.exists())
                        self.assertEqual(base.read_bytes(),before)
            finally:
                server.shutdown();thread.join(5);server.server_close()
            self.assertFalse(thread.is_alive())

    def test_invalid_or_sensitive_urls_are_rejected(self):
        for endpoint in (
            "http://wp.example.org/mcp",
            "https://user:pass@wp.example.org/mcp",
            "https://wp.example.org:out/mcp",
            "https://wp.example.org",
            "https://wp.example.org/mcp?token=example",
            "https://wp.example.org/mcp#fragment",
        ):
            with self.subTest(endpoint=endpoint):
                with self.assertRaises(ValueError):
                    chatgpt_files(endpoint)


if __name__ == "__main__":
    unittest.main(verbosity=2)
