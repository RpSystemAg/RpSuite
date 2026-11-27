from __future__ import annotations
import hashlib,hmac,json,secrets,uuid,time
from .db import Database
from .util import json_dumps,token,utc_ts,pairing_code

class TaskConflict(RuntimeError): pass
class LocalTaskStore:
    LEASE_SECONDS=45; MAX_ATTEMPTS=5; DEVICE_FRESH_SECONDS=120
    def __init__(self,db:Database): self.db=db
    @staticmethod
    def key_hash(k): return hashlib.sha256(k.encode()).hexdigest()
    def issue_pairing_code(self,ttl=600):
        code=pairing_code(); h=self.key_hash(code); now=utc_ts()
        self.db.connect().execute('INSERT OR REPLACE INTO pairing_codes(code_hash,expires_at,consumed_at) VALUES(?,?,NULL)',(h,now+ttl))
        return code
    def consume_pairing_code(self,code):
        h=self.key_hash(str(code).strip().upper()); now=utc_ts()
        with self.db.tx() as c:
            r=c.execute('SELECT * FROM pairing_codes WHERE code_hash=?',(h,)).fetchone()
            if not r or r['consumed_at'] is not None or r['expires_at']<now:return False
            c.execute('UPDATE pairing_codes SET consumed_at=? WHERE code_hash=?',(now,h));return True
    def pair_device(self,code,name,capabilities,previous_device_id=''):
        if not self.consume_pairing_code(code): raise PermissionError('pairing_code_invalid_or_expired')
        now=utc_ts()
        with self.db.tx() as c:
            if previous_device_id:c.execute("UPDATE devices SET status='revoked' WHERE device_id=?",(previous_device_id,))
            did=str(uuid.uuid4()); key=token(48)
            c.execute('INSERT INTO devices(device_id,name,key_hash,status,capabilities,created_at,last_seen_at) VALUES(?,?,?,?,?,?,?)',(did,str(name)[:160],self.key_hash(key),'active',json_dumps(capabilities or {}),now,now))
        return {'device_id':did,'device_key':key,**self.issue_session(did)}
    def issue_trusted_device(self,name,capabilities,previous_device_id=''):
        """Issue a loopback credential after a trusted Native Messaging bootstrap.

        This deliberately bypasses the *local* compatibility pairing code. It is
        not a WordPress identity primitive: the native host is constrained by
        Chrome/Edge allowed_origins and the local API additionally requires its
        installer-generated secret. WordPress URL + pairing remains the suite
        root identity.
        """
        now=utc_ts()
        with self.db.tx() as c:
            if previous_device_id:c.execute("UPDATE devices SET status='revoked' WHERE device_id=?",(str(previous_device_id),))
            did=str(uuid.uuid4()); key=token(48)
            c.execute('INSERT INTO devices(device_id,name,key_hash,status,capabilities,created_at,last_seen_at) VALUES(?,?,?,?,?,?,?)',(did,str(name)[:160],self.key_hash(key),'active',json_dumps(capabilities or {}),now,now))
        return {'device_id':did,'device_key':key,**self.issue_session(did)}
    def auth(self,device_key):
        kh=self.key_hash(device_key or ''); now=utc_ts()
        r=self.db.connect().execute("SELECT * FROM devices WHERE key_hash=? AND status='active'",(kh,)).fetchone()
        if not r:return None
        self.db.connect().execute('UPDATE devices SET last_seen_at=? WHERE device_id=?',(now,r['device_id']))
        return dict(r)
    def issue_session(self,device_id,ttl=43200):
        now=utc_ts(); session=token(48); sh=self.key_hash(session)
        with self.db.tx() as c:
            c.execute("DELETE FROM device_sessions WHERE expires_at<? OR revoked_at IS NOT NULL",(now-86400,))
            c.execute("INSERT INTO device_sessions(session_hash,device_id,created_at,expires_at) VALUES(?,?,?,?)",(sh,device_id,now,now+int(ttl)))
        return {'session_token':session,'session_expires_at':now+int(ttl)}
    def authenticate_credential(self,device_key='',session_token=''):
        now=utc_ts(); c=self.db.connect(); row=None; signing_hash=None; mode=None
        if session_token:
            sh=self.key_hash(session_token)
            row=c.execute("SELECT d.* FROM device_sessions s JOIN devices d ON d.device_id=s.device_id WHERE s.session_hash=? AND s.revoked_at IS NULL AND s.expires_at>=? AND d.status='active'",(sh,now)).fetchone()
            signing_hash=sh; mode='session'
        elif device_key:
            kh=self.key_hash(device_key); row=c.execute("SELECT * FROM devices WHERE key_hash=? AND status='active'",(kh,)).fetchone(); signing_hash=kh; mode='device'
        if not row:return None
        c.execute('UPDATE devices SET last_seen_at=? WHERE device_id=?',(now,row['device_id']))
        return {**dict(row),'signing_hash':signing_hash,'credential_mode':mode}
    def verify_signed_request(self,auth,method,target,timestamp,nonce,signature,raw_body=b'',max_skew=300):
        if not auth or not timestamp or not nonce or not signature: raise PermissionError('signed_request_required')
        try: ts=int(timestamp)
        except Exception: raise PermissionError('invalid_request_timestamp')
        now=utc_ts()
        if abs(now-ts)>int(max_skew): raise PermissionError('request_timestamp_out_of_window')
        nonce=str(nonce)
        if len(nonce)<12 or len(nonce)>256: raise PermissionError('invalid_nonce')
        body_hash=hashlib.sha256(raw_body or b'').hexdigest()
        canonical=f"{str(method).upper()}\n{target}\n{ts}\n{nonce}\n{body_hash}".encode()
        expected=hmac.new(bytes.fromhex(auth['signing_hash']),canonical,hashlib.sha256).hexdigest()
        if not hmac.compare_digest(expected,str(signature).lower()): raise PermissionError('invalid_request_signature')
        nonce_key=f"{auth['device_id']}:{nonce}"
        with self.db.tx() as c:
            c.execute("DELETE FROM nonces WHERE expires_at<?",(now,))
            try:c.execute("INSERT INTO nonces(nonce,seen_at,expires_at) VALUES(?,?,?)",(nonce_key,now,now+int(max_skew)*2))
            except Exception as e: raise PermissionError('request_replay_detected') from e
        return True
    def rotate_session(self,auth,ttl=43200):
        if not auth: raise PermissionError('auth_required')
        now=utc_ts()
        if auth.get('credential_mode')=='session':
            self.db.connect().execute("UPDATE device_sessions SET revoked_at=? WHERE session_hash=?",(now,auth['signing_hash']))
        return self.issue_session(auth['device_id'],ttl)
    @staticmethod
    def _heartbeat_capabilities(stored,reported):
        stored=dict(stored or {});reported=dict(reported or {})
        identity_keys=(
            'deviceRole','localTaskExecutor','browserTaskExecutor','browserBridgeClient',
            'nativeProfileInstanceId','extensionId','browserFamily','rpBrowserExtension','rpLocalAgent',
        )
        for key in identity_keys:
            if key in stored:reported[key]=stored[key]
            else:reported.pop(key,None)
        return reported
    def heartbeat(self,device_id,capabilities=None):
        now=utc_ts()
        if capabilities is None:self.db.connect().execute('UPDATE devices SET last_seen_at=? WHERE device_id=?',(now,device_id))
        else:
            row=self.db.connect().execute('SELECT capabilities FROM devices WHERE device_id=?',(device_id,)).fetchone()
            try:stored=json.loads(row['capabilities'] or '{}') if row else {}
            except Exception:stored={}
            merged=self._heartbeat_capabilities(stored,capabilities)
            self.db.connect().execute('UPDATE devices SET last_seen_at=?,capabilities=? WHERE device_id=?',(now,json_dumps(merged),device_id))
        return {'ok':True,'server_time':now,'queue':{'pending':bool(self._peek_queued(device_id)),'claim_endpoint':'/tasks/next'}}
    def active_devices(self):
        rows=self.db.connect().execute("SELECT * FROM devices WHERE status='active' ORDER BY last_seen_at DESC,created_at DESC,device_id").fetchall()
        out=[]
        for row in rows:
            d=dict(row)
            try:d['capabilities']=json.loads(d.get('capabilities') or '{}')
            except Exception:d['capabilities']={}
            d['fresh']=int(d.get('last_seen_at') or 0)>=utc_ts()-self.DEVICE_FRESH_SECONDS
            d.pop('key_hash',None)
            out.append(d)
        return out
    def resolve_target_device(self,requested_device_id='',role='browser'):
        role=str(role or 'browser').lower(); devices=[]
        for d in self.active_devices():
            if not d.get('fresh'):continue
            caps=d.get('capabilities') or {}
            is_native_bridge=(caps.get('browserBridgeClient') is True or caps.get('deviceRole')=='browser_bridge_client')
            eligible=(bool(caps.get('browserTaskExecutor') or caps.get('rpBrowserExtension')) and not is_native_bridge if role=='browser' else bool(caps.get('localTaskExecutor',True)) and not is_native_bridge)
            if eligible:devices.append(d)
        requested=str(requested_device_id or '').strip()
        if requested:
            for d in devices:
                if d['device_id']==requested:return d['device_id']
            raise TaskConflict('requested_peer_unavailable_or_stale')
        if not devices:raise TaskConflict('browser_peer_unavailable' if role=='browser' else 'local_peer_unavailable')
        # Do not silently target an arbitrary Chrome profile when multiple
        # eligible legacy browser executors are active.
        if role=='browser' and len(devices)>1:
            raise TaskConflict('multiple_browser_peers_require_device_id')
        return devices[0]['device_id']
    def enqueue(self,action,arguments,device_id=None,objective='',idempotency_key=None,task_uuid=None,upstream_task_uuid=None,upstream_lease_token=None):
        now=utc_ts(); tid=task_uuid or str(uuid.uuid4())
        with self.db.tx() as c:
            normalized_args=json_dumps(arguments or {})
            if idempotency_key:
                old=c.execute('SELECT * FROM local_tasks WHERE idempotency_key=?',(idempotency_key,)).fetchone()
                if old:
                    same=(old['action']==action and old['arguments']==normalized_args and (old['device_id'] or None)==(device_id or None) and (old['objective'] or '')==(objective or '') and (old['upstream_task_uuid'] or None)==(upstream_task_uuid or None))
                    if not same: raise TaskConflict('idempotency_key_conflict')
                    return self._hydrate(old)
            c.execute('INSERT INTO local_tasks(task_uuid,device_id,action,arguments,objective,status,created_at,updated_at,idempotency_key,upstream_task_uuid,upstream_lease_token) VALUES(?,?,?,?,?,?,?,?,?,?,?)',(tid,device_id,action,normalized_args,objective,'queued',now,now,idempotency_key,upstream_task_uuid,upstream_lease_token))
        return self.get(tid)
    @staticmethod
    def _is_browser_action(action,arguments=None):
        name=str(action or '')
        if name.startswith(('browser.','browser_','playwright_')):return True
        if name in ('screenshot','navigate','inspect','accessibility_tree','dom_snapshot','computed_styles','headers','network_log','console_log','verify_url','verify_visual'):return True
        if name!='prstudio_command':return False
        try:
            data=json.loads(arguments) if isinstance(arguments,str) else arguments
        except (ValueError,TypeError):
            return False
        return isinstance(data,dict) and (data.get('domain')=='browser' or data.get('entity')=='browser')
    @staticmethod
    def _browser_claim_sql():
        # Constant SQLite JSON1 gate, no textual substring matching or caller SQL.
        # The Browser role must not consume local.* tasks nor ambiguous Command IR.
        browser_actions="'screenshot','navigate','inspect','accessibility_tree','dom_snapshot','computed_styles','headers','network_log','console_log','verify_url','verify_visual'"
        return ("(substr(action,1,8)='browser.' OR substr(action,1,8)='browser_' OR substr(action,1,11)='playwright_'"
                " OR action IN ("+browser_actions+")"
                " OR (action='prstudio_command' AND (json_extract(arguments,'$.domain')='browser' OR json_extract(arguments,'$.entity')='browser')))")
    def _claim_scope(self,device_id):
        row=self.db.connect().execute("SELECT capabilities,status,last_seen_at FROM devices WHERE device_id=?",(str(device_id),)).fetchone()
        if not row or row['status']!='active' or int(row['last_seen_at'] or 0)<utc_ts()-self.DEVICE_FRESH_SECONDS:return 'none'
        try:caps=json.loads(row['capabilities'] or '{}')
        except Exception:caps={}
        # A Native Messaging bridge is not a Local task executor. It uses its own
        # authenticated browser transport; role claims cannot be escalated by a heartbeat.
        if caps.get('deviceRole')=='browser_bridge_client' or caps.get('browserBridgeClient') is True:return 'none'
        if caps.get('localTaskExecutor') is True:return 'all'
        if caps.get('browserTaskExecutor') is True or caps.get('rpBrowserExtension') is True:return 'browser'
        if 'localTaskExecutor' in caps:return 'none'
        # Legacy pairing-code clients omitted the executor key; preserve their
        # established local behavior, never for the native Browser Bridge role.
        return 'all'
    def _can_execute_local_tasks(self,device_id):
        return self._claim_scope(device_id)!='none'
    def _peek_queued(self,device):
        scope=self._claim_scope(device)
        if scope=='none':return None
        query="SELECT 1 FROM local_tasks WHERE status='queued' AND (device_id IS NULL OR device_id=?)"
        if scope=='browser':query+=' AND '+self._browser_claim_sql()
        return self.db.connect().execute(query+' LIMIT 1',(device,)).fetchone()
    def claim_next(self,device_id):
        scope=self._claim_scope(device_id)
        if scope=='none':return None
        now=utc_ts()
        with self.db.tx() as c:
            # reclaim only after real expiry; old token becomes invalid because token/fence replaced.
            c.execute("UPDATE local_tasks SET status='queued',lease_token=NULL,lease_expires_at=NULL,updated_at=? WHERE status IN ('leased','running') AND lease_expires_at IS NOT NULL AND lease_expires_at<? AND attempt_count<?",(now,now,self.MAX_ATTEMPTS))
            c.execute("UPDATE local_tasks SET status='failed',error=?,updated_at=? WHERE status IN ('leased','running') AND lease_expires_at IS NOT NULL AND lease_expires_at<? AND attempt_count>=?",(json_dumps({'code':'max_attempts_exceeded_after_lease_expiry'}),now,now,self.MAX_ATTEMPTS))
            query="SELECT * FROM local_tasks WHERE status='queued' AND (device_id IS NULL OR device_id=?)"
            if scope=='browser':query+=' AND '+self._browser_claim_sql()
            r=c.execute(query+" ORDER BY created_at LIMIT 1",(device_id,)).fetchone()
            if not r:return None
            lt=token(24); fence=int(r['fence_version'])+1
            c.execute("UPDATE local_tasks SET device_id=?,status='leased',lease_token=?,lease_expires_at=?,fence_version=?,attempt_count=attempt_count+1,updated_at=? WHERE task_uuid=? AND status='queued'",(device_id,lt,now+self.LEASE_SECONDS,fence,now,r['task_uuid']))
        out=self.get(r['task_uuid']);out['lease_token']=lt;return out
    def _owned(self,c,tid,lease,device_id=None):
        r=c.execute('SELECT * FROM local_tasks WHERE task_uuid=?',(tid,)).fetchone()
        if not r or not lease or r['lease_token']!=lease:raise TaskConflict('stale_or_invalid_lease')
        if device_id is not None:
            if r['device_id']!=device_id:raise TaskConflict('task_owned_by_other_device')
            scope=self._claim_scope(device_id)
            if scope=='none' or (scope=='browser' and not self._is_browser_action(r['action'],r['arguments'])):
                raise TaskConflict('task_lease_role_forbidden')
        if r['lease_expires_at'] is None or r['lease_expires_at']<utc_ts():raise TaskConflict('lease_expired')
        if r['status'] not in ('leased','running'):raise TaskConflict('task_not_active')
        return r
    def mark_running(self,tid,lease,device_id=None):
        with self.db.tx() as c:self._owned(c,tid,lease,device_id);c.execute("UPDATE local_tasks SET status='running',updated_at=? WHERE task_uuid=?",(utc_ts(),tid))
        return self.get(tid)
    def heartbeat_task(self,tid,lease,device_id=None):
        with self.db.tx() as c:self._owned(c,tid,lease,device_id);c.execute('UPDATE local_tasks SET lease_expires_at=?,updated_at=? WHERE task_uuid=?',(utc_ts()+self.LEASE_SECONDS,utc_ts(),tid))
        return True
    def checkpoint(self,tid,lease,step,result,device_id=None):
        with self.db.tx() as c:
            r=self._owned(c,tid,lease,device_id); current=int(r['step_index'])
            if current>step:return self._hydrate(r)
            cp={'last_completed_step':step,'last_result':result}
            c.execute('UPDATE local_tasks SET step_index=?,checkpoint=?,lease_expires_at=?,updated_at=? WHERE task_uuid=?',(step+1,json_dumps(cp),utc_ts()+self.LEASE_SECONDS,utc_ts(),tid))
        return self.get(tid)
    def complete(self,tid,lease,result,device_id=None):
        with self.db.tx() as c:self._owned(c,tid,lease,device_id);c.execute("UPDATE local_tasks SET status='completed',result=?,lease_token=NULL,lease_expires_at=NULL,updated_at=? WHERE task_uuid=?",(json_dumps(result or {}),utc_ts(),tid))
        return self.get(tid)
    def fail(self,tid,lease,error,device_id=None):
        with self.db.tx() as c:self._owned(c,tid,lease,device_id);c.execute("UPDATE local_tasks SET status='failed',error=?,lease_token=NULL,lease_expires_at=NULL,updated_at=? WHERE task_uuid=?",(json_dumps(error or {}),utc_ts(),tid))
        return self.get(tid)
    def cancel(self,tid,device_id,lease=None):
        now=utc_ts()
        with self.db.tx() as c:
            r=c.execute('SELECT * FROM local_tasks WHERE task_uuid=?',(tid,)).fetchone()
            if not r: raise KeyError(tid)
            if r['device_id']!=device_id: raise TaskConflict('task_owned_by_other_device')
            if r['status'] in ('completed','failed','cancelled'): return self._hydrate(r)
            if r['status'] in ('leased','running'): self._owned(c,tid,lease,device_id)
            c.execute("UPDATE local_tasks SET status='cancelled',lease_token=NULL,lease_expires_at=NULL,updated_at=? WHERE task_uuid=?",(now,tid))
        return self.get(tid)
    def get(self,tid):
        r=self.db.connect().execute('SELECT * FROM local_tasks WHERE task_uuid=?',(tid,)).fetchone();return self._hydrate(r) if r else None
    def _hydrate(self,r):
        d=dict(r)
        for k in ('arguments','checkpoint','result','error'):
            if d.get(k):
                try:d[k]=json.loads(d[k])
                except:pass
        d.pop('lease_token',None)
        return d
