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
                self.assertEqual(len(names),8)
                self.assertEqual(set(names),set(chatgpt_files()))
                root=Path(__file__).resolve().parents[2]
                for name in names:
                    self.assertEqual(bundle.read(name),chatgpt_files()[name])
                    if name.endswith('/SKILL.md'):
                        matches=list((root/'integrations/chatgpt').glob('*/'+name))
                        self.assertEqual(len(matches),1,name)
                        self.assertEqual(bundle.read(name),matches[0].read_bytes())
                self.assertIn("README.md", names)
                self.assertTrue(any(name.endswith("/SKILL.md") for name in names))
                self.assertFalse(any(name.endswith(("mcp.json", ".app.json")) for name in names))
                manifest = json.loads(bundle.read("plugin.json"))
                self.assertNotIn("apps", manifest)
                self.assertEqual(bundle.read("plugin.json"), (root / "integrations/chatgpt/rpconnector/plugin.json").read_bytes())
                self.assertFalse((root / "integrations/chatgpt/rpconnector/mcp.json").exists())
                self.assertNotIn(b"/blob/main/",bundle.read("skills/rpconnector-setup/SKILL.md"))
                openai = manifest["extensions"]["com.openai"]
                self.assertNotIn("apps", openai)
                self.assertIn(openai["onboardingSkill"].removeprefix("./"), names)
                self.assertTrue(all(b"idealmarket1987.com" not in bundle.read(name) for name in names))

    def test_resident_recovery_contract_is_in_the_installable_connector(self):
        files = chatgpt_files()
        manifest = json.loads(files["plugin.json"])
        self.assertEqual(manifest["version"], "1.0.11")
        setup = files["skills/rpconnector-setup/SKILL.md"].decode()
        continuity = files["skills/rpconnector-job-continuity/SKILL.md"].decode()
        guide = files["README.md"].decode()
        for content in (setup, continuity):
            for term in ("browser_lease_expired_before_dispatch", "browser_lease_lost",
                         "prstudio_job", "job_id", "device_id"):
                self.assertIn(term, content)
        self.assertIn("https://gateway.example/index.php", guide)
        self.assertIn("1.0.11", guide)
        for required in ("retryable:false", "error.executed:false", "error.mutated:false",
                         "resumed_from_page_count", "inventory_complete:true", "partial:false",
                         "An 85-URL job with 84 successful pages is partial",
                         "BROWSER_CONTEXT_ISOLATION_UNAVAILABLE", "prstudio_file_readback_required",
                         "context_leak_blocked"):
            self.assertIn(required, continuity)
        self.assertIn("non eliminare/ricreare il collegamento", setup)
        self.assertIn("RELEASE-SOURCE.txt", setup)
        self.assertNotIn("mcp.json", files)
        with TemporaryDirectory() as temporary:
            archive = Path(temporary) / "RpConnector-ChatGPT.zip"
            write_archive(archive, files)
            with ZipFile(archive) as bundle:
                self.assertIsNone(bundle.testzip())
                self.assertEqual({name: bundle.read(name) for name in bundle.namelist()}, files)

    def test_generated_package_preserves_the_selected_endpoint(self):
        for endpoint in (
            "https://gateway.example.net/index.php",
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
                # Agent Plugins 1.0.0 defines the core. OpenAI requires its own
                # OAuth extension on the remote server in the ChatGPT profile.
                self.assertEqual(set(server), {"type", "url", "extensions"})
                self.assertEqual(set(server["extensions"]), {"com.openai"})
                self.assertEqual(set(auth), {"type", "authorizationUrl", "registrationUrl",
                                             "tokenUrl", "client", "resource", "baseScopes", "defaultScopes"})
                self.assertEqual(auth["type"], "oauth")
                self.assertEqual(auth["baseScopes"], ["prstudio.read"])
                self.assertEqual(auth["defaultScopes"], ["prstudio.read", "prstudio.write"])
                self.assertEqual(auth["client"], {"mode": "dcr"})
                self.assertEqual(auth["resource"],endpoint)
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
                    scheme = 'Basic' if state['mode']=='wrong-scheme' else 'Bearer'
                    self.send_header('WWW-Authenticate',scheme+' resource_metadata="'+origin+'/resource"')
                    self.send_header('Content-Length','0');self.end_headers()
                def do_GET(self):
                    calls.append(('GET',self.path,None))
                    if self.path=='/resource':
                        self.reply(200,{'resource':endpoint if state['mode']!='resource' else origin+'/wrong',
                            'authorization_servers':[origin]})
                    elif self.path=='/.well-known/oauth-authorization-server':
                        self.reply(200,{'issuer':origin if state['mode']!='issuer' else origin+'/wrong',
                            'code_challenge_methods_supported':['S256'] if state['mode']!='pkce' else ['plain'],
                            'grant_types_supported':['authorization_code'] if state['mode']!='bad-grant' else ['client_credentials'],
                            'token_endpoint_auth_methods_supported':['none'] if state['mode']!='bad-method' else ['client_secret_basic'],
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
                    cli=root/'cli';cli.mkdir()
                    cli_source=cli/'RpConnector-ChatGPT.zip'
                    cli_source.write_bytes(before)
                    cli_target=cli/'RpConnector-ChatGPT-Collegato.zip'
                    entry=Path(__file__).resolve().parents[2]/'tools/configure_chatgpt.py'
                    result=subprocess.run([sys.executable,'-B',str(entry),str(cli_source),'--endpoint',endpoint],env=dict(os.environ),capture_output=True,timeout=30)
                    self.assertEqual(result.returncode,0,result.stderr.decode('utf-8','replace'))
                    self.assertEqual(cli_source.read_bytes(),before)
                    self.assertEqual(cli_target.read_bytes(),target.read_bytes())
                    snapshot=cli_target.read_bytes()
                    result=subprocess.run([sys.executable,'-B',str(entry),str(cli_source),'--endpoint',endpoint],env=dict(os.environ),capture_output=True,timeout=30)
                    self.assertEqual(result.returncode,1)
                    self.assertEqual(cli_target.read_bytes(),snapshot)
                    delivery=os.environ.get('RPSUITE_QA_CONNECTOR_DELIVERY')
                    if delivery:
                        self.assertEqual(os.name,'nt','distributed CMD requires Windows')
                        source=Path(delivery).resolve();original=source/'RpConnector-ChatGPT.zip'
                        distribution_bytes=original.read_bytes()
                        with ZipFile(original) as bundle:
                            self.assertIsNone(bundle.testzip())
                            self.assertEqual(len(bundle.namelist()),8)
                            self.assertEqual({name:bundle.read(name) for name in bundle.namelist()},chatgpt_files())
                        staged=root/'cmd-delivery';staged.mkdir();deps=staged/'Dipendenze';deps.mkdir()
                        staged_base=staged/original.name;staged_base.write_bytes(distribution_bytes)
                        for name in ('configure_chatgpt.py','Configura-RpConnector-ChatGPT.cmd'):
                            file=source/'Dipendenze'/name
                            self.assertEqual(file.read_bytes(),(entry.parent/name).read_bytes())
                            shutil.copyfile(file,deps/name)
                        runtime=list((source/'Dipendenze/runtime').glob('windows-x64-*'))
                        self.assertEqual(len(runtime),1)
                        # Disposable copy: no writes to the original distribution.
                        shutil.copytree(runtime[0],deps/'runtime'/runtime[0].name)
                        command=[os.environ['COMSPEC'],'/d','/c','Configura-RpConnector-ChatGPT.cmd']
                        for code in (0,1):
                            result=subprocess.run(command,cwd=deps,input=(endpoint+'\n\n').encode('ascii'),
                                env=dict(os.environ),capture_output=True,timeout=60)
                            self.assertEqual(result.returncode,code,result.stdout.decode('utf-8','replace')[-1000:])
                            configured=staged/'RpConnector-ChatGPT-Collegato.zip'
                            with ZipFile(configured) as archive, ZipFile(target) as reference:
                                self.assertIsNone(archive.testzip())
                                self.assertEqual({n:archive.read(n) for n in archive.namelist()},
                                    {n:reference.read(n) for n in reference.namelist()})
                            self.assertEqual(staged_base.read_bytes(),distribution_bytes)
                        self.assertEqual(original.read_bytes(),distribution_bytes)
                        print('PASS distributed CMD and embedded Python: all 8 archive files, HTTPS, no overwrite',flush=True)
                    for mode in ('resource','issuer','pkce','wrong-scheme','bad-grant','bad-method'):
                        state['mode']=mode
                        denied=root/(mode+'.zip')
                        with self.assertRaises(ValueError):configure_archive(base,denied,endpoint)
                        self.assertFalse(denied.exists())
                        self.assertEqual(base.read_bytes(),before)
            finally:
                server.shutdown();thread.join(5);server.server_close()
            self.assertFalse(thread.is_alive())

    def test_archive_rejects_missing_skill_hidden_connection_and_unexpected_file(self):
        from zipfile import ZipInfo
        expected=chatgpt_files()
        variants=[]
        for missing in ('README.md','skills/rpconnector-setup/SKILL.md','assets/logo.png'):
            variants.append((missing,{k:v for k,v in expected.items() if k!=missing}))
        for extra in ('skills/extra/mcp.json','skills/extra/run.exe','.codex-plugin/plugin.json'):
            variants.append((extra,dict(expected,**{extra:b'synthetic invalid file'})))
        manifest=json.loads(expected['plugin.json'])
        manifest['extensions']['com.openai']['apps']='./hidden-app.json'
        variants.append(('manifest apps',dict(expected,**{'plugin.json':json.dumps(manifest).encode()})))
        for malformed in ([],None,'invalid'):
            broken=json.loads(expected['plugin.json']);broken['extensions']=malformed
            variants.append(('extensions type',dict(expected,**{'plugin.json':json.dumps(broken).encode()})))
        variants.append(('wrong skill name',dict(expected,**{'skills/rpconnector-setup/SKILL.md':b'---\nname: wrong\n---\n# fixture\n'})))
        with TemporaryDirectory() as temporary:
            root=Path(temporary)
            for i,(name,files) in enumerate(variants):
                with self.subTest(name=name):
                    base=root/f'base-{i}.zip';target=root/f'out-{i}.zip'
                    write_archive(base,files);before=base.read_bytes()
                    with patch('configure_chatgpt.mcp_connection',side_effect=AssertionError('invalid ZIP contacted network')):
                        with self.assertRaises(ValueError):configure_archive(base,target,'https://wp.example.invalid/mcp')
                    self.assertFalse(target.exists());self.assertEqual(base.read_bytes(),before)
            base=root/'symlink.zip';target=root/'symlink-output.zip'
            with ZipFile(base,'w') as archive:
                for name,value in expected.items():
                    info=ZipInfo(name)
                    info.create_system=3
                    info.external_attr=(0o120777 if name=='assets/logo.png' else 0o100644)<<16
                    archive.writestr(info,value)
            with patch('configure_chatgpt.mcp_connection',side_effect=AssertionError('symlink ZIP contacted network')):
                with self.assertRaises(ValueError):configure_archive(base,target,'https://wp.example.invalid/mcp')
            self.assertFalse(target.exists())

    def test_concurrent_configuration_never_replaces_existing_archive(self):
        from concurrent.futures import ThreadPoolExecutor
        from threading import Barrier
        from configure_chatgpt import mcp_connection
        metadata={key:'https://wp.example.invalid/'+key for key in ('authorization_endpoint','token_endpoint','registration_endpoint')}
        with TemporaryDirectory() as temporary:
            root=Path(temporary);base=root/'base.zip';target=root/'connected.zip'
            write_archive(base,chatgpt_files());before=base.read_bytes()
            gate=Barrier(2)
            def execute(endpoint):
                try:
                    configure_archive(base,target,endpoint)
                    return endpoint
                except FileExistsError:return None
            # Synchronize after both callers checked that the output did not exist.
            # Precompute actual connection objects to avoid concurrent mock state.
            endpoints=('https://wp.example.invalid/a','https://wp.example.invalid/b')
            with patch('configure_chatgpt.read_oauth_discovery',return_value=metadata):
                connections={e:mcp_connection(e) for e in endpoints}
            def connection(endpoint):
                gate.wait(timeout=10)
                return connections[endpoint]
            with patch('configure_chatgpt.mcp_connection',side_effect=connection), ThreadPoolExecutor(max_workers=2) as pool:
                results=list(pool.map(execute,endpoints))
            winners=[x for x in results if x is not None]
            self.assertEqual(len(winners),1,results)
            with ZipFile(target) as archive:
                self.assertIsNone(archive.testzip())
                self.assertEqual(json.loads(archive.read('mcp.json')),connections[winners[0]])
                self.assertEqual(set(archive.namelist()),set(chatgpt_files())|{'mcp.json'})
                for name,value in chatgpt_files().items():self.assertEqual(archive.read(name),value)
            self.assertEqual(base.read_bytes(),before)
            self.assertEqual(list(root.glob('*.tmp')),[])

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
