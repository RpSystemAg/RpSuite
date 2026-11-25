<?php

if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/** Bounded site/queue watchdog. It reports; repair is explicit and fail-safe. */
final class PRSTUDIO_UC_Site_Sentinel {
	public const VERSION='2.0.0';
	private const STATE='site-sentinel';
	private const EXECUTION_HEARTBEAT='prstudio_uc_execution_heartbeat';
	private const HEARTBEAT_TTL=600;
	private const MAINTENANCE_COMPLETION='prstudio_uc_maintenance_completion';

	/**
	 * Activity recorded by ordinary WordPress scheduling and explicit runs.
	 * No dedicated continuously-running external service is required.
	 */
	public static function record_execution_heartbeat( string $lane ): void {
		if(!function_exists('set_transient'))return;
		set_transient(self::EXECUTION_HEARTBEAT,array('lane'=>sanitize_key($lane),'gmt'=>gmdate('c'),'timestamp'=>time()),self::HEARTBEAT_TTL);
		if(function_exists('delete_option'))delete_option(self::EXECUTION_HEARTBEAT);
	}

	public static function record_maintenance_completion( string $lane ): void {
		self::record_execution_heartbeat($lane);
		if(function_exists('update_option')) {
			update_option(self::MAINTENANCE_COMPLETION,array('lane'=>sanitize_key($lane),'timestamp'=>time()),false);
		}
	}

	private static function scheduled_execution( array $scheduler, int $now ): array {
		if(empty($scheduler['scheduled'])) return array('state'=>'unscheduled','age_seconds'=>null);
		$last=function_exists('get_option')?get_option(self::MAINTENANCE_COMPLETION,array()):array();
		$timestamp=is_array($last) && ($last['lane']??null)===($scheduler['mode']??'unknown')?(int)($last['timestamp']??0):0;
		$age=$timestamp>0 && $timestamp<=$now?$now-$timestamp:null;
		$next=empty($scheduler['next_gmt'])?false:strtotime((string)$scheduler['next_gmt']);
		$interval=max(1,(int)($scheduler['maintenance_interval_seconds']??HOUR_IN_SECONDS));
		if(($age!==null && $age>2*$interval) || ($next!==false && $now-$next>self::HEARTBEAT_TTL)) {
			return array('state'=>'overdue','age_seconds'=>$age);
		}
		return array('state'=>$age===null?'awaiting_evidence':'within_cadence','age_seconds'=>$age);
	}

	public static function status(): array {
		$execution=function_exists('get_transient')?get_transient(self::EXECUTION_HEARTBEAT):array();
		$execution=is_array($execution)?$execution:array();
		$exec_ts=(int)($execution['timestamp']??0);
		$scheduler=class_exists('PRSTUDIO_UC_Agency_Runtime')?PRSTUDIO_UC_Agency_Runtime::scheduler_state():array('mode'=>'unknown','scheduled'=>false,'next_gmt'=>'');
		$now=time();
		$maintenance=self::scheduled_execution($scheduler,$now);
		return array(
			'version'=>self::VERSION,
			'execution_fresh'=>$exec_ts>0 && $exec_ts<=$now && $exec_ts>$now-300,
			'execution_heartbeat'=>$execution,
			'execution_lane'=>(string)($execution['lane']??''),
			'execution_age_seconds'=>$exec_ts>0 && $exec_ts<=$now?$now-$exec_ts:null,
			'scheduler_execution_state'=>$maintenance['state'],
			'scheduler_execution_age_seconds'=>$maintenance['age_seconds'],
			'scheduler_mode'=>(string)($scheduler['mode']??'unknown'),
			'cron_scheduled'=>(bool)($scheduler['scheduled']??false),
			'cron_next_gmt'=>(string)($scheduler['next_gmt']??''),
			'external_components'=>array('rp-suite-bridge'=>self::bridge_dependency_status()),
		);
	}

	private static function bridge_dependency_status(): array {
		$schema = function_exists( 'get_option' ) ? get_option( 'rp_suite_schema', null ) : null;
		$installed = null !== $schema;
		$version = '';
		$bridge_dir = defined( 'WP_PLUGIN_DIR' ) ? rtrim( (string) WP_PLUGIN_DIR, '/\\' ) . '/rp-suite-bridge' : '';
		if ( '' !== $bridge_dir && is_dir( $bridge_dir ) ) {
			$installed = true;
			$candidates = array( $bridge_dir . '/rp-suite-bridge.php', $bridge_dir . '/bridge.php' );
			foreach ( array_slice( (array) glob( $bridge_dir . '/*.php' ), 0, 16 ) as $candidate ) { $candidates[] = $candidate; }
			foreach ( array_values( array_unique( $candidates ) ) as $candidate ) {
				if ( ! is_file( $candidate ) ) { continue; }
				$head = (string) @file_get_contents( $candidate, false, null, 0, 8192 );
				if ( preg_match( '/^[ \t\/*#@]*Version:\s*([^\r\n]+)/mi', $head, $m ) ) { $version = trim( (string) $m[1] ); break; }
			}
		}
		$schema_num = is_numeric( $schema ) ? (int) $schema : 0;
		$schema_ok = $schema_num >= 6;
		$version_ok = '' !== $version ? version_compare( $version, '0.9.7', '>=' ) : null;
		$ok = $installed ? ( $schema_ok && false !== $version_ok ) : null;
		$note = '';
		if ( $installed && ! $schema_ok ) { $note = 'Bridge detected below required schema 6; update to the site bridge migration that aligns name_search/ean_search/sku_search indexes.'; }
		elseif ( $installed && false === $version_ok ) { $note = 'Bridge detected below required version 0.9.7.'; }
		elseif ( $installed && null === $version_ok ) { $note = 'Bridge schema is aligned, but plugin version could not be read from the installed bridge header.'; }
		return array(
			'component'=>'rp-suite-bridge',
			'detected'=>$installed,
			'required_version'=>'0.9.7',
			'version'=>$version,
			'version_verified'=>null !== $version_ok,
			'required_schema'=>6,
			'schema'=>$schema_num,
			'ok'=>$ok,
			'note'=>$note,
		);
	}

	private static function finding( string $code, string $severity, string $message, array $details = array() ): array {
		return array('code'=>sanitize_key($code),'severity'=>in_array($severity,array('info','warning','critical'),true)?$severity:'warning','message'=>$message,'details'=>$details);
	}

	private static function finding_map( array $findings ): array {
		$map=array();
		foreach($findings as $finding){
			if(!is_array($finding)||empty($finding['code'])){continue;}
			$map[(string)$finding['code']]=$finding;
		}
		ksort($map,SORT_STRING);
		return $map;
	}

	/** Signature intentionally excludes timestamps and volatile detail payloads. */
	private static function signature( array $findings ): string {
		$stable=array();
		foreach(self::finding_map($findings) as $code=>$finding){$stable[]=array('code'=>$code,'severity'=>(string)($finding['severity']??'warning'));}
		$json=function_exists('wp_json_encode')?wp_json_encode($stable):json_encode($stable);
		return hash('sha256',(string)$json);
	}

	public static function scan( array $args = array() ): array {
		$scope=array_values(array_unique(array_map('sanitize_key',(array)($args['scope']??array('health','queue','content')))));$findings=array();$recovery=array();
		if(in_array('health',$scope,true)){
			if(!PRSTUDIO_UC_Store::schema_ready())$findings[]=self::finding('schema_not_ready','critical','Durable schema v4 is not ready.',array('expected'=>PRSTUDIO_UC_Store::schema_version()));
			$bridge=self::bridge_dependency_status();
			if(!empty($bridge['detected'])&&false===$bridge['ok'])$findings[]=self::finding('rp_suite_bridge_schema_stale','warning','RP Suite Bridge is below the required schema for the aligned deployment.',$bridge);
			$activity=self::status();
			if('overdue'===$activity['scheduler_execution_state']) {
				$findings[]=self::finding('recurring_execution_delayed','warning','Scheduled maintenance exceeded its execution window.',$activity);
			}
		}
		if(in_array('queue',$scope,true)&&PRSTUDIO_UC_Store::schema_ready()){
			$stats=PRSTUDIO_UC_Store::queue_stats();$running=(int)($stats['states']['RUNNING']??0);$dead=(int)($stats['dead_letters']??0);
			if($dead>0)$findings[]=self::finding('dead_letters_present','warning','One or more mission jobs require operator review.',array('count'=>$dead));
			// A device that heartbeats is not a device that is consuming work. Those
			// are separate paths, and when only the second broke the watchdog kept
			// reporting healthy while every browser task sat unclaimed. Queued with
			// attempt_count still zero is the exact signature of a dispatcher that
			// never picked the task up, as opposed to one that tried and failed.
			$browser_queue=is_array($stats['browser_tasks']??null)?$stats['browser_tasks']:array();
			$claimable=(int)($browser_queue['claimable_undispatched']??$browser_queue['undispatched']??0);
			$orphaned=(int)($browser_queue['orphaned_undispatched']??0);
			$consumer_fresh=!empty($browser_queue['consumer_fresh']);
			$devices_online=0;
			foreach(PRSTUDIO_UC_Store::list_devices() as $device){
				if('revoked'===(string)($device['status']??''))continue;
				$seen=strtotime((string)($device['last_seen_gmt']??''));
				if($seen>0&&(time()-$seen)<120)$devices_online++;
			}
			if($claimable>0){
				$findings[]=self::finding(
					'browser_dispatcher_not_consuming',
					($devices_online>0&&!$consumer_fresh)?'critical':'warning',
					$devices_online>0&&!$consumer_fresh
						?'Claimable Browser tasks are aging while an online Agent has no recent consumption evidence.'
						:'Claimable Browser tasks are aging; inspect consumer/device availability before changing queue state.',
					array('claimable_undispatched'=>$claimable,'devices_online'=>$devices_online,'consumer_fresh'=>$consumer_fresh,'last_consumed_gmt'=>(string)($browser_queue['last_consumed_gmt']??''),'threshold_seconds'=>(int)($browser_queue['undispatched_threshold_seconds']??120),'oldest_claimable_undispatched_gmt'=>(string)($browser_queue['oldest_claimable_undispatched_gmt']??''),'remedy'=>'Inspect with browser_status; queue mutation remains an explicit operator action.')
				);
			}
			if($orphaned>0){
				$findings[]=self::finding(
					'browser_orphaned_backlog','warning',
					'Historical Browser tasks are pinned to stale, revoked, or missing devices; this does not by itself prove the current dispatcher is unhealthy.',
					array('orphaned_undispatched'=>$orphaned,'oldest_orphaned_undispatched_gmt'=>(string)($browser_queue['oldest_orphaned_undispatched_gmt']??''),'consumer_fresh'=>$consumer_fresh,'remedy'=>'Review individual tasks/devices. Cancel, requeue, or revoke only with explicit operator intent.')
				);
			}
			if($running>100)$findings[]=self::finding('running_queue_pressure','warning','Unusually high number of running jobs.',array('count'=>$running));
			if(!empty($args['repair'])){$recovery=array('jobs'=>PRSTUDIO_UC_Store::recover_stale_jobs(300),'tasks'=>PRSTUDIO_UC_Store::recover_stale_tasks());if(class_exists('PRSTUDIO_UC_Artifacts')){$recovery['expired_artifacts']=PRSTUDIO_UC_Artifacts::cleanup();}}
		}
		if(in_array('content',$scope,true)&&function_exists('get_posts')){
			$limit=PRSTUDIO_UC_Performance_Budget::page_size($args['limit']??null,25);$pending=get_posts(array('post_status'=>array('future','pending'),'post_type'=>'any','numberposts'=>$limit,'fields'=>'ids','suppress_filters'=>false));
			if(count((array)$pending)>=$limit)$findings[]=self::finding('content_review_backlog','info','Content review/scheduling backlog reached the bounded scan limit.',array('limit'=>$limit));
		}
		$now=gmdate('c');$severity=array_count_values(array_map(static fn($row)=>(string)$row['severity'],$findings));
		$stored=class_exists('PRSTUDIO_UC_Agency_State')?PRSTUDIO_UC_Agency_State::read(self::STATE,array()):array();
		$previous_current=is_array($stored['current']??null)?$stored['current']:(isset($stored['findings'])?$stored:array());
		$previous_findings=self::finding_map((array)($previous_current['findings']??array()));$current_findings=self::finding_map($findings);
		$new_findings=array();$degraded_findings=array();$resolved_findings=array();$rank=array('info'=>1,'warning'=>2,'critical'=>3);
		foreach($current_findings as $code=>$finding){
			if(!isset($previous_findings[$code])){$new_findings[]=$finding;continue;}
			$before=(string)($previous_findings[$code]['severity']??'warning');$after=(string)($finding['severity']??'warning');
			if(($rank[$after]??2)>($rank[$before]??2)){$degraded_findings[]=array('before'=>$previous_findings[$code],'after'=>$finding);}
		}
		foreach($previous_findings as $code=>$finding){if(!isset($current_findings[$code]))$resolved_findings[]=$finding;}
		$signature=self::signature($findings);$previous_signature=(string)($stored['current_signature']??self::signature((array)($previous_current['findings']??array())));$changed=!hash_equals($previous_signature,$signature);
		$should_alert=!empty($new_findings)||!empty($degraded_findings);
		$result=array('ok'=>empty($severity['critical']),'version'=>self::VERSION,'scope'=>$scope,'findings'=>array_values($current_findings),'counts'=>array('total'=>count($findings),'critical'=>(int)($severity['critical']??0),'warning'=>(int)($severity['warning']??0),'info'=>(int)($severity['info']??0)),'recovery'=>$recovery,'changed'=>$changed,'new_findings'=>$new_findings,'degraded_findings'=>$degraded_findings,'resolved_findings'=>$resolved_findings,'alert_emitted'=>$should_alert&&function_exists('do_action'),'signature'=>$signature,'scanned_gmt'=>$now);
		if(class_exists('PRSTUDIO_UC_Agency_State'))PRSTUDIO_UC_Agency_State::mutate(self::STATE,array(),static function(array &$state)use($result,$signature,$previous_signature,$changed,$now):bool{
			$state=array('version'=>self::VERSION,'current'=>$result,'current_signature'=>$signature,'previous_signature'=>$previous_signature,'last_changed_gmt'=>$changed?$now:(string)($state['last_changed_gmt']??''));return true;
		});
		if($should_alert&&function_exists('do_action'))do_action('prstudio_uc_site_sentinel_alert',$result,$previous_current);
		return $result;
	}

	public static function snapshot(): array { return class_exists('PRSTUDIO_UC_Agency_State')?PRSTUDIO_UC_Agency_State::read(self::STATE,array('version'=>self::VERSION,'current'=>array('findings'=>array()))):array('version'=>self::VERSION,'current'=>array('findings'=>array())); }
}
