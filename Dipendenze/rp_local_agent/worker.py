from __future__ import annotations
import hashlib
import json
import logging
import random
import threading
import time
from pathlib import Path
from re import fullmatch

from .api import browser_execution_incomplete, browser_execution_rejected
from .fs_provider import file_write_bytes
from .lease_heartbeat import LeaseHeartbeat, LostLeaseError
from .supervisor import LeaseError
from .util import utc_ts
from .wordpress_transport import pairing_identity

LOG = logging.getLogger(__name__)
EFFECT_SCHEMA = 'rpsuite.task-effect.v1'
EFFECT_RECEIPT_KIND = 'wordpress_effect'
OUTBOX_MAX_ATTEMPTS = 8
BROWSER_LIFECYCLE_ACTIONS = frozenset(('local.playwright.launch', 'local.playwright.navigate', 'local.playwright.close'))
PROCEDURE_ACTIONS = frozenset(('skill.register', 'workflow.register', 'workflow.execute', 'workflow.resume'))
REGISTRY_EFFECT_ACTIONS = PROCEDURE_ACTIONS | {'skill.delete', 'workflow.delete'}
PROCEDURE_READS = frozenset(('local.fs.read', 'local.fs.read_many', 'local.fs.stat', 'local.fs.hash', 'local.fs.list', 'local.fs.find'))


class _WordPressLeaseHeartbeat:
    def __init__(self, wp, task_id, lease, pairing, interval):
        self.wp = wp
        self.task_id = task_id
        self.lease = lease
        self.pairing = pairing
        self.interval = interval
        self.stopped = threading.Event()
        self.failure = None
        self.thread = threading.Thread(target=self.run, name='rp-wordpress-lease', daemon=True)

    def run(self):
        while not self.stopped.wait(self.interval):
            try:
                response = self.wp.task_heartbeat(self.task_id, self.lease, expected_pairing=self.pairing)
                if not isinstance(response, dict) or response.get('ok') is not True:
                    raise LostLeaseError('wordpress_task_lease_rejected')
            except Exception as exc:
                self.failure = exc
                return

    def check(self):
        if self.failure is not None:
            raise LostLeaseError('wordpress_task_lease_unconfirmed') from self.failure

    def __enter__(self):
        self.thread.start()
        return self

    def __exit__(self, *exc):
        self.stopped.set()
        self.thread.join(timeout=9)


class OutboundWorker:
    heartbeat_interval_seconds = 10.0

    def __init__(self,wp,local_tasks,dispatcher,supervisor):self.wp=wp;self.local_tasks=local_tasks;self.dispatcher=dispatcher;self.supervisor=supervisor;self._stop=threading.Event();self.thread=None
    def start(self):
        if self.thread and self.thread.is_alive():return
        self._stop.clear();self.thread=threading.Thread(target=self.run,daemon=True,name='rp-wordpress-outbound');self.thread.start()
    def stop(self):self._stop.set()
    def run(self):
        delay = 0.25
        while not self._stop.is_set():
            try:
                credentials = self.wp.creds()
                if not credentials:self._stop.wait(2);continue
                pairing = pairing_identity(credentials)
                self._retry_deliveries(credentials)
                task=self.wp.next_task(10, expected_pairing=pairing)
                delay = 0.25
                if not task:continue
                self._handle(task, pairing)
            except Exception as exc:
                LOG.warning('WordPress task polling failed (%s)', type(exc).__name__)
                self._stop.wait(random.uniform(delay / 2, delay))
                delay = min(15.0, delay * 2)

    def _handle(self, task, pairing=None):
        tid=str(task.get('task_uuid') or '');lease=str(task.get('lease_token') or '')
        if not tid or not lease:return
        try:
            pairing = pairing or pairing_identity(self.wp.creds() or {})
            self.wp.running(tid, lease, expected_pairing=pairing)
            with _WordPressLeaseHeartbeat(self.wp, tid, lease, pairing, self.heartbeat_interval_seconds) as heartbeat:
                self._handle_running(task, tid, lease, heartbeat)
        except Exception as exc:
            # An unacknowledged delivery cannot prove failure. Preserve local
            # evidence and use the same task identity on any later delivery.
            LOG.warning('WordPress task %s delivery interrupted (%s)', tid, type(exc).__name__)

    def _handle_running(self, task, tid, lease, heartbeat):
        action=str(task.get('action') or '');args=task.get('arguments') or {};objective=str(task.get('objective') or '')
        # WordPress 2.x Browser Agent tasks include both typed playwright_* actions and the
        # resident command IR action `prstudio_command`.  RP Local Agent must never try to
        # interpret resident Browser IR as a local opcode.  When a legacy/upgraded WordPress
        # queue hands such a task to this peer, forward it only to one explicitly resolved
        # local Browser Extension.  Never enqueue an unbound task when multiple extensions
        # are paired: first-claim wins would make tab ownership nondeterministic.
        executor_role=str(task.get('executor_role') or args.get('executor_role') or '').lower()
        if action=='prstudio_command' and not (args.get('commands') or args.get('intent') or args.get('workflow_id') or args.get('capability_id') or (args.get('operation') and (args.get('domain') or args.get('entity')))):
            self.wp.fail(tid,lease,{'code':'orchestrator_structure_required','message':'Local/Browser executor refuses objective-only semantic routing. The model must provide exact structured command fields.'});return
        # An upstream WordPress operation cannot become a browser command
        # merely because both use the exact prstudio_command opcode.
        declared_domain=str(args.get('domain') or '').strip().lower()
        declared_entity=str(args.get('entity') or '').strip().lower()
        explicit_browser=executor_role=='browser_executor' or declared_domain in ('browser','browser_agent') or declared_entity in ('browser','tab','page')
        if action=='prstudio_command' and (declared_domain and declared_domain not in ('browser','browser_agent') or not explicit_browser):
            self.wp.fail(tid,lease,{'code':'local_browser_route_unproven',
                'message':'This exact WordPress/operations command is not owned by the Local Browser executor.',
                'pre_dispatch':True,'effect':{'executed':False,'mutated':False}});return
        browser_names={'screenshot','navigate','inspect','accessibility_tree','dom_snapshot','computed_styles','headers','network_log','console_log','verify_url','verify_visual'}
        browser_handoff=(executor_role=='browser_executor' or
            (action=='prstudio_command' and explicit_browser) or action in browser_names or
            action.startswith('browser.') or action.startswith('playwright_')) and not (args.get('local_session_id') or args.get('session_id'))
        if browser_handoff:
            forwarded=dict(args)
            requested_peer=str(forwarded.pop('extension_device_id','') or forwarded.pop('local_browser_device_id','') or '')
            browser=getattr(self.dispatcher,'browser',None) if self.dispatcher is not None else None
            bridge=getattr(browser,'bridge',None) if browser is not None else None
            direct_error=None
            # Discovery is strictly pre-dispatch. It cannot have caused a
            # browser mutation, so only THIS failure can use a durable fallback.
            if bridge is None:
                direct_error=RuntimeError('resident_browser_bridge_not_configured')
            else:
                try:
                    bridge.resolve(
                        profile_instance_id=str(forwarded.get('profile_instance_id') or '') or None,
                        browser_family=str(forwarded.get('browser_family') or forwarded.get('browser') or '') or None,
                    )
                except Exception as exc:
                    direct_error=exc
            if direct_error is None:
                # The extension may perform an action and lose its receipt.
                # Any exception after the send is potentially POST-dispatch.
                # Never automatically dispatch the same task to another peer.
                heartbeat.check()
                try:
                    result=browser.execute_extension(action,forwarded,{},
                        forwarded.get('profile_instance_id'),
                        forwarded.get('browser_family') or forwarded.get('browser'))
                except Exception as exc:
                    self.wp.fail(tid,lease,{'code':'resident_browser_outcome_unverified',
                        'message':'Browser action may have been applied; independent readback required before any new attempt.',
                        'type':type(exc).__name__,'direct_error':str(exc),
                        'do_not_replay':True,'readback_required':True,'mutation_effect':'unknown',
                        'task_uuid':tid});return
                if browser_execution_rejected(result):
                    self.wp.fail(tid,lease,{'code':'resident_browser_result_rejected',
                        'message':'Browser action returned a rejected result; do not treat this as success.',
                        'do_not_replay':True,'readback_required':True,
                        'mutation_effect':'unknown','task_uuid':tid});return
                if browser_execution_incomplete(result):
                    # A queue/in-flight receipt is not proof that the page operation finished.
                    # Never redispatch this task: its side effect may still be in progress.
                    self.wp.fail(tid,lease,{'code':'resident_browser_response_not_terminal',
                        'message':'Browser action has no terminal receipt. Check the effect before retrying.',
                        'do_not_replay':True,'readback_required':True,
                        'mutation_effect':'unknown','task_uuid':tid});return
                heartbeat.check()
                self.wp.complete(tid,lease,result);return
            else:
                # Durable fallback only when no action has been dispatched.
                heartbeat.check()
                try:
                    peer=self.local_tasks.resolve_target_device(requested_peer,role='browser')
                    self.local_tasks.enqueue(action,forwarded,device_id=peer,objective=objective,idempotency_key='upstream:'+tid,task_uuid=tid,upstream_task_uuid=tid,upstream_lease_token=lease)
                except Exception as e:
                    try:self.wp.fail(tid,lease,{'code':'local_browser_handoff_failed','message':str(e),'direct_error':str(direct_error),'type':type(e).__name__})
                    except Exception:pass
                    return
                deadline=time.monotonic()+max(20,float(args.get('timeout_ms',30000))/1000+10)
                while time.monotonic()<deadline and not self._stop.is_set():
                    heartbeat.check()
                    state=self.local_tasks.get(tid)
                    if state and state['status']=='completed':self.wp.complete(tid,lease,state.get('result') or {});return
                    if state and state['status']=='failed':self.wp.fail(tid,lease,state.get('error') or {'code':'local_browser_failed'});return
                    self._stop.wait(.25)
                heartbeat.check()
                self.wp.fail(tid,lease,{'code':'local_browser_outcome_unverified',
                    'message':'Durable Browser peer did not return a terminal receipt; the action may still be running.',
                    'direct_error':str(direct_error),'task_uuid':tid,
                    'do_not_replay':True,'readback_required':True,'mutation_effect':'unknown'});return
        self._handle_local(task, action, args, tid, lease, heartbeat)

    @staticmethod
    def _effect_receipt(operation, effect, readback=None, task_id=None):
        verified = effect == 'confirmed'
        receipt = {
            'schema': EFFECT_SCHEMA,
            'operation_id': operation['operation_id'],
            'attempt': int(operation['fence_version']),
            'mutation_class': operation['mutation_class'],
            'effect': effect,
            'verified': verified,
            'do_not_replay': True,
            'readback_required': not verified,
        }
        if readback is not None:
            receipt['readback'] = readback
        if task_id is not None:
            receipt['task_id'] = task_id
        return receipt

    @staticmethod
    def _unverified_error(receipt):
        return {
            'code': 'local_effect_unverified',
            'message': 'The original operation requires independent readback before a new attempt.',
            'mutation_effect': receipt['effect'],
            'do_not_replay': True,
            'readback_required': True,
            'retryable': False,
            'receipt': receipt,
        }

    def _write_readback(self, action, args):
        if action != 'local.fs.write':
            return None
        expected = hashlib.sha256(file_write_bytes(args.get('data', ''), args.get('binary', False))).hexdigest()
        try:
            observed = self.dispatcher.execute('local.fs.hash', {'path': args['path']})['digest']
        except Exception as exc:
            LOG.warning('Local file write readback failed (%s)', type(exc).__name__)
            observed = None
        return {'method': 'sha256', 'expected_sha256': expected, 'observed_sha256': observed}

    def _process_start_readback(self, result):
        fields = ('process_id', 'pid', 'started_at', 'status', 'interactive_attached')
        process_id = result.get('process_id')
        if not process_id or not isinstance(result.get('pid'), int) or result['pid'] <= 0:
            return None, None
        observed = self.dispatcher.execute('local.process.status', {'process_id': process_id})
        if any(result.get(key) != observed.get(key) for key in fields[:3]):
            return None, None
        if observed.get('status') not in ('running', 'completed', 'crashed'):
            return None, None
        # A registered launch is a terminal task even while the child is running.
        # Keep the command line and process log paths in the Local registry.
        state = {key: observed[key] for key in fields}
        return {'ok': True, 'terminal': True, **state}, {'method': 'local_process_registry', **state}

    def _archive_read_page(self, args):
        # Bound both the stored list length and its serialized size.
        limit = max(1, min(int(args.get('max_entries', 10000)), 128))
        result = self.dispatcher.execute('local.archive.inspect', {**args, 'max_entries': limit})
        budget = 49152
        entries = result['entries']
        for index, entry in enumerate(entries):
            budget -= len(json.dumps(entry, ensure_ascii=False).encode('utf-8')) + 1
            if budget < 0:
                if index == 0:
                    raise ValueError('archive_entry_metadata_budget_exceeded')
                result.update(entries=entries[:index], truncated=True, next_offset=result['offset'] + index)
                break
        if result['truncated']:
            result['next_arguments'] = {'archive': args['archive'], 'offset': result['next_offset'], 'max_entries': limit}
        return result

    def _registry_effect_readback(self, action, args, result):
        if result.get('ok') is not True:
            return None
        kind, operation = action.split('.')
        identifier = result.get(f'{kind}_id')
        registry = self.dispatcher.registry
        if operation == 'delete':
            identifier = args[f'{kind}_id']
            deleted = result.get('deleted')
            if (not identifier or type(deleted) is not int or deleted not in (0, 1)
                    or registry.get(kind, identifier) is not None):
                return None
            return {'method': 'local_registry_readback', 'action': action, 'id': identifier,
                    'deleted': deleted, 'present': False}
        if operation == 'register':
            saved = registry.get(kind, identifier)
            if not saved or saved['manifest'] != args['manifest'] or saved['version'] != result.get('version'):
                return None
            return {'method': 'local_registry_readback', 'action': action, 'id': identifier, 'version': saved['version']}
        objective = result.get('objective_id')
        rows = registry.list_subtasks(objective)
        if (not objective or identifier != args['workflow_id'] or not rows or
            any(row['workflow_id'] != identifier or row['status'] != 'completed' for row in rows) or
            [row['result'] for row in rows] != result.get('results')):
            return None
        return {'method': 'local_registry_readback', 'action': action, 'id': identifier,
                'objective_id': objective, 'completed_steps': len(rows)}

    def _workflow_plan_readback(self, args, result):
        objective_id = result.get('objective_id')
        workflow_id = args['workflow_id']
        if (result.get('ok') is not True or not objective_id or result.get('workflow_id') != workflow_id
                or (args.get('objective_id') and objective_id != args['objective_id'])):
            return None
        rows = self.dispatcher.registry.list_subtasks(objective_id)
        subtasks = [row['subtask_id'] for row in rows]
        if (not subtasks or subtasks != result.get('subtasks') or len(subtasks) != result.get('count')
                or any(row['workflow_id'] != workflow_id or
                       row['arguments'].get('workflow_arguments') != (args.get('arguments') or {}) for row in rows)):
            return None
        return {'method':'local_workflow_plan_readback','workflow_id':workflow_id,
                'objective_id':objective_id,'subtasks':subtasks}

    def _validate_reusable_procedure(self, action, args):
        kind, operation = action.split('.')
        registry = self.dispatcher.registry
        if operation == 'register':
            manifest = args['manifest']
        else:
            saved = registry.get('workflow', args['workflow_id'])
            manifest = saved['manifest'] if saved else {}
        steps = manifest.get('steps')
        if not isinstance(steps, list) or not steps or len(steps) > 32:
            raise ValueError('reusable_procedure_steps_invalid')
        if any(not isinstance(step, dict) or step.get('opcode') not in PROCEDURE_READS or step.get('skill_id') for step in steps):
            raise PermissionError('reusable_procedure_requires_bounded_filesystem_reads')
        if operation != 'register' and args.get('objective_id'):
            rows = registry.list_subtasks(args['objective_id'])
            recorded_steps = [row['arguments']['step'] for row in rows]
            if not rows or recorded_steps != steps or any(row['skill_id'] for row in rows):
                raise PermissionError('reusable_procedure_objective_steps_mismatch')

    def _deliver_observation_image(self, result, task_id, lease, pairing):
        image = result['screenshot']
        try:
            directory = (self.dispatcher.browser.state_dir / 'screenshots').resolve(strict=True)
            path = Path(image['path']).resolve(strict=True)
            if path.parent != directory or path.suffix.lower() != '.png':
                raise ValueError('observation_image_outside_capture_directory')
            limit = 6 * 1024 * 1024
            with path.open('rb') as source:
                data = source.read(limit + 1)
            digest = hashlib.sha256(data).hexdigest()
            if (len(data) > limit or not data.startswith(b'\x89PNG\r\n\x1a\n')
                    or len(data) != image['bytes'] or digest != image['sha256']):
                raise ValueError('observation_image_integrity_or_size')
            artifact = self.wp.upload_observation_screenshot(task_id, lease, data, expected_pairing=pairing)
            artifact_id = str(artifact.get('artifact_id', ''))
            if (not fullmatch(r'[a-f0-9]{32}', artifact_id) or artifact.get('task_id') != task_id
                    or artifact.get('bytes') != len(data) or artifact.get('sha256') != digest
                    or artifact.get('mime_type') != 'image/png'):
                raise ValueError('observation_image_receipt_mismatch')
        except (OSError, RuntimeError, TypeError, AttributeError, KeyError, ValueError) as exc:
            LOG.warning('Observation image retained locally (%s)', type(exc).__name__)
            return {**result, 'screenshot': {**image, 'delivery': 'local_file'}}
        return {**result, 'screenshot': {**image, 'delivery': 'wordpress_artifact', 'artifact_id': artifact_id}}

    def _publish_local(self, operation, tid, lease, pairing):
        status = operation['status']
        effect = self.supervisor.latest_receipt(operation['operation_id'], EFFECT_RECEIPT_KIND)
        if status == 'completed':
            result = json.loads(operation['receipt'])
            if operation['mutation_class'] == 'read_only':
                self.wp.complete(tid, lease, result, expected_pairing=pairing)
                return True
            if effect and effect['verified'] and operation['verification_state'] in ('verified', 'recovered_verified'):
                self.wp.complete(tid, lease, result, receipt=effect, expected_pairing=pairing)
                return True
        if operation['mutation_class'] != 'read_only' and (
            status in ('completed', 'blocked') or operation['do_not_replay']
        ):
            receipt = effect or self._effect_receipt(operation, 'reported' if status == 'completed' else 'unknown')
            self.wp.fail(tid, lease, self._unverified_error(receipt), expected_pairing=pairing)
            return True
        if status == 'failed':
            self.wp.fail(tid, lease, json.loads(operation['receipt']), expected_pairing=pairing)
            return True
        return False

    def _remember_delivery(self, tid, lease, operation_id, pairing, attempt):
        row = self.supervisor.db.connect().execute(
            'INSERT INTO wordpress_outbox(task_uuid,operation_id,pairing_identity,lease_token,upstream_attempt,next_attempt_at) '
            'VALUES(?,?,?,?,?,?) ON CONFLICT(task_uuid) DO UPDATE SET lease_token=excluded.lease_token, '
            'upstream_attempt=excluded.upstream_attempt, '
            'next_attempt_at=CASE WHEN wordpress_outbox.lease_token=excluded.lease_token '
            'THEN wordpress_outbox.next_attempt_at ELSE excluded.next_attempt_at END, '
            'attempts=CASE WHEN wordpress_outbox.lease_token=excluded.lease_token '
            'THEN wordpress_outbox.attempts ELSE 0 END WHERE '
            'wordpress_outbox.operation_id=excluded.operation_id AND '
            'wordpress_outbox.pairing_identity=excluded.pairing_identity AND '
            '(excluded.upstream_attempt>wordpress_outbox.upstream_attempt OR '
            '(excluded.upstream_attempt=wordpress_outbox.upstream_attempt AND '
            'excluded.lease_token=wordpress_outbox.lease_token))',
            (tid, operation_id, pairing, lease, attempt, utc_ts() + 2),
        )
        if row.rowcount != 1:
            raise PermissionError('wordpress_task_pairing_or_stale_attempt')

    def _acknowledge_delivery(self, tid, lease):
        # Keep the task's original pairing binding, but drop its bearer lease.
        self.supervisor.db.connect().execute(
            'UPDATE wordpress_outbox SET lease_token=NULL WHERE task_uuid=? AND lease_token=?',
            (tid, lease),
        )

    def _retry_deliveries(self, credentials):
        pairing = pairing_identity(credentials)
        db = self.supervisor.db.connect()
        now = utc_ts()
        waiting = db.execute(
            'SELECT w.* FROM wordpress_outbox w JOIN operations o USING(operation_id) '
            'WHERE w.pairing_identity=? AND w.lease_token IS NOT NULL AND w.attempts<? '
            'AND w.next_attempt_at<=? AND (o.status IN (\'completed\',\'failed\',\'blocked\') '
            'OR (o.do_not_replay=1 AND o.lease_expires_at<=?)) ORDER BY w.next_attempt_at LIMIT 2',
            (pairing, OUTBOX_MAX_ATTEMPTS, now, now),
        ).fetchall()
        for row in waiting:
            if self._stop.is_set():
                return
            tid, lease = row['task_uuid'], row['lease_token']
            # Reserve this retry before touching the network and reject an old
            # selection if a different worker has seen a replacement lease.
            updated = db.execute(
                'UPDATE wordpress_outbox SET attempts=attempts+1,next_attempt_at=? '
                'WHERE task_uuid=? AND lease_token=? AND attempts=?',
                (now + min(60, 2 ** (int(row['attempts']) + 1)), tid, lease, row['attempts']),
            )
            if updated.rowcount != 1:
                continue
            operation = self.supervisor.get_operation(row['operation_id'])
            try:
                delivered = self._publish_local(operation, tid, lease, pairing)
            except Exception as exc:
                LOG.warning('WordPress task %s receipt retry failed (%s)', tid, type(exc).__name__)
                if isinstance(exc, RuntimeError) and str(exc).startswith('http_409:'):
                    try:
                        status = self.wp.task_status(tid, expected_pairing=pairing)['status']
                    except Exception:
                        continue
                    # A terminal WordPress task cannot accept this delivery any
                    # longer. The Local operation and proof stay in the ledger.
                    delivered = str(status).lower() in ('completed', 'failed', 'cancelled', 'expired')
                else:
                    continue
            if delivered:
                self._acknowledge_delivery(tid, lease)

    def _handle_local(self, task, action, args, tid, lease, heartbeat):
        if action == 'local.fs.search.start':
            args = {**args, '_prstudio_search_task': tid}
        oid = 'wp:' + tid
        pairing = heartbeat.pairing
        self.supervisor.create_objective(oid, work_id=str(task.get('job_uuid') or ''), correlation_id=tid)
        mutation_class = self.dispatcher.mutation_class(action)
        op = self.supervisor.plan_operation(oid, 'local', action, args.get('path', ''), args, mutation_class, oid)
        operation_id = op['operation_id']
        self._remember_delivery(tid, lease, operation_id, pairing, int(task.get('attempt_count') or 0))
        # A second process may receive the same durable task after a WordPress
        # requeue. Its lease is useful for delivery, not for repeating the effect.
        while op['status'] in ('leased', 'running') and int(op['lease_expires_at'] or 0) > utc_ts():
            heartbeat.check()
            if self._stop.wait(.25):
                return
            op = self.supervisor.get_operation(operation_id)
        if op['status'] in ('completed', 'failed', 'blocked', 'cancelled') or op['do_not_replay']:
            heartbeat.check()
            if self._publish_local(op, tid, lease, pairing):
                self._acknowledge_delivery(tid, lease)
            return

        heartbeat.check()
        try:
            claim = self.supervisor.claim(operation_id, 'wordpress-outbound', 60)
        except LeaseError as exc:
            LOG.info('WordPress task %s local claim unavailable (%s)', tid, type(exc).__name__)
            return
        token, fence = claim['lease_token'], claim['fence_version']
        mutation_started = False
        read_only = mutation_class == 'read_only'
        process_start = action == 'local.process.start'
        workflow_plan = action == 'workflow.plan'
        registry_effect = action in REGISTRY_EFFECT_ACTIONS
        try:
            self.supervisor.mark_running(operation_id, token, fence)
            renewal = LeaseHeartbeat(
                self.supervisor.db, 'operation', operation_id=operation_id, lease_token=token,
                fence_version=fence, interval_seconds=self.heartbeat_interval_seconds,
            ).start()
            try:
                heartbeat.check()
                if pairing_identity(self.wp.creds() or {}) != pairing:
                    raise RuntimeError('wordpress_pairing_changed')
                procedure = action in PROCEDURE_ACTIONS and args.get('verified_procedure') is True
                if procedure:
                    self._validate_reusable_procedure(action, args)
                if not read_only:
                    self.supervisor.begin_mutation(operation_id, token, fence, {'source': 'wordpress-outbound', 'task_uuid': tid})
                    mutation_started = True
                if procedure and action in ('workflow.execute', 'workflow.resume'):
                    result = self.dispatcher.workflow_executor.execute(
                        args['workflow_id'], args.get('arguments'), args.get('objective_id'), allowed_opcodes=PROCEDURE_READS,
                    )
                elif action == 'local.fs.read':
                    # The WordPress MCP wrapper has its own JSON budget. Keep
                    # the native byte cursor, even for heavily JSON-escaped text.
                    ceiling = 32768 if args.get('encoding') == 'base64' else 24576
                    requested = int(args.get('max_bytes', args.get('limit', 1024 * 1024)))
                    result = self.dispatcher.execute(action, {**args, 'max_bytes': min(requested, ceiling)})
                elif action == 'local.process.read':
                    # Invalid UTF-8 can occupy three bytes per replacement character.
                    # Keep the observed text under both WordPress scalar budgets.
                    limit = min(int(args.get('limit', 1024 * 1024)), 16384)
                    result = self.dispatcher.execute(action, {**args, 'limit': limit})
                    result['next_arguments'] = {'process_id': args['process_id'], 'stream': result['stream'],
                                                'offset': result['next_offset'], 'limit': max(1, limit)}
                elif action == 'local.archive.inspect':
                    result = self._archive_read_page(args)
                else:
                    result = self.dispatcher.execute(action, args)
                if process_start:
                    result, readback = self._process_start_readback(result)
                    if not result:
                        raise RuntimeError('local_process_start_readback_mismatch')
                if browser_execution_rejected(result) or browser_execution_incomplete(result):
                    raise RuntimeError('local_dispatcher_result_not_successful')
                if action == 'local.playwright.observe':
                    result = self._deliver_observation_image(result, tid, lease, pairing)
                if action in BROWSER_LIFECYCLE_ACTIONS:
                    readback = self.dispatcher.browser.standalone_lifecycle_readback(action.rsplit('.', 1)[1], args, result)
                elif registry_effect:
                    readback = self._registry_effect_readback(action, args, result)
                elif workflow_plan:
                    readback = self._workflow_plan_readback(args, result)
                elif not process_start:
                    readback = self._write_readback(action, args)
            finally:
                renewal.stop()
            task_bound = registry_effect or process_start or workflow_plan or action in BROWSER_LIFECYCLE_ACTIONS
            verified = read_only or bool(readback and (task_bound or readback['expected_sha256'] == readback['observed_sha256']))
            effect = None if read_only else self._effect_receipt(
                {**op, 'fence_version': fence}, 'confirmed' if verified else 'reported', readback,
                task_id=tid if task_bound else None,
            )
            self.supervisor.complete(
                operation_id, token, fence, result, verified=verified,
                extra_receipt=(EFFECT_RECEIPT_KIND, effect) if effect is not None else None,
            )
        except Exception as exc:
            if mutation_started:
                self.supervisor.mutation_uncertain(operation_id, token, fence, 'wordpress_dispatch_uncertain:' + type(exc).__name__)
            else:
                self.supervisor.fail(operation_id, token, fence, {
                    'code': 'local_execution_failed', 'message': str(exc),
                    'type': type(exc).__name__, 'mutation_effect': 'none',
                })
        # Deliver only after the local transaction is durable. A failed POST or
        # expired WordPress lease must leave the local receipt available.
        heartbeat.check()
        if self._publish_local(self.supervisor.get_operation(operation_id), tid, lease, pairing):
            self._acknowledge_delivery(tid, lease)
