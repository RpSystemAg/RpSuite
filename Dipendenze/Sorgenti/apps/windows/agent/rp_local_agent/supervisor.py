from __future__ import annotations
import json, uuid
from .db import Database, WATCH_PAGE_RECEIPT
from .util import canonical_hash,json_dumps,token,utc_ts

TERMINAL={'completed','failed','cancelled','blocked'}
ACTIVE={'leased','running'}
class LeaseError(RuntimeError):pass
class BudgetError(RuntimeError):pass
class IdempotencyConflict(RuntimeError):pass

class DurableObjectiveSupervisor:
    def __init__(self,db:Database):self.db=db;self._recover_orphaned_mutations()
    def _recover_orphaned_mutations(self):
        now=utc_ts()
        with self.db.tx() as c:
            rows=c.execute("SELECT operation_id,objective_id FROM operations WHERE mutation_class IN ('mutation','idempotent') AND do_not_replay=1 AND status IN ('leased','running') AND (lease_expires_at IS NULL OR lease_expires_at<=?)",(now,)).fetchall()
            for r in rows:
                c.execute("UPDATE operations SET status='blocked',verification_state='readback_required',lease_owner=NULL,lease_token=NULL,lease_expires_at=NULL,heartbeat_at=NULL WHERE operation_id=?",(r['operation_id'],))
                c.execute("UPDATE mutations SET effect_state='unknown',updated_at=? WHERE operation_id=? AND effect_state='started'",(now,r['operation_id']))
                c.execute("UPDATE objectives SET mutation_state='unknown',updated_at=? WHERE objective_id=?",(now,r['objective_id']))
    def create_objective(self,objective_id=None,work_id='',correlation_id='',deadline=None,**budgets):
        oid=objective_id or str(uuid.uuid4()); now=utc_ts()
        cols={'attempt_budget':32,'strategy_budget':8,'discovery_budget':8,'browser_recovery_budget':4,'max_operations':128,'max_failures':16,'max_same_failure':3,'max_same_strategy':4,'max_provider_switches':4}; cols.update({k:int(v) for k,v in budgets.items() if k in cols})
        self.db.connect().execute(f"INSERT OR IGNORE INTO objectives(objective_id,work_id,correlation_id,status,created_at,updated_at,deadline,{','.join(cols)}) VALUES(?,?,?,?,?,?,?,{','.join('?' for _ in cols)})",(oid,work_id,correlation_id,'running',now,now,deadline,*cols.values()))
        return self.get_objective(oid)
    def get_objective(self,oid):
        r=self.db.connect().execute('SELECT * FROM objectives WHERE objective_id=?',(oid,)).fetchone(); return dict(r) if r else None
    def plan_operation(self,objective_id,provider,opcode,target='',args=None,mutation_class='read_only',idempotency_key=None,strategy='default'):
        args=args or {}; oid=str(uuid.uuid4()); ah=canonical_hash(args); normalized=json_dumps(args); strategy=str(strategy or 'default')
        with self.db.tx() as c:
            obj=c.execute('SELECT * FROM objectives WHERE objective_id=?',(objective_id,)).fetchone()
            if not obj:raise KeyError(objective_id)
            if obj['status'] in TERMINAL:raise BudgetError('objective_terminal')
            if obj['deadline'] and utc_ts()>obj['deadline']: raise BudgetError('deadline_exceeded')
            if obj['operation_count']>=obj['max_operations']: raise BudgetError('max_operations_exceeded')
            if idempotency_key:
                old=c.execute('SELECT * FROM operations WHERE idempotency_key=?',(idempotency_key,)).fetchone()
                if old:
                    same=(old['objective_id']==objective_id and old['provider']==provider and old['opcode']==opcode and (old['target'] or '')==(target or '') and old['args_hash']==ah and old['mutation_class']==mutation_class and (old['strategy'] or 'default')==strategy)
                    if not same: raise IdempotencyConflict('idempotency_key_conflict')
                    return dict(old)
            used={r[0] for r in c.execute('SELECT DISTINCT strategy FROM operations WHERE objective_id=? AND strategy IS NOT NULL',(objective_id,)).fetchall()}
            if strategy not in used and len(used)>=int(obj['strategy_budget']): raise BudgetError('strategy_budget_exceeded')
            prev=c.execute('SELECT provider FROM operations WHERE objective_id=? ORDER BY rowid DESC LIMIT 1',(objective_id,)).fetchone()
            switched=bool(prev and prev['provider']!=provider)
            if switched and obj['provider_switch_count']>=obj['max_provider_switches']: raise BudgetError('max_provider_switches_exceeded')
            sig=canonical_hash(objective_id,provider,opcode,target,args,strategy)
            c.execute('INSERT INTO operations(operation_id,objective_id,provider,opcode,target,normalized_args,args_hash,idempotency_key,mutation_class,status,strategy,attempt_signature) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',(oid,objective_id,provider,opcode,target,normalized,ah,idempotency_key,mutation_class,'queued',strategy,sig))
            c.execute('UPDATE objectives SET operation_count=operation_count+1,provider_switch_count=provider_switch_count+?,updated_at=? WHERE objective_id=?',(1 if switched else 0,utc_ts(),objective_id))
        return self.get_operation(oid)
    def get_operation(self,opid):
        r=self.db.connect().execute('SELECT * FROM operations WHERE operation_id=?',(opid,)).fetchone(); return dict(r) if r else None
    def claim(self,opid,worker,lease_seconds=30):
        now=utc_ts(); exp=now+max(1,int(lease_seconds))
        with self.db.tx() as c:
            r=c.execute('SELECT o.*,j.max_failures,j.failure_count,j.deadline,j.attempt_budget,j.attempt_count AS objective_attempt_count,j.max_same_strategy FROM operations o JOIN objectives j ON j.objective_id=o.objective_id WHERE operation_id=?',(opid,)).fetchone()
            if not r:raise KeyError(opid)
            if r['do_not_replay']:raise LeaseError('do_not_replay')
            if r['deadline'] and now>r['deadline']:raise BudgetError('deadline_exceeded')
            if r['failure_count']>=r['max_failures']:raise BudgetError('max_failures_exceeded')
            if r['objective_attempt_count']>=r['attempt_budget']:raise BudgetError('attempt_budget_exceeded')
            if r['status'] not in ('queued','leased','running'):raise LeaseError('operation_not_claimable')
            if r['lease_expires_at'] and int(r['lease_expires_at'])>now:raise LeaseError('lease_held')
            same_strategy=c.execute('SELECT COUNT(*) FROM attempts WHERE operation_id=? AND strategy=?',(opid,r['strategy'])).fetchone()[0]
            if same_strategy>=r['max_same_strategy']:raise BudgetError('max_same_strategy_exceeded')
            fence=int(r['fence_version'])+1; lt=token(24); attempts=int(r['attempt_count'])+1
            c.execute("UPDATE operations SET status='leased',lease_owner=?,lease_token=?,fence_version=?,lease_expires_at=?,heartbeat_at=?,attempt_count=?,started_at=COALESCE(started_at,?) WHERE operation_id=?",(worker,lt,fence,exp,now,attempts,now,opid))
            c.execute('UPDATE objectives SET attempt_count=attempt_count+1,updated_at=? WHERE objective_id=?',(now,r['objective_id']))
            c.execute('INSERT INTO attempts(operation_id,fence_version,attempt_signature,strategy,started_at) VALUES(?,?,?,?,?)',(opid,fence,r['attempt_signature'] or '',r['strategy'],now))
        return {'operation_id':opid,'lease_token':lt,'fence_version':fence,'lease_expires_at':exp}
    def _lease(self,c,opid,lease_token,fence):
        r=c.execute('SELECT * FROM operations WHERE operation_id=?',(opid,)).fetchone()
        if not r:raise KeyError(opid)
        if r['status'] not in ACTIVE: raise LeaseError('operation_not_active')
        if r['lease_token']!=lease_token or int(r['fence_version'])!=int(fence):raise LeaseError('stale_worker_fenced')
        if not r['lease_expires_at'] or int(r['lease_expires_at'])<=utc_ts():raise LeaseError('lease_expired')
        return r
    def heartbeat(self,opid,lease_token,fence,lease_seconds=30):
        with self.db.tx() as c:self._lease(c,opid,lease_token,fence); now=utc_ts(); c.execute('UPDATE operations SET heartbeat_at=?,lease_expires_at=? WHERE operation_id=?',(now,now+max(1,int(lease_seconds)),opid))
        return True
    def mark_running(self,opid,lease_token,fence):
        with self.db.tx() as c:self._lease(c,opid,lease_token,fence); c.execute("UPDATE operations SET status='running' WHERE operation_id=?",(opid,))
    def begin_mutation(self,opid,lease_token,fence,precondition=None):
        with self.db.tx() as c:
            r=self._lease(c,opid,lease_token,fence)
            if r['mutation_class'] not in ('mutation','idempotent'): return {'mutation':False}
            now=utc_ts(); mut=c.execute('SELECT * FROM mutations WHERE operation_id=? ORDER BY created_at DESC LIMIT 1',(opid,)).fetchone()
            if mut:
                c.execute("UPDATE mutations SET effect_state='started',do_not_replay=1,precondition=?,updated_at=? WHERE mutation_id=?",(json_dumps(precondition or {}),now,mut['mutation_id'])); mid=mut['mutation_id']
            else:
                mid=str(uuid.uuid4()); c.execute('INSERT INTO mutations(mutation_id,operation_id,effect_state,do_not_replay,precondition,created_at,updated_at) VALUES(?,?,?,?,?,?,?)',(mid,opid,'started',1,json_dumps(precondition or {}),now,now))
            c.execute("UPDATE operations SET do_not_replay=1,verification_state='mutation_started' WHERE operation_id=?",(opid,))
            c.execute("UPDATE objectives SET mutation_state='unknown',updated_at=? WHERE objective_id=?",(now,r['objective_id']))
        return {'mutation':True,'mutation_id':mid,'do_not_replay':True}
    def record_observation(self,opid,lease_token,fence,observation,result=None,failure=None,progress=None):
        osig=canonical_hash(observation) if observation is not None else None; rsig=canonical_hash(result) if result is not None else None; fsig=canonical_hash(failure) if failure is not None else None; psig=canonical_hash(progress) if progress is not None else None
        loop_blocked=False
        with self.db.tx() as c:
            r=self._lease(c,opid,lease_token,fence)
            c.execute('UPDATE operations SET observation_signature=?,result_signature=?,failure_signature=?,progress_signature=? WHERE operation_id=?',(osig,rsig,fsig,psig,opid))
            c.execute('UPDATE attempts SET observation_signature=?,result_signature=?,failure_signature=?,progress_signature=? WHERE operation_id=? AND fence_version=?',(osig,rsig,fsig,psig,opid,fence))
            if fsig:
                c.execute('UPDATE objectives SET failure_count=failure_count+1,last_failure_signature=?,updated_at=? WHERE objective_id=?',(fsig,utc_ts(),r['objective_id']))
                same=c.execute("SELECT COUNT(*) FROM attempts WHERE operation_id=? AND attempt_signature=? AND failure_signature=? AND ((observation_signature IS NULL AND ? IS NULL) OR observation_signature=?) AND ((progress_signature IS NULL AND ? IS NULL) OR progress_signature=?)",(opid,r['attempt_signature'],fsig,osig,osig,psig,psig)).fetchone()[0]
                obj=c.execute('SELECT * FROM objectives WHERE objective_id=?',(r['objective_id'],)).fetchone()
                if same>=obj['max_same_failure']:
                    c.execute("UPDATE operations SET status='blocked',completed_at=?,verification_state='loop_blocked',lease_owner=NULL,lease_token=NULL,lease_expires_at=NULL,heartbeat_at=NULL WHERE operation_id=?",(utc_ts(),opid)); loop_blocked=True
        if loop_blocked: raise BudgetError('identical_failure_loop_blocked')
        return {'observation_signature':osig,'result_signature':rsig,'failure_signature':fsig,'progress_signature':psig}
    def mutation_uncertain(self,opid,lease_token,fence,reason):
        with self.db.tx() as c:
            r=self._lease(c,opid,lease_token,fence); now=utc_ts(); mut=c.execute('SELECT * FROM mutations WHERE operation_id=? ORDER BY created_at DESC LIMIT 1',(opid,)).fetchone()
            if mut:
                mid=mut['mutation_id']; c.execute("UPDATE mutations SET effect_state='unknown',do_not_replay=1,readback=?,updated_at=? WHERE mutation_id=?",(json_dumps({'reason':reason}),now,mid))
            else:
                mid=str(uuid.uuid4()); c.execute("INSERT INTO mutations(mutation_id,operation_id,effect_state,do_not_replay,created_at,updated_at,readback) VALUES(?,?,?,?,?,?,?)",(mid,opid,'unknown',1,now,now,json_dumps({'reason':reason})))
            c.execute("UPDATE operations SET do_not_replay=1,status='blocked',verification_state='readback_required',lease_owner=NULL,lease_token=NULL,lease_expires_at=NULL,heartbeat_at=NULL WHERE operation_id=?",(opid,)); c.execute("UPDATE objectives SET mutation_state='unknown',updated_at=? WHERE objective_id=?",(now,r['objective_id']))
        return {'mutation_effect':'unknown','do_not_replay':True,'readback_required':True}
    def consume_budget(self,objective_id,kind,amount=1):
        fields={'discovery':('discovery_count','discovery_budget'),'browser_recovery':('browser_recovery_count','browser_recovery_budget')}
        if kind not in fields: raise ValueError('unknown_budget_kind')
        count_col,budget_col=fields[kind]; amount=max(1,int(amount))
        with self.db.tx() as c:
            obj=c.execute('SELECT * FROM objectives WHERE objective_id=?',(objective_id,)).fetchone()
            if not obj: raise KeyError(objective_id)
            if int(obj[count_col])+amount>int(obj[budget_col]): raise BudgetError(f'{kind}_budget_exceeded')
            c.execute(f'UPDATE objectives SET {count_col}={count_col}+?,updated_at=? WHERE objective_id=?',(amount,utc_ts(),objective_id))
        return self.get_objective(objective_id)
    def reconcile_mutation(self,opid,readback,postcondition_verified=False,replay_safe=False):
        """Reconcile a mutation from deterministic application readback.

        Confirmation is monotonic: once a mutation is confirmed, a stale later
        negative observation cannot downgrade it. Every non-deduplicated
        reconciliation is persisted both in the mutation row and as a receipt,
        and the operation receipt is enriched with the verification evidence so
        operation_id -> receipt -> readback remains one auditable chain.
        """
        now=utc_ts()
        with self.db.tx() as c:
            op=c.execute('SELECT * FROM operations WHERE operation_id=?',(opid,)).fetchone()
            if not op: raise KeyError(opid)
            if op['mutation_class']!='mutation': raise LeaseError('reconcile_requires_mutation')
            mut=c.execute('SELECT * FROM mutations WHERE operation_id=? ORDER BY created_at DESC LIMIT 1',(opid,)).fetchone()
            if not mut: raise KeyError('mutation_record_missing')

            # Confirmation is irreversible without a new operation. This prevents
            # a delayed/stale verifier from turning a proven mutation back into an
            # uncertain one.
            already_confirmed=(str(mut['effect_state'] or '')=='confirmed' and str(op['verification_state'] or '') in ('verified','recovered_verified'))
            if already_confirmed:
                return {'effect_state':'confirmed','replay':False,'status':'completed','verification_state':str(op['verification_state'] or 'verified'),'deduplicated':True,'stale_negative_ignored':not bool(postcondition_verified)}

            verification={
                'readback':readback,
                'postcondition_verified':bool(postcondition_verified),
                'replay_safe':bool(replay_safe),
                'reconciled_at':now,
            }
            try:
                existing=json.loads(op['receipt']) if op['receipt'] else {}
                if not isinstance(existing,dict): existing={'prior_receipt':existing}
            except Exception:
                existing={}
            merged=dict(existing); merged['verification']=verification
            merged_payload=json_dumps(merged)
            verification_payload=json_dumps(verification)
            vrid=str(uuid.uuid4()); vsha=canonical_hash(verification)
            c.execute('INSERT INTO receipts(receipt_id,operation_id,objective_id,kind,payload,sha256,created_at) VALUES(?,?,?,?,?,?,?)',(vrid,opid,op['objective_id'],'verification',verification_payload,vsha,now))
            rb=json_dumps(readback)

            if postcondition_verified:
                state='verified' if str(op['status'] or '')=='completed' else 'recovered_verified'
                c.execute("UPDATE mutations SET effect_state='confirmed',do_not_replay=1,postcondition=?,readback=?,updated_at=? WHERE mutation_id=?",(json_dumps({'verified':True}),rb,now,mut['mutation_id']))
                c.execute("UPDATE operations SET status='completed',do_not_replay=1,completed_at=COALESCE(completed_at,?),receipt=?,verification_state=?,lease_owner=NULL,lease_token=NULL,lease_expires_at=NULL,heartbeat_at=NULL WHERE operation_id=?",(now,merged_payload,state,opid))
                c.execute("UPDATE objectives SET mutation_state='confirmed',updated_at=? WHERE objective_id=?",(now,op['objective_id']))
                return {'effect_state':'confirmed','replay':False,'status':'completed','verification_state':state,'receipt_id':vrid,'sha256':vsha}
            if replay_safe:
                c.execute("UPDATE mutations SET effect_state='absent',do_not_replay=0,postcondition=?,readback=?,updated_at=? WHERE mutation_id=?",(json_dumps({'verified':False}),rb,now,mut['mutation_id']))
                c.execute("UPDATE operations SET status='queued',do_not_replay=0,receipt=?,verification_state='readback_absent',completed_at=NULL,lease_owner=NULL,lease_token=NULL,lease_expires_at=NULL,heartbeat_at=NULL WHERE operation_id=?",(merged_payload,opid))
                c.execute("UPDATE objectives SET mutation_state='clean',updated_at=? WHERE objective_id=?",(now,op['objective_id']))
                return {'effect_state':'absent','replay':True,'status':'queued','verification_state':'readback_absent','receipt_id':vrid,'sha256':vsha}
            c.execute("UPDATE mutations SET effect_state='unknown',do_not_replay=1,readback=?,postcondition=?,updated_at=? WHERE mutation_id=?",(rb,json_dumps({'verified':False}),now,mut['mutation_id']))
            c.execute("UPDATE operations SET status='blocked',do_not_replay=1,completed_at=COALESCE(completed_at,?),receipt=?,verification_state='postcondition_unverified',lease_owner=NULL,lease_token=NULL,lease_expires_at=NULL,heartbeat_at=NULL WHERE operation_id=?",(now,merged_payload,opid))
            c.execute("UPDATE objectives SET mutation_state='unknown',updated_at=? WHERE objective_id=?",(now,op['objective_id']))
            return {'effect_state':'unknown','replay':False,'status':'blocked','verification_state':'postcondition_unverified','receipt_id':vrid,'sha256':vsha}
    def retry_read_only(self,opid,lease_token,fence,error):
        """Record a failed read-only attempt and requeue it under supervisor budgets.

        This is the only automatic Playwright retry primitive. Mutations are never
        eligible because begin_mutation sets do_not_replay before dispatch.
        """
        now=utc_ts(); fsig=canonical_hash(error)
        with self.db.tx() as c:
            r=self._lease(c,opid,lease_token,fence)
            if r['mutation_class']!='read_only': raise LeaseError('retry_requires_read_only')
            c.execute('UPDATE attempts SET completed_at=?,outcome=?,failure_signature=? WHERE operation_id=? AND fence_version=?',(now,'retry',fsig,opid,fence))
            c.execute('UPDATE objectives SET failure_count=failure_count+1,last_failure_signature=?,updated_at=? WHERE objective_id=?',(fsig,now,r['objective_id']))
            same=c.execute('SELECT COUNT(*) FROM attempts WHERE operation_id=? AND attempt_signature=? AND failure_signature=?',(opid,r['attempt_signature'] or '',fsig)).fetchone()[0]
            obj=c.execute('SELECT * FROM objectives WHERE objective_id=?',(r['objective_id'],)).fetchone()
            loop_blocked = same >= int(obj['max_same_failure'])
            if loop_blocked:
                c.execute("UPDATE operations SET status='blocked',completed_at=?,verification_state='loop_blocked',failure_signature=?,lease_owner=NULL,lease_token=NULL,lease_expires_at=NULL,heartbeat_at=NULL WHERE operation_id=?",(now,fsig,opid))
                c.execute("UPDATE attempts SET outcome='blocked' WHERE operation_id=? AND fence_version=?",(opid,fence))
            else:
                c.execute("UPDATE operations SET status='queued',failure_signature=?,verification_state='retry_queued',lease_owner=NULL,lease_token=NULL,lease_expires_at=NULL,heartbeat_at=NULL WHERE operation_id=?",(fsig,opid))
        if loop_blocked:
            raise BudgetError('identical_failure_loop_blocked')
        return {'status':'queued','retry':True,'failure_signature':fsig}
    def latest_receipt(self, operation_id, kind):
        row = self.db.connect().execute(
            'SELECT payload FROM receipts WHERE operation_id=? AND kind=? ORDER BY rowid DESC LIMIT 1',
            (operation_id, kind),
        ).fetchone()
        return json.loads(row['payload']) if row else None

    def complete(self,opid,lease_token,fence,receipt,verified=False,extra_receipt=None):
        with self.db.tx() as c:
            r=self._lease(c,opid,lease_token,fence); now=utc_ts(); payload=json_dumps(receipt); rid=str(uuid.uuid4()); sh=canonical_hash(receipt)
            c.execute("UPDATE operations SET status='completed',completed_at=?,receipt=?,verification_state=?,lease_owner=NULL,lease_token=NULL,lease_expires_at=NULL,heartbeat_at=NULL WHERE operation_id=?",(now,payload,'verified' if verified else 'unverified',opid))
            c.execute('UPDATE attempts SET completed_at=?,outcome=? WHERE operation_id=? AND fence_version=?',(now,'completed',opid,fence)); c.execute('INSERT INTO receipts(receipt_id,operation_id,objective_id,kind,payload,sha256,created_at) VALUES(?,?,?,?,?,?,?)',(rid,opid,r['objective_id'],'complete',payload,sh,now))
            if r["opcode"] == "local.fs.watch.poll":
                c.execute("DELETE FROM receipts WHERE operation_id=? AND kind=?", (opid, WATCH_PAGE_RECEIPT))
            if extra_receipt is not None:
                kind, contents = extra_receipt
                c.execute(
                    'INSERT INTO receipts(receipt_id,operation_id,objective_id,kind,payload,sha256,created_at) VALUES(?,?,?,?,?,?,?)',
                    (str(uuid.uuid4()), opid, r['objective_id'], kind, json_dumps(contents), canonical_hash(contents), now),
                )
            if r['mutation_class'] in ('mutation','idempotent') and r['do_not_replay']:
                mut=c.execute('SELECT mutation_id FROM mutations WHERE operation_id=? ORDER BY created_at DESC LIMIT 1',(opid,)).fetchone()
                if mut:c.execute("UPDATE mutations SET effect_state=?,do_not_replay=1,postcondition=?,updated_at=? WHERE mutation_id=?",('confirmed' if verified else 'reported',json_dumps({'verified':bool(verified)}),now,mut['mutation_id']))
                c.execute("UPDATE objectives SET mutation_state=?,updated_at=? WHERE objective_id=?",('confirmed' if verified else 'reported',now,r['objective_id']))
        return {'receipt_id':rid,'sha256':sh}
    def fail(self,opid,lease_token,fence,error):
        with self.db.tx() as c:
            r=self._lease(c,opid,lease_token,fence); now=utc_ts(); fsig=canonical_hash(error)
            c.execute("UPDATE operations SET status='failed',completed_at=?,receipt=?,failure_signature=?,lease_owner=NULL,lease_token=NULL,lease_expires_at=NULL,heartbeat_at=NULL WHERE operation_id=?",(now,json_dumps(error),fsig,opid))
            c.execute('UPDATE attempts SET completed_at=?,outcome=?,failure_signature=? WHERE operation_id=? AND fence_version=?',(now,'failed',fsig,opid,fence))
            c.execute('UPDATE objectives SET failure_count=failure_count+1,last_failure_signature=?,updated_at=? WHERE objective_id=?',(fsig,now,r['objective_id']))
        return True
