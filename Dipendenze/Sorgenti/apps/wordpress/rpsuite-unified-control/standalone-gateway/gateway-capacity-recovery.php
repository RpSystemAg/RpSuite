<?php
/**
 * RpSuite gateway capacity recovery, strictly bounded to the caller's
 * undispatched work. Never deletes backups, receipts or executed mutations.
 */
declare(strict_types=1);
const RPSG_CAPACITY_UNDISPATCHED_MIN_AGE_SECONDS = 900;
function rpsg_capacity_eligible(array $state, array $job, string $client, int $now): bool {
    if ($client === '' || !hash_equals((string)($job['principal_hash'] ?? ''), hash('sha256', $client))) return false;
    if (!in_array((string)($job['status'] ?? ''), ['queued','waiting'], true)) return false;
    // Archiving an unrecognizable receipt or mismatched job identity is not
    // safe recovery; do not mutate incomplete/legacy records.
    $jobId=$job['job_id'] ?? null;
    if (!is_string($jobId) || preg_match('/^job_[a-f0-9]{24}$/D',$jobId)!==1
        || !isset($state['jobs'][$jobId]) || !is_array($state['jobs'][$jobId])
        || $state['jobs'][$jobId]['job_id']!==$jobId) return false;
    foreach(['fingerprint','plan_hash'] as $field) {
        if (!is_string($job[$field]??null) ||
            preg_match('/^[a-f0-9]{64}$/D',$job[$field])!==1) return false;
    }
    // A missing counter is not proof that the job was never dispatched:
    // legacy or partially written records must fail closed.
    if (!array_key_exists('site_calls',$job) || !array_key_exists('dispatch_count',$job)) return false;
    if (!is_int($job['site_calls']) || !is_int($job['dispatch_count'])) return false;
    if ($job['site_calls'] !== 0 || $job['dispatch_count'] !== 0) return false;
    if (!array_key_exists('result',$job) || $job['result'] !== null) return false;
    if (!array_key_exists('next_action',$job) || $job['next_action'] !== null) return false;
    if (!array_key_exists('error',$job) || $job['error'] !== null) return false;
    $created=(int)($job['created_at'] ?? 0);$updated=(int)($job['updated_at'] ?? 0);
    if ($created < 1 || $updated < 1
        || $created > $now-RPSG_CAPACITY_UNDISPATCHED_MIN_AGE_SECONDS
        || $updated > $now-RPSG_CAPACITY_UNDISPATCHED_MIN_AGE_SECONDS) return false;
    $kind=(string)($job['effect'] ?? '');
    if (!in_array($kind,['write','read'],true)) return false;
    $effectId=(string)($job['effect_id'] ?? '');
    if ($kind==='write' && $effectId==='') return false;
    if ($effectId !== '') {
        $effect=$state['effects'][$effectId] ?? null;
        if (!is_array($effect)
            || ($effect['state'] ?? null)!=='PREPARED'
            || ($effect['job_id'] ?? null)!==($job['job_id'] ?? null)
            || ($effect['effect_id'] ?? null)!==$effectId) return false;
    }
    foreach ((array)($state['leases'] ?? []) as $lease) {
        if (is_array($lease) && (string)($lease['job_id'] ?? '') === (string)($job['job_id'] ?? '')) return false;
    }
    foreach ((array)($state['resource_locks'] ?? []) as $lock) {
        if (is_array($lock) && (string)($lock['job_id'] ?? '') === (string)($job['job_id'] ?? '')) return false;
    }
    return true;
}
/**
 * An admitted waiting/queued continuation holds durable state, not an executing
 * thread. Count it in a separately bounded backlog, never in the worker slot
 * limit. A running/verifying job remains an executing job even if a heartbeat
 * expires: effect completion is uncertain and must be reconciled, not guessed.
 */
function rpsg_capacity_is_in_execution_slot(array $job): bool {
    return in_array((string)($job['status'] ?? ''), ['accepted','planning','running','verifying'], true);
}
/**
 * Detect only mathematically self-referential gateway continuations.
 * A prstudio_job pointed at this *same gateway* job cannot represent an
 * external WordPress work handle and can never make forward progress.
 * Quarantine old dispatched loops as UNKNOWN: do not claim success, do not
 * retry, do not erase immutable receipts or require cancelling remote effects.
 */
function rpsg_capacity_reconcile_self_loops(array $state, int $now): array {
    foreach ((array)($state['jobs'] ?? []) as $id=>$job) {
        if (!is_array($job) || !is_string($id) ||
            preg_match('/^job_[a-f0-9]{24}$/D',$id)!==1 ||
            (string)($job['job_id']??'')!==$id ||
            !in_array((string)($job['status']??''),['waiting','queued'],true)) continue;
        $next=is_array($job['next_action']??null)?$job['next_action']:[];
        $args=is_array($next['arguments']??null)?$next['arguments']:[];
        if (($next['tool']??'')!=='prstudio_job' ||
            !isset($args['job_id']) || !is_string($args['job_id']) ||
            !hash_equals($id,$args['job_id'])) continue;
        // Never classify an undispatched intention or an actively leased job.
        $dispatched=is_int($job['site_calls']??null)&&$job['site_calls']>0;
        $dispatched=$dispatched||(is_int($job['dispatch_count']??null)&&$job['dispatch_count']>0);
        if(!$dispatched)continue;
        $created=(int)($job['created_at']??0);
        $updated=(int)($job['updated_at']??0);
        if($created<=0||$updated<=0||$created>$now-300||$updated>$now-60)continue;
        if(rpsg_capacity_has_live_lock($state,$id,$now))continue;
        $job['status']='execution_result_unverified';
        $job['next_action']=null;
        $job['not_before']=0;
        $job['poll_after_ms']=0;
        $job['updated_at']=$now;
        $job['error']=[
            'code'=>'gateway_self_referential_continuation',
            'readback_required_before_retry'=>true,
            'do_not_repeat_mutation'=>true,
            'previous_result_not_final'=>true
        ];
        $state['jobs'][$id]=$job;
        $effectId=(string)($job['effect_id']??'');
        if($effectId!=='' && is_array($state['effects'][$effectId]??null)){
            $state['effects'][$effectId]['state']='UNKNOWN';
            $state['effects'][$effectId]['reason']='self_referential_gateway_continuation';
            $state['effects'][$effectId]['updated_at']=$now;
        }
    }
    return $state;
}
function rpsg_capacity_has_live_lock(array $state, string $jobId, int $now): bool {
    foreach (['leases','resource_locks'] as $bucket) {
        foreach ((array)($state[$bucket] ?? []) as $row) {
            if (!is_array($row) || (string)($row['job_id'] ?? '') !== $jobId) continue;
            if ((int)($row['expires_at'] ?? $row['until'] ?? 0) > $now) return true;
        }
    }
    return false;
}
/**
 * Diagnostic data is scoped exclusively to the authenticated principal.
 * Never expose objectives, command arguments, targets, tokens or credentials.
 */
function rpsg_capacity_report(array $state, string $client, ?int $at=null): array {
    $now=$at ?? time();$active=0;$terminal=0;$owned=[];$ownedActive=0;
    $slotJobs=0;$ownedSlotJobs=0;$backlog=0;$ownedBacklog=0;$parked=0;
    $details=[];$principal=$client!==''?hash('sha256',$client):'';
    foreach ((array)($state['jobs'] ?? []) as $id=>$job) {
        if (!is_array($job)) continue;
        $status=(string)($job['status'] ?? '');
        if (in_array($status,['completed','failed','cancelled','dead_letter','execution_result_unverified'],true)) {
            $terminal++;continue;
        }
        $active++;$backlog++;
        $mine=$principal!=='' && hash_equals((string)($job['principal_hash']??''),$principal);
        if($mine){$ownedActive++;$ownedBacklog++;}
        $slot=rpsg_capacity_is_in_execution_slot($job);
        if($slot){$slotJobs++;if($mine)$ownedSlotJobs++;}
        else{$parked++;}
        if(!$mine)continue;
        $eligible=rpsg_capacity_eligible($state,$job,$client,$now);
        if($eligible)$owned[]=(string)$id;
        // Bounded, sanitized, per-owner lifecycle evidence only.
        if(count($details)<64){
            $created=(int)($job['created_at']??0);
            $updated=(int)($job['updated_at']??0);
            $action=is_array($job['next_action']??null)?$job['next_action']:[];
            $arguments=is_array($action['arguments']??null)?$action['arguments']:[];
            $selfPoll=($action['tool']??'')==='prstudio_job'
                && isset($arguments['job_id']) && hash_equals((string)$id,(string)$arguments['job_id']);
            $details[]=[
                'job_id'=>(string)$id,
                'status'=>$status,
                'effect'=>($job['effect']??'write')==='read'?'read':'write',
                'created_age_seconds'=>$created>0?max(0,$now-$created):null,
                'idle_seconds'=>$updated>0?max(0,$now-$updated):null,
                'site_calls'=>is_int($job['site_calls']??null)?$job['site_calls']:null,
                'dispatch_count'=>is_int($job['dispatch_count']??null)?$job['dispatch_count']:null,
                'live_lock'=>rpsg_capacity_has_live_lock($state,(string)$id,$now),
                'waiting_for_gateway_itself'=>$selfPoll,
                'next_action_tool'=>in_array((string)($action['tool']??''),['prstudio_job','prstudio_command','prstudio_recover'],true)
                   ?$action['tool']:'other_or_none',
                'eligible_safe_undispatched_cancel'=>$eligible,
                'execution_slot_occupied'=>$slot,
                'readback_required'=>(int)($job['site_calls']??0)>0||(int)($job['dispatch_count']??0)>0
            ];
        }
    }
    sort($owned,SORT_STRING);
    usort($details,static fn($a,$b)=>($b['created_age_seconds']??0)<=>($a['created_age_seconds']??0));
    $bytes=strlen((string)json_encode($state,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    $maxBacklog=128;$maxOwnedBacklog=48;
    return [
       'total_jobs'=>count((array)($state['jobs'] ?? [])),
       'active_jobs'=>$active,'terminal_jobs'=>$terminal,
       'owned_active_jobs'=>$ownedActive,
       'execution_slot_jobs'=>$slotJobs,'owned_execution_slot_jobs'=>$ownedSlotJobs,
       'parked_queue_jobs'=>$parked,
       'backlog_jobs'=>$backlog,'owned_backlog_jobs'=>$ownedBacklog,
       'max_active_jobs'=>16,'max_owned_active_jobs'=>12,
       'max_backlog_jobs'=>$maxBacklog,'max_owned_backlog_jobs'=>$maxOwnedBacklog,
       'max_total_jobs'=>256,
       'state_bytes'=>$bytes,'max_state_admission_bytes'=>655360,
       'at_capacity'=>$slotJobs>=16||$ownedSlotJobs>=12||$backlog>=$maxBacklog
           ||$ownedBacklog>=$maxOwnedBacklog||count((array)($state['jobs'] ?? []))>=256
           ||$bytes>=655360,
       'eligible_undispatched_job_ids'=>$owned,
       'owned_job_diagnostics'=>$details,
       'diagnostics_truncated'=>$ownedActive>count($details),
       'requires_explicit_user_authorization'=>count($owned)>0,
       'authorization_prompt'=>count($owned)>0
          ? 'Autorizzi ad annullare esclusivamente i job mai eseguiti e verificati idonei? Non verranno annullate operazioni inviate.'
          : null,
       'safe_to_retry_original_mutation_automatically'=>false,
       'unknown_or_dispatched_work_never_cancelled'=>true,
    ];
}
function rpsg_capacity_repair_state(array &$state, string $client, array $ids, int $now): array {
    if ($client === '' || count($ids)<1 || count($ids)>8 || count(array_unique($ids))!==count($ids)) {
        return ['ok'=>false,'code'=>'capacity_repair_scope_invalid','cancelled'=>[]];
    }
    foreach ($ids as $id) {
        if (!is_string($id) || preg_match('/^job_[a-f0-9]{24}$/D',$id)!==1 ||
            !is_array($state['jobs'][$id] ?? null) ||
            !rpsg_capacity_eligible($state,$state['jobs'][$id],$client,$now)) {
            return ['ok'=>false,'code'=>'capacity_repair_target_not_safe','cancelled'=>[]];
        }
    }
    // Complete validation of the entire requested set before mutation.
    foreach ($ids as $id) {
        $job=$state['jobs'][$id];
        $job['status']='cancelled';$job['updated_at']=$now;$job['not_before']=0;
        $job['next_action']=null;$job['poll_after_ms']=0;
        $job['error']=['class'=>'authorized_stale_undispatched_cancel','retry_requires_new_request_id'=>true];
        $job['result']=['ok'=>false,'status'=>'cancelled','verified'=>false,
            'effect'=>['requested'=>(($job['effect']??'write')==='read'?'read':'mutation'),
                'executed'=>false,'mutated'=>false,'committed'=>false]];
        $effectId=(string)($job['effect_id']??'');
        if($effectId!=='' && is_array($state['effects'][$effectId]??null)) unset($state['effects'][$effectId]);
        $state['jobs'][$id]=$job;
    }
    return ['ok'=>true,'code'=>'capacity_recovered_undispatched_only','cancelled'=>$ids,
        'effect'=>['executed'=>false,'mutated'=>false,'committed'=>false],
        'retry_requires_new_request_id'=>true];
}
function rpsg_capacity_repair(string $client, array $options): array {
    if (($options['user_authorized']??null)!==true) {
        return ['ok'=>false,'status'=>'authorization_required','terminal'=>true,
            'error'=>['code'=>'capacity_repair_explicit_consent_required'],
            'effect'=>['executed'=>false,'mutated'=>false,'committed'=>false]];
    }
    $ids=$options['job_ids']??null;
    if (!is_array($ids)) return ['ok'=>false,'error'=>['code'=>'capacity_repair_scope_invalid'],'terminal'=>true];
    $now=time();
    $result=rpsg_with_state(static function(array &$state) use($client,$ids,$now): array {
        return rpsg_capacity_repair_state($state,$client,$ids,$now);
    },true);
    if (!is_array($result)) return ['ok'=>false,'error'=>['code'=>'capacity_repair_storage_failed'],
        'terminal'=>true,'do_not_repeat_mutation'=>true,'readback_required_before_retry'=>true];
    if (!$result['ok']) return ['ok'=>false,'status'=>'blocked','terminal'=>true,
        'error'=>['code'=>$result['code']],'effect'=>['executed'=>false,'mutated'=>false,'committed'=>false]];
    $report=rpsg_capacity_report(rpsg_state(),$client);
    return ['ok'=>true,'status'=>'completed','terminal'=>true,'effect'=>['executed'=>true,'mutated'=>true,'committed'=>true],
        'cancelled_unexecuted_jobs'=>$result['cancelled'],'capacity'=>$report,
        'next_action'=>null,
        'operator_instruction'=>'Confermare la cancellazione osservata, poi ripresentare esplicitamente il comando originale con un NUOVO request_id e idempotency_key. Non ripetere operazioni dal risultato incerto.'];
}
