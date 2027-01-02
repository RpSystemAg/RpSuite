"""Exercise the shipped OAuth ingress and legacy refresh recovery over loopback HTTP."""

from concurrent.futures import ThreadPoolExecutor
from base64 import b64decode
from hashlib import sha256
import hmac
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
from tempfile import TemporaryDirectory
from threading import Thread
import time
from urllib.error import HTTPError
from urllib.parse import parse_qs, urlencode
from urllib.request import Request, urlopen
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer


ROOT = Path(__file__).resolve().parents[2]
GATEWAY = ROOT / 'apps/wordpress/rpsuite-unified-control/standalone-gateway'
PHP = os.environ.get('RPSUITE_PHP', 'php')
PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aF1sAAAAASUVORK5CYII='


class LegacyEndpoint(BaseHTTPRequestHandler):
    def do_POST(self):
        incoming = parse_qs(self.rfile.read(int(self.headers['Content-Length'])).decode('ascii'))
        if incoming.get('grant_type') != ['refresh_token']:
            self.send_error(400)
            return
        status, data = self.server.response
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.end_headers()
        self.wfile.write(json.dumps(data).encode('utf-8'))

    def log_message(self, *_):
        pass


def main():
    php_args = [PHP, '-d', 'display_errors=1', '-d', 'error_reporting=-1']
    if os.name == 'nt':
        php_executable = shutil.which(PHP)
        openssl_extension = Path(php_executable).parent / 'ext/php_openssl.dll' if php_executable else None
        if openssl_extension and openssl_extension.is_file():
            php_args += ['-d', f'extension_dir={openssl_extension.parent}', '-d', 'extension=openssl']
            if (openssl_extension.parent / 'php_curl.dll').is_file():
                php_args += ['-d', 'extension=curl']
    with TemporaryDirectory() as temporary, ThreadingHTTPServer(('127.0.0.1', 0), LegacyEndpoint) as backend:
        base = Path(temporary)
        standalone = base / 'plugins/rpsuite/standalone-gateway'
        shutil.copytree(GATEWAY, standalone)
        state_dir = base / 'prstudio-unified-private'
        state_dir.mkdir()
        state_file = state_dir / 'gateway-state.php'
        prefix = '<?php http_response_code(404); exit; ?>\n'
        with socket.socket() as reserve:
            reserve.bind(('127.0.0.1', 0))
            port = reserve.getsockname()[1]
        resource = f'http://127.0.0.1:{port}/index.php'
        client = 'fixture-oauth-client'
        state = {'secret': secrets.token_hex(32), 'generation': 1, 'issuer': resource,
                 'mcp_url': resource, 'tokens': {},
                 'wordpress_token_url': f'http://127.0.0.1:{backend.server_port}/oauth/token'}
        job_id = 'job_' + secrets.token_hex(12)
        other_client = 'separate-fixture-client'
        other_token = 'prstudio_at_other_' + secrets.token_urlsafe(34)
        binary = b64decode(PNG, validate=True)
        delivery = {'available': True, 'status': 'mcp_image_block', 'bytes': len(binary), 'sha256': sha256(binary).hexdigest()}
        state['jobs'] = {job_id: {
            'job_id': job_id, 'principal_hash': sha256(client.encode()).hexdigest(),
            'fingerprint': secrets.token_hex(32), 'plan_hash': secrets.token_hex(32),
            'status': 'completed', 'result': {'ok': True, 'status': 'completed', 'image_delivery': delivery},
            'created_at': int(time.time()), 'updated_at': int(time.time()),
        }}
        state['tokens']['other'] = {
            'access_hash': hmac.digest(bytes.fromhex(state['secret']), other_token.encode(), 'sha256').hex(),
            'access_exp': int(time.time()) + 600, 'scope': 'prstudio.read', 'client_id': other_client, 'generation': 1,
        }
        (state_dir / f'image-{job_id}.php').write_text(
            prefix + 'image/png\n' + delivery['sha256'] + '\n' + PNG, encoding='ascii', newline='\n')
        state_file.write_text(prefix + json.dumps(state), encoding='utf-8', newline='\n')
        Thread(target=backend.serve_forever, daemon=True).start()
        server = subprocess.Popen([*php_args, '-S', f'127.0.0.1:{port}', '-t', standalone],
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

        def renew(refresh, client_id=client, target=resource):
            body = urlencode({'grant_type':'refresh_token', 'client_id':client_id,
                              'refresh_token':refresh, 'resource':target}).encode('ascii')
            request = Request(resource + '?oauth=token', body,
                              {'Content-Type': 'application/x-www-form-urlencoded'})
            try:
                with urlopen(request, timeout=12) as result:
                    return result.status, json.load(result), result.headers
            except HTTPError as result:
                return result.code, json.load(result), result.headers

        def exchange_approved(scope, renewable=None, code_generation=None, override=None, replay=False,
                              client_id=client, redirect_uri=None):
            # Fixture only: the production authorization endpoint writes this
            # record only after logged-in admin consent and a valid nonce.
            code_id = secrets.token_hex(10)
            code = 'prstudio_ac_' + code_id + '_' + secrets.token_urlsafe(32)
            verifier = secrets.token_urlsafe(48)
            from base64 import urlsafe_b64encode
            challenge = urlsafe_b64encode(sha256(verifier.encode()).digest()).decode().rstrip('=')
            saved = json.loads(state_file.read_text(encoding='utf-8').split('\n',1)[1])
            redirect_uri = redirect_uri or resource + '/callback'
            record = {'hash': hmac.digest(bytes.fromhex(saved['secret']), code.encode(), 'sha256').hex(),
                      'client_id': client_id, 'redirect_uri': redirect_uri,
                      'scope': scope, 'resource': resource, 'code_challenge': challenge,
                      'generation': saved['generation'] if code_generation is None else code_generation,
                      'expires_at': int(time.time()) + 60}
            if renewable is not None:
                record['renewable'] = renewable
            if not isinstance(saved.get('codes'), dict):
                saved['codes'] = {}
            saved['codes'][code_id] = record
            state_file.write_text(prefix + json.dumps(saved), encoding='utf-8', newline='\n')
            payload={'grant_type':'authorization_code','client_id':client_id,'code':code,
                     'code_verifier':verifier,'resource':resource,'redirect_uri':redirect_uri}
            payload.update(override or {})
            body=urlencode(payload).encode('ascii')
            request=Request(resource+'?oauth=token',body,{'Content-Type':'application/x-www-form-urlencoded'})
            def exchange():
                try:
                    with urlopen(request,timeout=12) as result:return result.status,json.load(result)
                except HTTPError as result:return result.code,json.load(result)
            result=exchange()
            if replay:
                assert result[0]==200
                second=exchange()
                assert second[0]==400 and second[1]['error']=='invalid_grant'
            return result

        def tools_status(access):
            request = Request(resource, b'{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}',
                              {'Content-Type':'application/json', 'Authorization':f'Bearer {access}',
                               'MCP-Protocol-Version':'2025-11-25'})
            try:
                with urlopen(request, timeout=12) as result:
                    return result.status
            except HTTPError as result:
                return result.code

        def tool_page(access, cursor=None):
            params = {} if cursor is None else {'cursor':cursor}
            body = json.dumps({'jsonrpc':'2.0','id':27,'method':'tools/list','params':params}).encode()
            headers = {'Content-Type':'application/json','MCP-Protocol-Version':'2025-11-25'}
            if access is not None:
                headers['Authorization'] = f'Bearer {access}'
            try:
                with urlopen(Request(resource,body,headers),timeout=12) as result:
                    return result.status,json.load(result)
            except HTTPError as result:
                return result.code,json.load(result)

        def verify_protocol(access):
            modern = '2026-07-28'
            def rpc(method, params=None, protocol=modern, *, token=access, negotiated=True, route=None):
                values = dict(params or {})
                headers = {'Content-Type':'application/json','Authorization':f'Bearer {token}',
                           'Accept':'application/json, text/event-stream'}
                if protocol:
                    headers['MCP-Protocol-Version'] = protocol
                if protocol == modern:
                    capabilities = {'extensions':{'io.modelcontextprotocol/tasks':{}}} if negotiated else {}
                    values['_meta'] = {'io.modelcontextprotocol/protocolVersion':modern,
                                       'io.modelcontextprotocol/clientCapabilities':capabilities}
                    headers['Mcp-Method'] = method
                    if route:
                        headers['Mcp-Name'] = route
                body = json.dumps({'jsonrpc':'2.0','id':42,'method':method,'params':values}).encode()
                try:
                    with urlopen(Request(resource,body,headers),timeout=12) as result:
                        return result.status,json.load(result),result.headers
                except HTTPError as result:
                    with result:
                        return result.code,json.load(result),result.headers

            for revision in ('2025-03-26','2025-06-18','2025-11-25'):
                status, wire, headers = rpc('initialize', {'protocolVersion':revision,
                    'clientInfo':{'name':'synthetic-client','version':'1.0'},'capabilities':{}}, protocol=None)
                assert status==200 and wire['result']['protocolVersion']==revision
                assert headers['MCP-Protocol-Version']==revision
                assert rpc('ping',protocol=revision)[1]['result']=={}, 'ping must return an empty JSON object'
            status, wire, headers = rpc('server/discover')
            assert status==200 and headers['MCP-Protocol-Version']==modern
            assert modern in wire['result']['supportedVersions']
            assert 'io.modelcontextprotocol/tasks' in wire['result']['capabilities']['extensions']
            assert rpc('initialize')[0]==404
            assert rpc('server/discover',protocol='2099-12-31')[1]['error']['code']==-32022
            assert rpc('tools/list')[1]['result']['resultType']=='complete'
            task = {'taskId':job_id}
            assert rpc('tasks/get',task,route='wrong')[1]['error']['code']==-32020
            assert rpc('tasks/get',task,route=job_id,negotiated=False)[1]['error']['code']==-32021
            assert rpc('tasks/get',task,route=job_id,token=other_token)[0]==403
            received = rpc('tasks/get',task,route=job_id)[1]['result']
            assert received['status']=='completed' and received['taskId']==job_id
            assert received['result']['structuredContent']['image_delivery']==delivery
            for invalid in (task, dict(task,inputResponses=[]), dict(task,inputResponses=None)):
                assert rpc('tasks/update',invalid,route=job_id)[1]['error']['code']==-32602
            assert rpc('tasks/update',dict(task,inputResponses={}),route=job_id)[1]['result']['resultType']=='complete'
            assert rpc('tasks/get',task,route=job_id)[1]['result']==received
            status, wire, headers = rpc('tasks/cancel',task,route=job_id,token=other_token)
            assert status==403 and wire['error']=='insufficient_scope'
            assert 'resource_metadata="' in headers['WWW-Authenticate']
            print('PASS 3 legacy handshakes, ping, stateless discovery, task state and scope isolation')

        def verify_public_catalog(access):
            expected = json.loads((GATEWAY/'public-tools.json').read_text(encoding='utf-8'))
            seen = {}
            cursors = set()
            cursor = None
            for _ in range(len(expected)+1):
                status,wire = tool_page(access,cursor)
                assert status==200 and wire['id']==27
                result = wire['result']
                assert result['_meta']['rpsuite.catalog_source']=='packaged_local_fallback'
                assert result['_meta']['rpsuite.wordpress_backend_available'] is False
                assert isinstance(result['tools'],list) and result['tools']
                for tool in result['tools']:
                    name = tool['name']
                    assert name in expected and name not in seen
                    wanted = {k:v for k,v in expected[name].items() if k!='outputSchema'}
                    wanted['inputSchema'] = {k:v for k,v in wanted['inputSchema'].items()
                                             if k not in ('anyOf','oneOf','allOf')}
                    assert tool==wanted, f'wire descriptor mismatch: {name}'
                    assert isinstance(tool['inputSchema'],dict)
                    seen[name]=tool
                cursor=result.get('nextCursor')
                if not cursor:
                    break
                assert cursor not in cursors
                cursors.add(cursor)
            else:
                raise AssertionError('tools/list pagination did not terminate')
            assert set(seen)==set(expected)
            assert tool_page(access,'!invalid!')[0]==400
            assert tool_page(None)[0]==401
            print(f'PASS HTTP public tools/list: {len(seen)} exact descriptors, {len(cursors)+1} pages, invalid cursor and anonymous denied')

        def image_job(access, tool, job=job_id):
            body = json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call',
                               'params': {'name': tool, 'arguments': {'job_id': job}}}).encode()
            request = Request(resource, body, {'Content-Type': 'application/json',
                              'Authorization': f'Bearer {access}', 'MCP-Protocol-Version': '2025-11-25'})
            try:
                with urlopen(request, timeout=12) as result:
                    return result.status, json.load(result)
            except HTTPError as result:
                return result.code, json.load(result)

        try:
            for _ in range(60):
                try:
                    with socket.create_connection(('127.0.0.1', port), timeout=.2):
                        break
                except OSError:
                    time.sleep(.1)
            else:
                raise RuntimeError('Test gateway did not listen')
            def register(redirects):
                body=json.dumps({'client_name':'isolated DCR fixture','redirect_uris':redirects,
                    'scope':'prstudio.read prstudio.read unsupported.scope'}).encode()
                req=Request(resource+'?oauth=register',body,{'Content-Type':'application/json'})
                try:
                    with urlopen(req,timeout=12) as res:return res.status,json.load(res)
                except HTTPError as res:return res.code,json.load(res)

            def read_state():
                return json.loads(state_file.read_text(encoding='utf-8').partition(chr(10))[2])
            initial_clients=read_state().get('clients',{})
            for redirect in ('http://example.invalid/callback','https://chatgpt.com.example.invalid/callback',
                             'https://console.mistral.ai.example.invalid/callback','https://evil.console.mistral.ai/callback',
                             'https://user@chatgpt.com/callback','https://chatgpt.com/callback#fragment',
                             'http://[::2]:12345/callback','ftp://localhost/callback'):
                code,body=register([redirect])
                assert code==400 and body['error']=='invalid_client_metadata', ('unexpected redirect admission',redirect,code)
                assert read_state().get('clients',{})==initial_clients
            for redirect in (resource+'/callback','http://[::1]:12345/callback','https://chatgpt.com/callback',
                             'https://console.mistral.ai/oauth/callback'):
                code,body=register([redirect,redirect])
                assert code==201, ('DCR valid loopback or approved origin refused',redirect,code)
                assert body['redirect_uris']==[redirect] and body['scope']=='prstudio.read'
                assert body['token_endpoint_auth_method']=='none' and 'client_secret' not in body
                assert read_state()['clients'][body['client_id']]==body
                if redirect == 'https://console.mistral.ai/oauth/callback':
                    mistral_client = body['client_id']
            assert len(read_state()['clients'])==len(initial_clients)+4
            print('QA_ACCEPTANCE '+json.dumps({'obligation':'interface:gateway-registration',
                'check':'registered-and-denied','oracle':'real-http-dcr-registry-readback','pass':True}),flush=True)
            mistral_status,mistral_tokens=exchange_approved('prstudio.read',client_id=mistral_client,
                redirect_uri='https://console.mistral.ai/oauth/callback')
            assert mistral_status==200 and mistral_tokens['scope']=='prstudio.read'
            assert tools_status(mistral_tokens['access_token'])==200
            print('QA_ACCEPTANCE '+json.dumps({'obligation':'interface:mistral-oauth-read-only',
                'check':'registered-callback-token-tools-list','oracle':'http-token-exchange-and-authenticated-tools-list','pass':True}),flush=True)
            for override,error in (({'code_verifier':'short'},'invalid_grant'),
                                   ({'code_verifier':'x'*64},'invalid_grant'),
                                   ({'client_id':'foreign-client'},'invalid_grant'),
                                   ({'redirect_uri':resource+'/wrong'},'invalid_grant'),
                                   ({'resource':resource+'/foreign'},'invalid_target')):
                before=read_state()['tokens']
                denied=exchange_approved('prstudio.read',override=override)
                assert denied[0]==400 and denied[1]['error']==error
                assert read_state()['tokens']==before
            print('QA_ACCEPTANCE '+json.dumps({'obligation':'interface:gateway-code-exchange','check':'pkce-client-resource-denial','oracle':'real-http-denials-no-token-issued','pass':True}),flush=True)
            plain_scope = 'prstudio.read prstudio.write'
            first_status, session_only = exchange_approved('prstudio.read', replay=True)
            assert first_status == 200 and 'refresh_token' not in session_only
            print('QA_ACCEPTANCE '+json.dumps({'obligation':'interface:gateway-code-exchange','check':'single-use','oracle':'successful-exchange-replay-rejected','pass':True}),flush=True)
            status, approved = exchange_approved(plain_scope, renewable=True)
            assert status == 200 and approved.get('refresh_token'), 'approved persistent grant must renew without offline_access'
            assert approved['scope'] == plain_scope
            assert tools_status(session_only['access_token']) == 200, 'new grant must not evict active access-only token'
            assert renew(approved['refresh_token'], 'different-client')[0] == 400
            assert renew(approved['refresh_token'], target=resource + '/foreign')[0] == 400
            saved = json.loads(state_file.read_text(encoding='utf-8').split('\n',1)[1])
            token_id = approved['access_token'].split('_')[2]
            saved['tokens'][token_id]['access_exp'] = int(time.time()) - 1
            state_file.write_text(prefix + json.dumps(saved), encoding='utf-8', newline='\n')
            assert tools_status(approved['access_token']) == 401
            status, rotated, _ = renew(approved['refresh_token'])
            assert status == 200 and rotated.get('refresh_token') and rotated['scope'] == plain_scope
            assert tools_status(rotated['access_token']) == 200
            for _ in range(36):
                status, result = exchange_approved('prstudio.read', renewable=False)
                assert status == 200 and 'refresh_token' not in result
            assert tools_status(session_only['access_token']) == 200
            assert tools_status(rotated['access_token']) == 200, 'compaction must retain valid grants'
            assert renew(rotated['refresh_token'])[0] == 200
            status, denied = exchange_approved(plain_scope, renewable=True, code_generation=0)
            assert status == 400 and denied['error'] == 'invalid_grant'
            print('PASS explicitly renewable read/write grants without offline_access; active access-only and renewable grants survive compaction')
            unknown_refresh = 'prstudio_rt_legacy_' + secrets.token_urlsafe(34)
            for upstream, payload in ((429, {'code':'too_many_requests'}), (503, {'code':'temporarily_unavailable'}),
                                      (502, {'error':'gateway_error'}), (200, {'unexpected':True})):
                backend.response = upstream, payload
                status, result, headers = renew(unknown_refresh)
                assert status == 503 and result.get('error') == 'temporarily_unavailable' and headers['Retry-After'] == '5', (
                    upstream, status, result.get('error'), headers['Retry-After'])
            print('PASS transient legacy refresh failures and malformed responses request retry')
            for error in ('invalid_grant','invalid_target'):
                backend.response = 400, {'code':error, 'data':{'status':400}}
                status, result, _ = renew(unknown_refresh)
                assert status == 400 and result['error'] == error, (status, result, error)
            print('PASS explicit legacy rejection remains an OAuth error')
            access = 'prstudio_at_fixture_' + secrets.token_urlsafe(32)
            refresh = 'prstudio_rt_fixture_' + secrets.token_urlsafe(36)
            scope = 'prstudio.read offline_access'
            backend.response = 200, {'access_token':access, 'refresh_token':refresh, 'resource':resource}
            assert renew(unknown_refresh)[0] == 503
            assert renew(unknown_refresh, target=resource + '/foreign')[1].get('error') == 'invalid_target'
            backend.response = 200, {'access_token':access, 'refresh_token':refresh, 'expires_in':14400,
                                     'scope':scope, 'token_type':'Bearer', 'resource':resource}
            success, result, _ = renew(unknown_refresh)
            assert success == 200 and result['access_token'] == access and tools_status(access) == 200
            state = json.loads(state_file.read_text(encoding='utf-8').split('\n',1)[1])
            state['tokens']['fixture']['access_exp'] = int(time.time()) - 1
            state_file.write_text(prefix + json.dumps(state), encoding='utf-8', newline='\n')
            assert tools_status(access) == 401
            with ThreadPoolExecutor(max_workers=2) as pool:
                first, second = list(pool.map(lambda _: renew(refresh), range(2)))
            assert first[0] == second[0] == 200 and first[1] == second[1], (
                first[0], second[0], first[1].get('error'), second[1].get('error'))
            renewed = first[1]
            assert renewed['scope'] == scope and renewed['access_token'] != access
            assert tools_status(renewed['access_token']) == 200
            verify_public_catalog(renewed['access_token'])
            verify_protocol(renewed['access_token'])
            assert renew(refresh, 'foreign-client')[0] == 400
            assert renew(refresh, target=resource + '/foreign')[0] == 400
            print('PASS expiry, silent refresh, concurrent retries and unchanged connection scope')
            for operation in ('prstudio_job', 'prstudio_recover'):
                status, response = image_job(renewed['access_token'], operation)
                assert status == 200 and 'result' in response, (operation, status, response)
                returned = response['result']
                assert returned['structuredContent'].get('image_delivery') == delivery, operation
                pixels = [part for part in returned['content'] if part['type'] == 'image']
                assert len(pixels) == 1 and pixels[0]['mimeType'] == 'image/png', operation
                assert b64decode(pixels[0]['data'], validate=True) == binary, operation
                denied, response = image_job(other_token, operation)
                assert denied == 403 and all(part['type'] != 'image' for part in response['result']['content']), operation
            print('PASS authenticated job and recovery deliver the same pixels after refresh, with owner isolation')
            # Real gateway process restart, with independent persisted registry readback.
            registry_before=read_state()['clients']
            server.terminate();server.wait(timeout=12)
            server=subprocess.Popen([*php_args,'-S',f'127.0.0.1:{port}','-t',standalone],
                                    stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
            for _ in range(60):
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.2):break
                except OSError:time.sleep(.1)
            else:raise RuntimeError('Restarted gateway did not listen')
            assert read_state()['clients']==registry_before
            assert tools_status(renewed['access_token'])==200
            assert image_job(renewed['access_token'],'prstudio_recover')[0]==200
            print('QA_ACCEPTANCE '+json.dumps({'obligation':'interface:gateway-registration','check':'restart-persistence','oracle':'gateway-process-restart-registry-readback','pass':True}),flush=True)
            print('QA_ACCEPTANCE '+json.dumps({'obligation':'interface:gateway-refresh','check':'rotation-retry-isolation-restart','oracle':'actual-http-refresh-concurrent-replay-owner-restart','pass':True}),flush=True)
            state = json.loads(state_file.read_text(encoding='utf-8').split('\n',1)[1])
            state['generation'] += 1
            state_file.write_text(prefix + json.dumps(state), encoding='utf-8', newline='\n')
            assert renew(renewed['refresh_token'])[0] == 400 and tools_status(renewed['access_token']) == 401
            print('PASS explicit revocation disables both access and refresh')
            print('QA_ACCEPTANCE '+json.dumps({'obligation':'interface:gateway-refresh','check':'revocation','oracle':'revoked-access-refresh-denied','pass':True}),flush=True)
        finally:
            server.terminate()
            server.wait(timeout=12)
            backend.shutdown()


if __name__ == '__main__':
    main()
