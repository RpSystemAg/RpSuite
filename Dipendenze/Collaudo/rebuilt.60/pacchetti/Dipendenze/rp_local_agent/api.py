from __future__ import annotations
from . import __release__, __version__
import hashlib,hmac,json,secrets,threading,time,urllib.parse,uuid
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
from .lease_heartbeat import LeaseHeartbeat
from .registry_provider import REGISTRY_EFFECT_ACTIONS
from . import local_effect
from .supervisor import IdempotencyConflict,LeaseError

def browser_execution_rejected(result):
    """Never mark an explicit Browser rejection as a successful Local receipt."""
    if not isinstance(result,dict):return False
    if result.get('ok') is False:return True
    nested=result.get('result')
    return isinstance(nested,dict) and nested.get('ok') is False

def browser_execution_incomplete(result):
    """A pending response is not a receipt confirming an executed browser operation.

    Inspect the top-level message and the one-level resident wrapper only.
    An explicit terminal=True takes precedence over a status string.
    """
    if not isinstance(result, dict):
        return False
    for envelope in (result, result.get('result')):
        if not isinstance(envelope, dict):
            continue
        if envelope.get('terminal') is False:
            return True
        status = str(envelope.get('status') or '').strip().lower()
        if status in ('queued', 'pending', 'running', 'in_progress', 'in-progress') and envelope.get('terminal') is not True:
            return True
    return False


class RequestBodyError(ValueError):
    def __init__(self,code,status=400):
        super().__init__(code)
        self.code=code
        self.status=status

class AgentHTTPServer(ThreadingHTTPServer):
    daemon_threads=True;allow_reuse_address=True

class Api:
    operation_lease_seconds = 60
    operation_heartbeat_interval = 10

    def __init__(self,host,port,task_store,browser,dispatcher,supervisor,wp,worker,pair_code_getter,*,bridge=None,browser_identity=None,native_secret=''):
        self.host=host;self.port=port;self.tasks=task_store;self.browser=browser;self.dispatcher=dispatcher;self.supervisor=supervisor;self.wp=wp;self.worker=worker;self.pair_code_getter=pair_code_getter;self.bridge=bridge;self.browser_identity=browser_identity;self.native_secret=str(native_secret or '');self.server=None;self._native_bootstrap_lock=threading.RLock()
    def start(self):
        api=self
        class H(BaseHTTPRequestHandler):
            server_version='RP-Local-Agent/3.1.0.83'
            def log_message(self,fmt,*args):pass
            def _json(self,status,obj):
                b=json.dumps(obj,ensure_ascii=False,separators=(',',':')).encode();self.send_response(status);self.send_header('Content-Type','application/json');self.send_header('Content-Length',str(len(b)));self.send_header('Cache-Control','no-store');self.send_header('X-Content-Type-Options','nosniff');self.end_headers();self.wfile.write(b)
            def _raw_body(self):
                if hasattr(self,'_body_cache'):return self._body_cache
                if self.headers.get('Transfer-Encoding'):
                    raise RequestBodyError('transfer_encoding_unsupported')
                values=self.headers.get_all('Content-Length') or []
                if len(values)>1:
                    raise RequestBodyError('duplicate_content_length')
                raw=values[0].strip() if values else '0'
                if not raw or len(raw)>10 or not raw.isascii() or not raw.isdecimal():
                    raise RequestBodyError('invalid_content_length')
                n=int(raw)
                if n>16*1024*1024:
                    raise RequestBodyError('request_body_too_large',413)
                body=self.rfile.read(n) if n else b''
                if len(body)!=n:
                    raise RequestBodyError('incomplete_request_body')
                self._body_cache=body
                return body
            def _body(self):
                body=self._raw_body()
                try:obj=json.loads(body or b'{}')
                except (json.JSONDecodeError,UnicodeDecodeError) as exc:
                    raise RequestBodyError('invalid_json') from exc
                if not isinstance(obj,dict):
                    raise RequestBodyError('json_object_required')
                return obj
            @staticmethod
            def _caps(dev):
                raw=(dev or {}).get('capabilities') or '{}'
                if isinstance(raw,dict):return raw
                try:parsed=json.loads(raw)
                except (TypeError,ValueError):return {}
                return parsed if isinstance(parsed,dict) else {}
            def _device(self):
                d=api.tasks.authenticate_credential(self.headers.get('X-PRStudio-Device-Key',''),self.headers.get('X-RP-Session-Token',''))
                if not d:self._json(401,{'code':'AUTH_EXPIRED','message':'Device/session credential invalid, expired or revoked.'});return None
                api.tasks.verify_signed_request(d,self.command,self.path,self.headers.get('X-RP-Timestamp',''),self.headers.get('X-RP-Nonce',''),self.headers.get('X-RP-Signature',''),self._raw_body())
                return d
            def _browser_bridge_device(self):
                d=self._device()
                if not d:return None
                caps=self._caps(d)
                if caps.get('browserBridgeClient') is not True or caps.get('localTaskExecutor') is not False:
                    self._json(403,{'code':'BROWSER_BRIDGE_ROLE_REQUIRED','message':'This endpoint accepts only the Native Messaging browser bridge credential.'});return None
                return d
            def do_GET(self):self._route('GET')
            def do_POST(self):self._route('POST')
            def do_DELETE(self):self._route('DELETE')
            def _playwright_execute(self,dev):
                b=self._body();caps=self._caps(dev);raw_action=b.get('action');action=raw_action.strip() if isinstance(raw_action,str) else '';args=b.get('arguments') or {};binding=b.get('binding') or {}
                request_device_id=str(dev.get('device_id') or '')
                if not request_device_id:return self._json(403,{'ok':False,'code':'browser_device_identity_required'})
                if not isinstance(args,dict) or not isinstance(binding,dict):
                    return self._json(400,{'ok':False,'code':'browser_arguments_binding_must_be_objects'})
                if not action:return self._json(400,{'ok':False,'handled':False,'pre_dispatch':True,'dispatch_state':'not_dispatched','reason':'playwright_action_required'})
                trusted_profile=str(caps.get('nativeProfileInstanceId') or '')
                trusted_family=str(caps.get('browserFamily') or '').lower()
                profile_id=str(b.get('profile_instance_id') or trusted_profile)
                family=str(b.get('browser_family') or args.get('browser_family') or args.get('browser') or trusted_family).lower()
                if not trusted_profile or not profile_id or profile_id!=trusted_profile:
                    return self._json(403,{'ok':False,'code':'browser_profile_device_scope_mismatch'})
                if not trusted_family or family!=trusted_family:
                    return self._json(403,{'ok':False,'code':'browser_family_device_scope_mismatch'})
                # Fail closed before mutation intent whenever the requested real browser/profile is not connected.
                try:
                    if api.bridge:api.bridge.resolve(profile_instance_id=profile_id,browser_family=family)
                    else:raise RuntimeError('browser_extension_required')
                except Exception as exc:
                    return self._json(200,{'ok':False,'handled':False,'pre_dispatch':True,'dispatch_state':'not_dispatched','reason':str(exc),'code':'browser_extension_required' if 'browser_extension_required' in str(exc) else 'browser_binding_unavailable'})
                oid=str(b.get('objective_id') or ('browser:'+str(uuid.uuid4())))
                api.supervisor.create_objective(oid,work_id=str(b.get('work_id') or ''),correlation_id=str(b.get('task_id') or b.get('correlation_id') or ''))
                mc=api.dispatcher.mutation_class(action)
                normalized={'action':action,'arguments':args,'binding':binding,'profile_instance_id':profile_id,'browser_family':family,'request_device_id':request_device_id}
                idem=b.get('idempotency_key') or args.get('idempotency_key')
                op=api.supervisor.plan_operation(oid,'browser_extension',action,str(binding.get('chrome_tab_id') or binding.get('tab_id') or profile_id or ''),normalized,mc,idem)
                # Idempotency is a recovery contract, not just a UNIQUE constraint. Never re-dispatch
                # a completed mutation whose application effect has not been reconciled.
                status=str(op.get('status') or '')
                verification=str(op.get('verification_state') or '')
                if status=='completed':
                    try:receipt=json.loads(op.get('receipt') or '{}')
                    except Exception:receipt={}
                    if mc!='mutation' or verification in ('verified','recovered_verified'):
                        return self._json(200,{'ok':True,'handled':True,'deduplicated':True,'delivery_attempted':False,'operation_id':op['operation_id'],'mutation_class':mc,'receipt':receipt,'result':receipt.get('browser') if isinstance(receipt,dict) else None})
                    return self._json(200,{'ok':False,'handled':True,'deduplicated':True,'uncertain':True,'do_not_replay':True,'readback_required_before_retry':True,'delivery_attempted':False,'operation_id':op['operation_id'],'mutation_class':mc,'verification_state':verification or 'unverified','receipt':receipt,'result':receipt.get('browser') if isinstance(receipt,dict) else None})
                if mc=='mutation' and (bool(op.get('do_not_replay')) or status=='blocked'):
                    try:receipt=json.loads(op.get('receipt') or '{}')
                    except Exception:receipt={}
                    return self._json(200,{'ok':False,'handled':True,'deduplicated':True,'uncertain':True,'do_not_replay':True,'readback_required_before_retry':True,'delivery_attempted':False,'operation_id':op['operation_id'],'mutation_class':mc,'verification_state':verification or 'readback_required','receipt':receipt,'result':receipt.get('browser') if isinstance(receipt,dict) else None})
                if status in ('failed','cancelled'):
                    return self._json(200,{'ok':False,'handled':True,'deduplicated':True,'delivery_attempted':False,'operation_id':op['operation_id'],'mutation_class':mc,'error':'prior_operation_'+status})

                max_attempts=2 if mc=='read_only' else 1
                for attempt in range(1,max_attempts+1):
                    try:
                        cl=api.supervisor.claim(op['operation_id'],'browser-extension-api',60);api.supervisor.mark_running(op['operation_id'],cl['lease_token'],cl['fence_version'])
                    except Exception as exc:
                        return self._json(200,{'ok':False,'handled':True,'delivery_attempted':False,'operation_id':op['operation_id'],'mutation_class':mc,'error':str(exc),'type':type(exc).__name__})
                    if mc=='mutation':api.supervisor.begin_mutation(op['operation_id'],cl['lease_token'],cl['fence_version'],{'source':'browser-extension-api','browser_family':family,'profile_instance_id':profile_id,'binding':binding})
                    try:
                        result=api.browser.execute_extension(action,args,binding,profile_id,family)
                        if browser_execution_rejected(result):
                            # A resident rejection may occur after side effects.
                            # Reuse the existing supervised uncertain-mutation
                            # branch; never complete or auto-retry a mutation.
                            raise RuntimeError('browser_resident_result_rejected_outcome_unverified')
                        if browser_execution_incomplete(result):
                            # Never mark an in-flight task completed or blindly repeat a mutation.
                            raise RuntimeError('browser_resident_response_not_terminal_outcome_unverified')
                        receipt={'action':action,'browser':result,'binding':binding,'readback':result.get('result') if isinstance(result,dict) else None,'attempt':attempt}
                        rr=api.supervisor.complete(op['operation_id'],cl['lease_token'],cl['fence_version'],receipt,verified=(mc!='mutation'))
                        return self._json(200,{'ok':True,'handled':True,'delivery_attempted':True,'attempt':attempt,'operation_id':op['operation_id'],'mutation_class':mc,'receipt':rr,'result':result})
                    except Exception as exc:
                        failure={'message':str(exc),'type':type(exc).__name__,'attempt':attempt}
                        if mc=='mutation':
                            api.supervisor.mutation_uncertain(op['operation_id'],cl['lease_token'],cl['fence_version'],'browser_exception_after_mutation_intent:'+type(exc).__name__)
                            return self._json(200,{'ok':False,'handled':True,'delivery_attempted':True,'uncertain':True,'do_not_replay':True,'readback_required_before_retry':True,'operation_id':op['operation_id'],'mutation_class':mc,'error':str(exc),'type':type(exc).__name__})
                        if attempt<max_attempts:
                            try:
                                api.supervisor.retry_read_only(op['operation_id'],cl['lease_token'],cl['fence_version'],failure)
                                continue
                            except Exception as retry_exc:
                                return self._json(200,{'ok':False,'handled':True,'delivery_attempted':True,'operation_id':op['operation_id'],'mutation_class':mc,'error':str(retry_exc),'type':type(retry_exc).__name__,'retry_blocked':True})
                        api.supervisor.fail(op['operation_id'],cl['lease_token'],cl['fence_version'],failure)
                        return self._json(200,{'ok':False,'handled':True,'delivery_attempted':True,'attempt':attempt,'operation_id':op['operation_id'],'mutation_class':mc,'error':str(exc),'type':type(exc).__name__})
                return self._json(500,{'ok':False,'handled':True,'operation_id':op['operation_id'],'error':'playwright_attempt_loop_exhausted'})

            def _playwright_verify(self,dev):
                b=self._body();opid=str(b.get('operation_id') or '')
                if not opid:return self._json(400,{'ok':False,'code':'operation_id_required'})
                op=api.supervisor.get_operation(opid)
                if not op:return self._json(404,{'ok':False,'code':'operation_not_found'})
                if op.get('provider')!='browser_extension' or op.get('mutation_class')!='mutation':
                    return self._json(409,{'ok':False,'code':'browser_mutation_operation_required'})
                # A role-authorized browser credential is not authorized to verify
                # another browser device's mutation. Historical unbound entries
                # must be manually reconciled instead of silently accepted.
                try:original=json.loads(op.get('normalized_args') or '{}')
                except (TypeError,ValueError):original={}
                owner=str(original.get('request_device_id') or '') if isinstance(original,dict) else ''
                if not owner or owner!=str(dev.get('device_id') or ''):
                    return self._json(403,{'ok':False,'code':'browser_receipt_device_scope_mismatch'})
                obj=api.supervisor.get_objective(op['objective_id']) or {}
                supplied_objective=str(b.get('objective_id') or '')
                supplied_task=str(b.get('task_id') or '')
                if supplied_objective and supplied_objective!=str(op['objective_id']):return self._json(409,{'ok':False,'code':'objective_mismatch'})
                correlation=str(obj.get('correlation_id') or '')
                if supplied_task and correlation and supplied_task!=correlation:return self._json(409,{'ok':False,'code':'task_correlation_mismatch'})
                if str(op.get('status') or '') not in ('completed','blocked'):
                    return self._json(409,{'ok':False,'code':'mutation_not_ready_for_verification','operation_id':opid,'status':op.get('status')})
                if 'postcondition_verified' not in b or not isinstance(b.get('postcondition_verified'),bool):
                    return self._json(400,{'ok':False,'code':'postcondition_verdict_required','operation_id':opid})
                if 'readback' not in b or (b.get('postcondition_verified') is True and b.get('readback') is None):
                    return self._json(400,{'ok':False,'code':'readback_required','operation_id':opid})
                verified=b.get('postcondition_verified') is True
                readback=b.get('readback')
                rr=api.supervisor.reconcile_mutation(opid,readback,postcondition_verified=verified,replay_safe=False)
                return self._json(200,{'ok':rr.get('status')=='completed','handled':True,'operation_id':opid,**rr})
            def _route(self,method):
                try:
                    u=urllib.parse.urlparse(self.path);p=u.path;q=urllib.parse.parse_qs(u.query)
                    if api.bridge and str(self.headers.get('Upgrade','')).lower()=='websocket' and p.startswith('/browser-bridge/'):
                        if api.bridge.handle_websocket(self,p,q):return
                    if method=='GET' and p in ('/','/setup'):
                        paired=bool(api.wp.creds());bridge=api.browser.official_extension_status();html=f'''<!doctype html><meta charset="utf-8"><title>RP Local Agent</title><style>body{{font:16px system-ui;max-width:760px;margin:40px auto;padding:0 20px}}input,button{{font:inherit;padding:9px;width:100%;box-sizing:border-box;margin:5px 0 14px}}code{{font-size:20px}}.ok{{color:#176b32}}</style><h1>RP Local Agent 3.1.0.83</h1><p>Local API: <code>127.0.0.1:{api.port}</code></p><p>WordPress: <b id="wp-status" >{'pairing saved, awaiting confirmation' if paired else 'not connected'}</b></p><p>Browser Extension: <b id="browser-status" class="{'ok' if bridge.get('ready') else ''}">{'connected' if bridge.get('ready') else 'waiting for Native Messaging handshake'}</b></p><p>The Browser Extension reuses the suite identity through the paired Local Agent; there is no second local pairing code.</p><form id=f {"hidden" if paired else ""}><label>URL WordPress<input id=u placeholder="https://example.com" required></label><label>Pairing code<input id=c required></label><button>Connect</button></form><pre id=o></pre><script>
async function refreshStatus(){{
 try {{
  const r=await fetch('/health',{{cache:'no-store'}});
  if(!r.ok)throw new Error('health_http_failed');
  const state=await r.json();
  const wp=document.getElementById('wp-status');
  const browser=document.getElementById('browser-status');
  const status=state.wordpress;
  const labels={{
   not_paired:'not paired',unconfirmed:'pairing saved, awaiting confirmation',
   poll_confirmed:'queue reachable',device_confirmed:'heartbeat accepted',
   unreachable:'connection failed, retrying',stale:'last contact expired',
   access_denied:'access denied, check pairing',invalid_response:'unexpected WordPress response'
  }};
  wp.textContent=(labels[status.state]||'status unavailable')+
   (status.busy?' (busy)':state.wordpress_paired&&!status.worker_running?' (worker stopped)':'')+
   (status.last_completion_age_seconds===null?'':' - last acknowledged command '+status.last_completion_age_seconds+'s ago');
  wp.className=status.worker_running&&status.state==='poll_confirmed'?'ok':'';
  const connected=Boolean(state.browser_bridge&&state.browser_bridge.ready);
  browser.textContent=connected?'connected':'waiting for Native Messaging handshake';
  browser.className=connected?'ok':'';
   document.getElementById('f').hidden=Boolean(state.wordpress_paired&&status.state!=='access_denied');
 }} catch(_) {{
  const wp=document.getElementById('wp-status');
  wp.textContent='status unavailable';wp.className='';
 }}
}}
f.onsubmit=async e=>{{
 e.preventDefault();o.textContent='Connecting...';
 try {{
  const response=await fetch('/agent/wordpress/pair',{{
   method:'POST',headers:{{'content-type':'application/json'}},
   body:JSON.stringify({{site_url:u.value,code:c.value}})
  }});
  const data=await response.json();
  if(!response.ok||!data.ok){{
   o.textContent='Pairing failed: '+String(data.code||data.message||'unknown_error');
  }}else{{
   c.value='';o.textContent='WordPress pairing saved.';
  }}
 }}catch(err){{o.textContent='Connection failed: '+String(err&&err.message||'network_error')}}
 await refreshStatus();
}};
function installTrustedWordPressPing(){{
 if(new URLSearchParams(location.search).get('rp_onboard')!=='1')return;
 if(!window.opener){{o.textContent='Apri Ping dalla pagina amministrativa WordPress.';return;}}
 let handled=false;
 window.addEventListener('message',async (event)=>{{
  if(handled || event.source!==window.opener || event.data?.type!=='rpsuite-ping-connect')return;
  const payload=event.data?.payload;
  let replyOrigin='';
  try {{
   const url=new URL(payload?.site_url||'');
   if(url.protocol!=='https:' || !/^[A-F0-9]{{10}}$/.test(String(payload?.code||'')))
    throw new Error('invalid_ping_payload');
   replyOrigin=new URL(payload.admin_origin||'').origin;
   if(new URL(payload.admin_origin||'').protocol!=='https:')throw new Error('ping_admin_origin_invalid');
   if(event.origin!==replyOrigin)throw new Error('ping_origin_mismatch');
   handled=true;
   o.textContent='Verifica collegamento WordPress...';
   const response=await fetch('/agent/wordpress/pair',{{
    method:'POST',headers:{{'content-type':'application/json'}},
    body:JSON.stringify({{site_url:url.href,code:payload.code,api_base:payload.api_base}})
   }});
   const result=await response.json();
   if(!response.ok||!result.ok)throw new Error(String(result.code||'pairing_failed'));
   o.textContent='Associazione WordPress salvata.';
   window.opener.postMessage({{type:'rpsuite-ping-result',ok:true}},replyOrigin);
   await refreshStatus();
  }}catch(error){{
   o.textContent='Ping non riuscito: '+String(error?.message||'errore');
   if(replyOrigin && replyOrigin===event.origin)
    window.opener.postMessage({{type:'rpsuite-ping-result',ok:false,code:String(error?.message||'errore')}},replyOrigin);
  }}
 }});
 window.opener.postMessage({{type:'rpsuite-local-ready'}},'*');
}}
installTrustedWordPressPing();
refreshStatus();setInterval(refreshStatus,5000);
</script>'''.encode()
                        self.send_response(200);self.send_header('Content-Type','text/html; charset=utf-8');self.send_header('Content-Length',str(len(html)));self.send_header('Cache-Control','no-store');self.end_headers();self.wfile.write(html);return
                    if method=='GET' and p=='/health':
                        credentials = api.wp.creds()
                        status = api.wp.health(credentials)
                        status['worker_running'] = bool(api.worker.thread and api.worker.thread.is_alive())
                        status['busy'] = api.worker.busy
                        return self._json(200, {
                            'ok': True, 'component': 'rp_local_agent', 'version': __version__,
                            'release_version': __release__, 'wordpress_paired': bool(credentials),
                            'wordpress': status, 'browser': api.browser.status(),
                            'browser_bridge': api.browser.official_extension_status(),
                        })
                    if method=='POST' and p=='/browser/native':
                        supplied=str(self.headers.get('X-RP-Native-Host-Secret',''))
                        if not api.native_secret or not secrets.compare_digest(supplied,api.native_secret):return self._json(403,{'ok':False,'code':'native_host_auth_failed'})
                        if not api.bridge or not api.browser_identity:return self._json(503,{'ok':False,'code':'native_bridge_unavailable'})
                        b=self._body();origin=str(b.get('origin') or '');message=b.get('message') or {}
                        # Validate the request and its persisted owner before rotating
                        # live bridge tokens. Serialize competing native handshakes
                        # without holding the bridge transport lock across WP I/O.
                        with api._native_bootstrap_lock:
                            _,extension_id,profile_id,family=api.bridge.validate_bootstrap(origin,message)
                            identity=api.browser_identity.bootstrap(extension_id,profile_id,family,str(message.get('wordpress_device_id') or ''),message.get('wordpress_auth_expired') is True)
                            bridge_info=api.bridge.bootstrap(origin,message)
                        return self._json(200,{**bridge_info,'identity':identity,'control_plane':'native_messaging','data_plane':'authenticated_loopback_websocket'})
                    if method=='POST' and p=='/prstudio-unified/v1/pair':
                        # Compatibility endpoint for old local peers. New browser extensions use Native Messaging.
                        b=self._body();r=api.tasks.pair_device(b.get('code',''),b.get('name','Local Peer'),b.get('capabilities') or {},b.get('previous_device_id',''))
                        return self._json(200,{**r,'api_base':f'http://127.0.0.1:{api.port}/prstudio-unified/v1','component':'rp_local_agent','version':'3.1.0.83','protocol_version':'3.1.0.83','browser_executor_protocol':'3.1.0.83','server_capabilities':{'localAgent':True,'durableSupervisor':True,'filesystem':True,'processes':True,'outboundWordPress':True,'signedRequests':True,'rotatingSessionToken':True,'browserBridge':True},'native_messaging':{'available':True,'host_name':'com.rpsuite.browser_bridge'}})
                    if p.startswith('/prstudio-unified/v1/'):
                        dev=self._device()
                        if not dev:return
                        sub=p[len('/prstudio-unified/v1'):]
                        if method=='POST' and sub=='/device/heartbeat':return self._json(200,{**api.tasks.heartbeat(dev['device_id'],self._body().get('capabilities')),'server_capabilities':{'localAgent':True,'version':'3.1.0.83','browserBridge':True}})
                        if method=='POST' and sub=='/device/session/rotate':return self._json(200,{'ok':True,**api.tasks.rotate_session(dev)})
                        if method=='GET' and sub=='/tasks/next':
                            wait=max(0,min(int(q.get('wait',['0'])[0] or 0),20));deadline=time.time()+wait;task=None
                            while True:
                                task=api.tasks.claim_next(dev['device_id'])
                                if task or time.time()>=deadline:break
                                time.sleep(.2)
                            return self._json(200,{'task':task,'server_time':int(time.time()),'wait_supported':True})
                        if method=='GET' and sub=='/playwright/status':
                            caps=self._caps(dev)
                            if caps.get('browserBridgeClient') is not True or caps.get('localTaskExecutor') is not False:return self._json(403,{'code':'BROWSER_BRIDGE_ROLE_REQUIRED'})
                            return self._json(200,api.browser.official_extension_status())
                        if method=='POST' and sub=='/playwright/execute':
                            caps=self._caps(dev)
                            if caps.get('browserBridgeClient') is not True or caps.get('localTaskExecutor') is not False:return self._json(403,{'code':'BROWSER_BRIDGE_ROLE_REQUIRED'})
                            return self._playwright_execute(dev)
                        if method=='POST' and sub=='/playwright/verify':
                            caps=self._caps(dev)
                            if caps.get('browserBridgeClient') is not True or caps.get('localTaskExecutor') is not False:return self._json(403,{'code':'BROWSER_BRIDGE_ROLE_REQUIRED'})
                            return self._playwright_verify(dev)
                        if method=='POST' and sub=='/federation/tasks/terminal':return self._json(410,{'ok':False,'accepted':False,'code':'browser_terminal_shadow_ledger_disabled','control_plane':'wordpress'})
                        parts=[x for x in sub.split('/') if x]
                        if len(parts)>=2 and parts[0]=='tasks':
                            tid=parts[1]
                            if method=='GET' and len(parts)==2:
                                t=api.tasks.get(tid)
                                if not t:return self._json(404,{'message':'Task non trovato.'})
                                if t.get('device_id') and t['device_id']!=dev['device_id']:return self._json(403,{'message':'Il task appartiene a un altro device.'})
                                return self._json(200,t)
                            if method=='POST' and len(parts)==3:
                                b=self._body();lease=b.get('lease_token','');act=parts[2]
                                if act=='running':return self._json(200,api.tasks.mark_running(tid,lease,dev['device_id']))
                                if act=='heartbeat':return self._json(200,{'ok':api.tasks.heartbeat_task(tid,lease,dev['device_id'])})
                                if act=='checkpoint':return self._json(200,api.tasks.checkpoint(tid,lease,int(b.get('step_index',0)),b.get('result') or {},dev['device_id']))
                                if act=='complete':return self._json(200,api.tasks.complete(tid,lease,b.get('result') or {},dev['device_id']))
                                if act=='fail':return self._json(200,api.tasks.fail(tid,lease,b.get('error') or {},dev['device_id']))
                                if act=='cancel':return self._json(200,api.tasks.cancel(tid,dev['device_id'],lease))
                    if method=='POST' and p=='/agent/wordpress/pair':
                        b=self._body();res=api.wp.pair(b['site_url'],b['code'],b.get('name','RP Local Agent'),api_base=b.get('api_base'));api.worker.start();return self._json(200,{'ok':True,**res})
                    if method=='POST' and p=='/agent/execute':
                        dev=self._device()
                        if not dev:return
                        caps=self._caps(dev)
                        # Browser-bridge credentials are deliberately unprivileged
                        # for general OS execution, even though their requests
                        # are authenticated and signed.
                        if caps.get('browserBridgeClient') is True or caps.get('localTaskExecutor') is not True:
                            return self._json(403,{'ok':False,'code':'LOCAL_EXECUTOR_ROLE_REQUIRED'})
                        b=self._body()
                        opcode=b.get('opcode')
                        if not isinstance(opcode,str) or not opcode.strip():
                            return self._json(400,{'ok':False,'code':'operation_opcode_required'})
                        opcode=opcode.strip()
                        oid=b.get('objective_id') or 'http-'+str(uuid.uuid4())
                        if not isinstance(oid,str):
                            return self._json(400,{'ok':False,'code':'objective_id_must_be_string'})
                        args=b.get('arguments') or {}
                        if not isinstance(args,dict):
                            return self._json(400,{'ok':False,'code':'operation_arguments_must_be_object'})
                        key=b.get('idempotency_key')
                        if key is not None and (not isinstance(key,str) or not key.strip()):
                            return self._json(400,{'ok':False,'code':'invalid_idempotency_key'})
                        owner=str(dev.get('device_id') or '')
                        if not owner:
                            return self._json(403,{'ok':False,'code':'local_device_identity_required'})
                        is_workflow = opcode in ('workflow.execute', 'workflow.resume')
                        if is_workflow:
                            if args.get('objective_id') and str(args['objective_id'])!=oid:
                                return self._json(400,{'ok':False,'code':'workflow_objective_id_mismatch'})
                            args={**args,'objective_id':oid}
                        mc=api.dispatcher.mutation_class(opcode)
                        direct_mutation = mc != 'read_only' and not is_workflow
                        registry_effect = opcode in REGISTRY_EFFECT_ACTIONS
                        # The durable signature binds the principal, while the dispatcher
                        # receives only the original authorized operation arguments.
                        scoped_args={'request_device_id':owner,'arguments':args}
                        api.supervisor.create_objective(oid,work_id=b.get('work_id',''),correlation_id=b.get('correlation_id',''))
                        try:
                            op=api.supervisor.plan_operation(oid,b.get('provider','local'),opcode,b.get('target',''),scoped_args,mc,key)
                        except IdempotencyConflict:
                            return self._json(409,{'ok':False,'code':'idempotency_key_conflict','delivery_attempted':False})
                        status=str(op.get('status') or '')
                        verification=str(op.get('verification_state') or '')
                        if status=='completed':
                            try:receipt=json.loads(op.get('receipt') or '{}')
                            except (TypeError,ValueError):receipt={}
                            if mc=='read_only' or verification in ('verified','recovered_verified'):
                                return self._json(200,{'ok':True,'deduplicated':True,'delivery_attempted':False,
                                    'operation_id':op['operation_id'],'result':receipt})
                            return self._json(200,{'ok':False,'deduplicated':True,'delivery_attempted':False,
                                'operation_id':op['operation_id'],'uncertain':True,'do_not_replay':True,
                                'readback_required_before_retry':True,'verification_state':verification or 'unverified'})
                        # An active operation remains pending even if a mutation has
                        # already entered the do-not-replay safety state. The client
                        # needs *both* signals: wait for the original operation,
                        # but never dispatch a duplicate or assume effect success.
                        if status in ('leased','running'):
                            has_mutation_intent = mc!='read_only' and bool(op.get('do_not_replay'))
                            return self._json(200,{'ok':False,'deduplicated':True,'delivery_attempted':False,
                                'operation_id':op['operation_id'],'pending':True,
                                'uncertain':has_mutation_intent,'do_not_replay':mc!='read_only',
                                'readback_required_before_retry':has_mutation_intent,
                                'verification_state':verification or status})
                        if status in ('blocked','failed','cancelled') or bool(op.get('do_not_replay')):
                            return self._json(200,{'ok':False,'deduplicated':True,'delivery_attempted':False,
                                'operation_id':op['operation_id'],'uncertain':mc!='read_only',
                                'do_not_replay':True,'readback_required_before_retry':mc!='read_only',
                                'verification_state':verification or status})
                        try:
                            cl=api.supervisor.claim(op['operation_id'], 'http-api', api.operation_lease_seconds)
                            api.supervisor.mark_running(op['operation_id'],cl['lease_token'],cl['fence_version'])
                        except LeaseError as exc:
                            return self._json(409,{'ok':False,'delivery_attempted':False,
                                'operation_id':op['operation_id'],'code':'operation_claim_unavailable'})
                        effect_started = False
                        try:
                            renewal = LeaseHeartbeat(
                                api.supervisor.db, 'operation', operation_id=op['operation_id'],
                                lease_token=cl['lease_token'], fence_version=cl['fence_version'],
                                interval_seconds=api.operation_heartbeat_interval,
                                lease_seconds=api.operation_lease_seconds,
                            ).start()
                            try:
                                prepared = local_effect.prepare(api.dispatcher, opcode, args)
                                renewal.check()
                                if direct_mutation:
                                    api.supervisor.begin_mutation(op['operation_id'], cl['lease_token'], cl['fence_version'],
                                                                  {'source': 'http-api', 'request_device_id': owner})
                                    effect_started = True
                                if opcode == 'local.fs.watch.poll':
                                    result = api.dispatcher.watch_poll(args, receipt_lease=(op['operation_id'], cl['lease_token'], cl['fence_version']))
                                else:
                                    result = api.dispatcher.execute(opcode, local_effect.effective_args(opcode, args, prepared))
                                if opcode == 'local.process.status' and isinstance(result, dict) and result.get('process_id') == args.get('process_id'):
                                    result = {**result, 'terminal': True}
                                rejected = isinstance(result, dict) and result.get('ok') is False
                                readback = None
                                if not rejected:
                                    if registry_effect:
                                        readback = api.dispatcher.registry.effect_readback(opcode, args, result)
                                    elif opcode in local_effect.SUPPORTED:
                                        readback = local_effect.readback(api.dispatcher, opcode, args, result, prepared)
                                    elif opcode == 'local.fs.write':
                                        readback = local_effect.write_readback(api.dispatcher, args, result)
                            finally:
                                renewal.stop()
                            if rejected:
                                failure = {'message': 'local_dispatcher_explicit_rejection', 'result': result}
                                if effect_started:
                                    api.supervisor.mutation_uncertain(op['operation_id'], cl['lease_token'], cl['fence_version'],
                                                                      'dispatcher_explicit_rejection_outcome_unverified')
                                else:
                                    api.supervisor.fail(op['operation_id'], cl['lease_token'], cl['fence_version'], failure)
                                return self._json(200, {
                                    'ok': False, 'operation_id': op['operation_id'], 'delivery_attempted': True,
                                    'result': result, 'uncertain': effect_started, 'do_not_replay': mc != 'read_only',
                                    'readback_required_before_retry': effect_started,
                                })
                            verified = mc == 'read_only' or readback is not None
                            api.supervisor.complete(op['operation_id'],cl['lease_token'],cl['fence_version'],result,verified=verified)
                            if not verified and (direct_mutation or registry_effect):
                                return self._json(200, {
                                    'ok': False, 'status': 'execution_result_unverified', 'terminal': False,
                                    'operation_id': op['operation_id'], 'result': result,
                                    'delivery_attempted': True, 'uncertain': True, 'do_not_replay': True,
                                    'readback_required_before_retry': True,
                                })
                            return self._json(200,{'ok':True,'operation_id':op['operation_id'],'result':result})
                        except Exception as exc:
                            if effect_started:
                                api.supervisor.mutation_uncertain(op['operation_id'],cl['lease_token'],cl['fence_version'],str(exc))
                            else:
                                api.supervisor.fail(op['operation_id'],cl['lease_token'],cl['fence_version'],{'message':str(exc)})
                            raise
                    return self._json(404,{'message':'not_found'})
                except RequestBodyError as e:
                    self.close_connection=True
                    return self._json(e.status,{'ok':False,'code':e.code})
                except PermissionError as e:return self._json(403,{'message':str(e)})
                except Exception as e:return self._json(409 if 'lease' in str(e).lower() else 500,{'message':str(e),'type':type(e).__name__})
        self.server=AgentHTTPServer((self.host,self.port),H);threading.Thread(target=self.server.serve_forever,daemon=True,name='rp-http').start();return self.server
    def stop(self):
        if self.server:self.server.shutdown();self.server.server_close()
