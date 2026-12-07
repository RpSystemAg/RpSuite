from __future__ import annotations
import json, uuid, re
from .supervisor import BudgetError, LeaseError
from .util import json_dumps, utc_ts, canonical_hash
from .lease_heartbeat import LeaseHeartbeat

class WorkflowExecutionError(RuntimeError): pass

class WorkflowExecutor:
    """Durable deterministic skill/workflow executor.

    Strategy/retry/recovery decisions remain owned by DurableObjectiveSupervisor.
    Providers only execute opcodes through Dispatcher. Mutation steps are never
    considered complete without an explicit readback verification contract.
    """
    def __init__(self, registry, supervisor, dispatcher):
        self.registry=registry; self.supervisor=supervisor; self.dispatcher=dispatcher; self.db=registry.db

    def match_skills(self, capability):
        matches=[]
        for row in self.registry.list('skill'):
            rec=self.registry.get('skill',row['skill_id']); m=rec['manifest']
            if capability in (m.get('capability_requirements') or []):
                matches.append({'skill_id':row['skill_id'],'version':row['version'],'capability_requirements':m.get('capability_requirements',[])})
        return matches

    def _render(self, value, ctx):
        if isinstance(value,dict): return {k:self._render(v,ctx) for k,v in value.items()}
        if isinstance(value,list): return [self._render(v,ctx) for v in value]
        if not isinstance(value,str): return value
        if value.startswith('${') and value.endswith('}') and value.count('${')==1:
            key=value[2:-1]; return ctx.get(key,value)
        out=value
        for k,v in ctx.items(): out=out.replace('${'+str(k)+'}',str(v))
        return out

    def _subset(self, actual, expected):
        if isinstance(expected,dict):
            return isinstance(actual,dict) and all(k in actual and self._subset(actual[k],v) for k,v in expected.items())
        if isinstance(expected,list):
            return isinstance(actual,list) and len(actual)>=len(expected) and all(self._subset(actual[i],v) for i,v in enumerate(expected))
        return actual==expected

    def _verification(self, step, skill_manifest, ctx):
        spec=step.get('verification') if isinstance(step,dict) else None
        if not spec and skill_manifest:
            val=skill_manifest.get('validation')
            if isinstance(val,dict) and val.get('opcode'): spec=val
        return self._render(spec,ctx) if spec else None

    @staticmethod
    def _nested_explicit_negative(value, depth=0):
        if not isinstance(value,dict):
            return False
        if depth > 16:
            return True
        if value.get('ok') is False or value.get('verified') is False or value.get('effect_verified') is False:
            return True
        if (value.get('terminal') is False or value.get('complete') is False
                or value.get('applicationAccepted') is False or value.get('readback_required_before_retry') is True
                or value.get('degraded') is True or value.get('continuation_required') is True):
            return True
        status=str(value.get('status') or '').strip().lower()
        if status in {'queued','pending','accepted','waiting','waiting_external','waiting_for_browser','running','ready','failed','error',
                      'technical_error','degraded','blocked','timeout','cancelled','canceled','partial','execution_result_unverified'}:
            return True
        if value.get('error'):
            return True
        for key in ('result','data','task','job'):
            if isinstance(value.get(key),dict) and WorkflowExecutor._nested_explicit_negative(value[key],depth+1):
                return True
        return False

    @staticmethod
    def _terminal_success(value):
        # A transport envelope, pending job, or error payload is never proof of success.
        if not isinstance(value, dict) or not value or WorkflowExecutor._nested_explicit_negative(value):
            return False
        if value.get('ok') is False or value.get('verified') is False or value.get('effect_verified') is False:
            return False
        if value.get('terminal') is False or value.get('complete') is False or value.get('degraded'):
            return False
        if value.get('error') or value.get('continuation_required'):
            return False
        status = str(value.get('status') or '').strip().lower()
        if status in {'queued','waiting','waiting_external','waiting_for_browser','running','ready',
                      'failed','error','technical_error','degraded','blocked','cancelled','canceled',
                      'timeout','partial','execution_result_unverified'}:
            return False
        if status and status not in {'completed','completed_verified','verified','success','ok'}:
            return False
        return value.get('ok') is True or (status in {'completed_verified','verified','success','completed','ok'}
                     and value.get('verified') is True)

    @staticmethod
    def _typed_read_observation(opcode, value):
        # Only provider-specific, structured readback contracts qualify as evidence.
        # An arbitrary non-empty dict or a bare handle is not proof.
        if not isinstance(value, dict) or not value:
            return False
        if any(k in value for k in ('ok','status','terminal','error','job_id','task_id','degraded')):
            return False
        if opcode=='local.fs.stat':
            return isinstance(value.get('path'),str) and bool(value['path']) and (
                value.get('kind') in ('file','dir')) and isinstance(value.get('size'),int)
        if opcode=='local.fs.read':
            return isinstance(value.get('path'),str) and isinstance(value.get('size'),int) and (
                isinstance(value.get('bytes'),int)) and bool(re.fullmatch(r'[0-9a-fA-F]{64}',str(value.get('sha256') or '')))
        if opcode=='local.fs.hash':
            return isinstance(value.get('path'),str) and isinstance(value.get('size'),int) and (
                str(value.get('algorithm') or '').lower()=='sha256') and bool(re.fullmatch(r'[0-9a-fA-F]{64}',str(value.get('digest') or '')))
        if opcode=='local.fs.list':
            return isinstance(value.get('root'),str) and isinstance(value.get('entries'),list) and (
                type(value.get('truncated')) is bool)
        return False

    def _execute_readback(self, objective_id, subtask_id, suffix, spec):
        opcode=str(spec.get('opcode') or '')
        if not opcode: raise WorkflowExecutionError('verification_opcode_required')
        if self.dispatcher.mutation_class(opcode)!='read_only': raise WorkflowExecutionError('verification_must_be_read_only')
        args=spec.get('arguments') or {}; key=f'subtask:{subtask_id}:{suffix}:readback'
        op=self.supervisor.plan_operation(objective_id,'verification',opcode,str(args.get('path') or args.get('target') or ''),args,'read_only',key,'workflow-readback')
        if op['status']=='completed':
            if op.get('verification_state') not in ('verified','recovered_verified'):
                raise WorkflowExecutionError('cached_readback_receipt_not_verified')
            try: receipt=json.loads(op['receipt']) if op.get('receipt') else {}
            except Exception:raise WorkflowExecutionError('cached_readback_receipt_invalid_json')
            expected=spec.get('expect') if isinstance(spec,dict) else None
            typed=expected is not None and expected!={} and expected!=[] and self._typed_read_observation(opcode,receipt) and self._subset(receipt,expected)
            if not (self._terminal_success(receipt) or typed):
                raise WorkflowExecutionError('cached_readback_receipt_negative')
            return receipt
        claim=self.supervisor.claim(op['operation_id'],'workflow-executor',60); self.supervisor.mark_running(op['operation_id'],claim['lease_token'],claim['fence_version'])
        heartbeat=LeaseHeartbeat(self.db,'operation',operation_id=op['operation_id'],
                    lease_token=claim['lease_token'],fence_version=claim['fence_version'],interval_seconds=8,lease_seconds=60).start()
        try:
            result=self.dispatcher.execute(opcode,args)
            heartbeat.check()
            expected=spec.get('expect') if isinstance(spec,dict) else None
            typed_ok=(expected is not None and expected!={} and expected!=[] and
                      self._typed_read_observation(opcode,result) and self._subset(result,expected))
            if not (self._terminal_success(result) or typed_ok):
                self.supervisor.fail(op['operation_id'],claim['lease_token'],claim['fence_version'],
                                     {'code':'readback_not_terminal_verified','response_status':str(result.get('status')) if isinstance(result,dict) else ''})
                raise WorkflowExecutionError('readback_not_terminal_verified')
            heartbeat.stop()
            self.supervisor.complete(op['operation_id'],claim['lease_token'],claim['fence_version'],result,verified=True)
            return result
        except WorkflowExecutionError: raise
        except Exception as exc:
            self.supervisor.fail(op['operation_id'],claim['lease_token'],claim['fence_version'],{'code':'workflow_readback_failed','message':str(exc)}); raise
        finally:
            heartbeat.stop()

    def _run_operation(self, objective_id, subtask_id, index, step, skill_manifest, ctx):
        opcode=str(step.get('opcode') or '')
        if not opcode: raise WorkflowExecutionError('step_opcode_required')
        args=self._render(step.get('arguments') or {},ctx); target=str(args.get('path') or args.get('target') or args.get('url') or '')
        # Every side-effecting class, including so-called idempotent actions,
        # must use mutation fencing, write-ahead state and mandatory readback.
        declared_class=self.dispatcher.mutation_class(opcode)
        mc='read_only' if declared_class=='read_only' else 'mutation'
        key=f'subtask:{subtask_id}:op:{index}'
        op=self.supervisor.plan_operation(objective_id,'workflow',opcode,target,args,mc,key,'workflow')
        # Durable resume: never replay an uncertain mutation. Read back its postcondition.
        if op['status']=='blocked' and int(op.get('do_not_replay') or 0):
            spec=self._verification(step,skill_manifest,ctx)
            expect=spec.get('expect') if isinstance(spec,dict) else None
            if not isinstance(spec,dict) or not spec.get('opcode') or expect is None or expect=={} or expect==[]:
                raise WorkflowExecutionError('mutation_recovery_requires_explicit_postcondition')
            if self.dispatcher.mutation_class(str(spec['opcode']))!='read_only':
                raise WorkflowExecutionError('mutation_recovery_readback_must_be_read_only')
            rb=self._execute_readback(objective_id,subtask_id,f'{index}:recovery',spec)
            ok=(self._terminal_success(rb) or self._typed_read_observation(str(spec['opcode']),rb)) and self._subset(rb,self._render(expect,ctx))
            rec=self.supervisor.reconcile_mutation(op['operation_id'],rb,postcondition_verified=ok,replay_safe=False)
            if not ok: raise WorkflowExecutionError('mutation_postcondition_not_verified')
            return {'recovered':True,'operation_id':op['operation_id'],'readback':rb,'reconciliation':rec}
        if op['status']=='completed':
            if op.get('verification_state') not in ('verified','recovered_verified'):
                raise WorkflowExecutionError('cached_workflow_step_unverified')
            if not op.get('receipt'):
                raise WorkflowExecutionError('cached_workflow_step_receipt_missing')
            try: receipt=json.loads(op['receipt'])
            except Exception:raise WorkflowExecutionError('cached_workflow_step_receipt_invalid_json')
            if not (self._terminal_success(receipt) or (mc=='read_only' and self._typed_read_observation(opcode,receipt))):
                raise WorkflowExecutionError('cached_workflow_step_receipt_negative')
            return receipt
        if mc=='mutation':
            spec=self._verification(step,skill_manifest,ctx)
            expect=spec.get('expect') if isinstance(spec,dict) else None
            if not isinstance(spec,dict) or not spec.get('opcode') or expect is None or expect=={} or expect==[]:
                raise WorkflowExecutionError('mutation_verification_contract_required_before_dispatch')
            if self.dispatcher.mutation_class(str(spec['opcode']))!='read_only':
                raise WorkflowExecutionError('mutation_verification_opcode_not_read_only')
        claim=self.supervisor.claim(op['operation_id'],'workflow-executor',60); self.supervisor.mark_running(op['operation_id'],claim['lease_token'],claim['fence_version'])
        if mc=='mutation': self.supervisor.begin_mutation(op['operation_id'],claim['lease_token'],claim['fence_version'],{'subtask_id':subtask_id,'step_index':index})
        heartbeat=LeaseHeartbeat(self.db,'operation',operation_id=op['operation_id'],
                    lease_token=claim['lease_token'],fence_version=claim['fence_version'],interval_seconds=8,lease_seconds=60).start()
        try:
            result=self.dispatcher.execute(opcode,args)
            heartbeat.check()
            mutation_typed_result=(mc=='mutation' and opcode in ('local.fs.write','local.fs.mkdir')
                                   and self._typed_read_observation('local.fs.stat',result))
            read_typed_result=(mc=='read_only' and self._typed_read_observation(opcode,result))
            if not (self._terminal_success(result) or mutation_typed_result or read_typed_result):
                if mc=='mutation':
                    self.supervisor.mutation_uncertain(op['operation_id'],claim['lease_token'],claim['fence_version'],
                                                       'mutation_dispatch_nonterminal_or_negative')
                else:
                    self.supervisor.fail(op['operation_id'],claim['lease_token'],claim['fence_version'],
                                         {'code':'read_only_nonterminal_or_negative'})
                raise WorkflowExecutionError('workflow_step_terminal_success_required')
            if mc=='mutation':
                spec=self._verification(step,skill_manifest,ctx)
                if not spec:
                    self.supervisor.mutation_uncertain(op['operation_id'],claim['lease_token'],claim['fence_version'],'workflow_mutation_requires_readback')
                    raise WorkflowExecutionError('mutation_requires_readback_verification')
                try:
                    rb=self._execute_readback(objective_id,subtask_id,str(index),spec)
                except Exception:
                    self.supervisor.mutation_uncertain(op['operation_id'],claim['lease_token'],claim['fence_version'],
                                                       'mutation_readback_failed_or_unverified')
                    raise
                expect=self._render(spec['expect'],ctx)
                ok=(self._terminal_success(rb) or self._typed_read_observation(str(spec['opcode']),rb)) and self._subset(rb,expect)
                if not ok:
                    self.supervisor.mutation_uncertain(op['operation_id'],claim['lease_token'],claim['fence_version'],'workflow_postcondition_mismatch')
                    raise WorkflowExecutionError('mutation_postcondition_not_verified')
                complete_receipt={'ok':True,'status':'completed_verified','terminal':True,'verified':True,
                                  'result':result,'readback':rb,'operation_id':op['operation_id']}
                heartbeat.stop()
                self.supervisor.complete(op['operation_id'],claim['lease_token'],claim['fence_version'],complete_receipt,verified=True)
                return complete_receipt
            heartbeat.stop()
            self.supervisor.complete(op['operation_id'],claim['lease_token'],claim['fence_version'],result,verified=True)
            return result
        except WorkflowExecutionError: raise
        except Exception as exc:
            if mc=='read_only': self.supervisor.fail(op['operation_id'],claim['lease_token'],claim['fence_version'],{'code':'workflow_step_failed','message':str(exc),'type':type(exc).__name__})
            else: self.supervisor.mutation_uncertain(op['operation_id'],claim['lease_token'],claim['fence_version'],'workflow_exception_after_mutation_start:'+type(exc).__name__)
            raise
        finally:
            heartbeat.stop()

    def execute_canonical(self, scope_id, request_id, workflow_id, arguments=None):
        # Scope and request are explicit. Deriving idempotency solely from the
        # semantic intent would improperly cache future distinct audit runs.
        if not isinstance(scope_id,str) or not re.fullmatch(r'[A-Za-z0-9_.:-]{3,128}',scope_id):
            raise WorkflowExecutionError('canonical_scope_id_required')
        if not isinstance(request_id,str) or not re.fullmatch(r'[A-Za-z0-9_.:-]{8,128}',request_id):
            raise WorkflowExecutionError('canonical_request_id_required')
        if not isinstance(workflow_id,str) or not workflow_id:
            raise WorkflowExecutionError('canonical_workflow_id_required')
        args=arguments if arguments is not None else {}
        if not isinstance(args,dict):
            raise WorkflowExecutionError('canonical_arguments_object_required')
        wf=self.registry.get('workflow',workflow_id)
        if not wf:raise WorkflowExecutionError('canonical_workflow_not_found')
        oid=str(uuid.uuid5(uuid.NAMESPACE_URL,'rpsuite.canonical.v1:'+json_dumps([scope_id,request_id])))
        proof=canonical_hash(workflow_id,wf['version'],args)
        correlation='canonical:'+proof
        scope_label='canonical_scope:'+scope_id
        obj=self.supervisor.create_objective(oid,work_id=scope_label,correlation_id=correlation)
        if obj['work_id']!=scope_label or obj['correlation_id']!=correlation:
            raise WorkflowExecutionError('canonical_request_identity_conflict')
        result=self.execute(workflow_id,args,objective_id=oid)
        result['canonical_intent']={'scope_id':scope_id,'request_id':request_id,
                                    'workflow_id':workflow_id,'version':wf['version']}
        result['canonical_run_id']=oid
        return result

    def plan(self, workflow_id, arguments=None, objective_id=None):
        if not self.registry.get('workflow', workflow_id):
            raise KeyError('workflow_not_found')
        objective = self.supervisor.create_objective(objective_id, correlation_id='workflow:'+workflow_id)
        return self.registry.plan_workflow(objective['objective_id'], workflow_id, arguments)

    def execute(self, workflow_id, arguments=None, objective_id=None, *, allowed_opcodes=None):
        wf=self.registry.get('workflow',workflow_id)
        if not wf: raise KeyError('workflow_not_found')
        oid=objective_id or str(uuid.uuid4())
        if not self.supervisor.get_objective(oid): self.supervisor.create_objective(oid,correlation_id='workflow:'+workflow_id)
        subtasks=self.registry.list_subtasks(oid)
        if not subtasks: self.registry.plan_workflow(oid,workflow_id,arguments or {}); subtasks=self.registry.list_subtasks(oid)
        for sub in subtasks:
            if sub['workflow_id'] != workflow_id:
                raise WorkflowExecutionError('workflow_reentry_identity_conflict')
            saved_args = (sub.get('arguments') or {}).get('workflow_arguments', {})
            if arguments is not None and arguments != saved_args:
                raise WorkflowExecutionError('workflow_reentry_arguments_conflict')
            if allowed_opcodes is not None:
                saved_step = (sub.get('arguments') or {}).get('step') or {}
                if sub.get('skill_id') or saved_step.get('opcode') not in allowed_opcodes:
                    raise WorkflowExecutionError('reusable_procedure_disallowed_step')
        results=[]
        for sub in subtasks:
            if sub['status']=='completed': results.append(sub.get('result')); continue
            step=(sub.get('arguments') or {}).get('step') or {}
            wfargs=(sub.get('arguments') or {}).get('workflow_arguments') or {}
            ctx={**wfargs, **self._render(step.get('arguments') or {}, wfargs)}
            skill_manifest=None; steps=[step]
            if step.get('skill_id'):
                if sub.get('skill_manifest'):
                    skill_manifest=sub['skill_manifest']
                else:
                    sk=self.registry.get('skill',step['skill_id'])
                    if not sk: raise KeyError('skill_not_found:'+str(step['skill_id']))
                    skill_manifest=sk['manifest']
                steps=skill_manifest.get('steps') or []
            claimed_status='running'
            claim_token=uuid.uuid4().hex
            claim_fence=0
            with self.db.tx() as c:
                current=c.execute("SELECT status,result,claim_expires_at,claim_fence FROM subtasks WHERE subtask_id=?",
                                  (sub['subtask_id'],)).fetchone()
                if not current: raise WorkflowExecutionError('subtask_record_missing')
                if current['status']=='completed' and current['result']:
                    results.append(json.loads(current['result']))
                    continue
                now=utc_ts()
                if current['status'] in ('planned','blocked'):
                    next_state='running'
                elif current['status'] in ('running','recovering'):
                    expires=current['claim_expires_at']
                    if expires is None or int(expires)>now:
                        return {'ok':False,'status':'waiting_external','terminal':False,'objective_id':oid,
                                'workflow_id':workflow_id,'subtask_id':sub['subtask_id'],'reason':'subtask_lease_held_or_unknown',
                                'replay':False}
                    prefix='subtask:'+sub['subtask_id']+':'
                    # The operation fence permits reclaiming expired leases. A dispatched
                    # mutation must first enter the existing readback-only recovery path.
                    still_active = c.execute(
                        """SELECT operation_id FROM operations
                           WHERE objective_id=? AND idempotency_key LIKE ? AND status IN ('leased','running')
                             AND (lease_expires_at IS NULL OR lease_expires_at > ? OR do_not_replay=1)
                           LIMIT 1""",
                        (oid, prefix + '%', now),
                    ).fetchone()
                    if still_active:
                        return {'ok':False,'status':'waiting_external','terminal':False,'objective_id':oid,
                                'workflow_id':workflow_id,'subtask_id':sub['subtask_id'],
                                'reason':'active_operation_or_unverified_recovery','replay':False}
                    next_state='recovering'
                else:
                    raise WorkflowExecutionError('subtask_admission_conflict')
                claim_fence=int(current['claim_fence'] or 0)+1
                updated=c.execute("UPDATE subtasks SET status=?,claim_token=?,claim_expires_at=?,claim_fence=?,updated_at=? WHERE subtask_id=? AND claim_fence=?",
                                  (next_state,claim_token,now+180,claim_fence,now,sub['subtask_id'],claim_fence-1))
                if updated.rowcount!=1:raise WorkflowExecutionError('subtask_lease_cas_failed')
                claimed_status=next_state
            subtask_heartbeat=LeaseHeartbeat(self.db,'subtask',subtask_id=sub['subtask_id'],
                              lease_token=claim_token,fence_version=claim_fence,
                              interval_seconds=12,lease_seconds=180).start()
            step_results=[]
            try:
                for i,inner in enumerate(steps):
                    merged=dict(inner); merged['arguments']={**(inner.get('arguments') or {}),**(step.get('arguments') or {})}
                    step_results.append(self._run_operation(oid,sub['subtask_id'],i,merged,skill_manifest,ctx))
                    subtask_heartbeat.check()
                payload={'steps':step_results}
                subtask_heartbeat.check()
                subtask_heartbeat.stop()
                updated=self.db.connect().execute("UPDATE subtasks SET status='completed',result=?,error=NULL,claim_token=NULL,claim_expires_at=NULL,updated_at=? WHERE subtask_id=? AND status=? AND claim_token=? AND claim_fence=?",
                                                  (json_dumps(payload),utc_ts(),sub['subtask_id'],claimed_status,claim_token,claim_fence))
                if updated.rowcount!=1:
                    raise WorkflowExecutionError('stale_subtask_completion_fenced')
                results.append(payload)
            except Exception as exc:
                self.db.connect().execute("UPDATE subtasks SET status='blocked',error=?,claim_token=NULL,claim_expires_at=NULL,updated_at=? WHERE subtask_id=? AND status=? AND claim_token=? AND claim_fence=?",
                                          (json_dumps({'type':type(exc).__name__,'message':str(exc)}),utc_ts(),sub['subtask_id'],claimed_status,claim_token,claim_fence))
                raise
            finally:
                subtask_heartbeat.stop()
        return {'ok':True,'objective_id':oid,'workflow_id':workflow_id,'subtasks':self.registry.list_subtasks(oid),'results':results}
