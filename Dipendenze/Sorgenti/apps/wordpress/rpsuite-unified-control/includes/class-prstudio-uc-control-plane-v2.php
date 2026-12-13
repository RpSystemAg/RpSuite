<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

final class PRSTUDIO_UC_Control_Plane_V2 {
    public const VERSION = '2.0.0';

    private static function tokens( string $value ): array {
        $value = strtolower( function_exists('remove_accents') ? remove_accents($value) : $value );
        return array_values(array_unique(array_filter(preg_split('/[^a-z0-9_.-]+/u',$value) ?: array(), static fn($v)=>strlen((string)$v)>1)));
    }

    private static function structured_effect( array $args ): string {
        $domain = strtolower(trim((string)($args['domain'] ?? '')));
        $entity = strtolower(trim((string)($args['entity'] ?? '')));
        $operation = strtolower(trim((string)($args['operation'] ?? $args['intent'] ?? '')));
        if ( '' === $operation ) return 'auto';
        $canonical = str_starts_with($operation,'browser.') ? $operation : (('browser' === $domain || str_contains($entity,'browser')) ? 'browser.'.ltrim($operation,'.') : $operation);
        if ( str_starts_with($canonical,'browser.') ) {
            $mutating = array(
                'browser.open','browser.navigate','browser.reload','browser.back','browser.forward',
                'browser.click','browser.right_click','browser.double_click','browser.tap','browser.hover','browser.focus','browser.blur',
                'browser.fill','browser.type','browser.press','browser.select','browser.check','browser.uncheck','browser.scroll','browser.drag','browser.evaluate','browser.upload',
                'browser.dialog.accept','browser.dialog.dismiss','browser.device.emulate','browser.resize','browser.set_viewport_size','browser.viewport.set',
                'browser.tabs.create','browser.tabs.close','browser.tabs.switch','browser.tabs.adopt','browser.geolocation.set','browser.locale.set','browser.timezone.set','browser.offline.set','browser.cdp','browser.keyboard.sequence','browser.pointer.sequence'
            );
            if ( in_array($canonical,$mutating,true) ) return 'write';
            $reads = array(
                'browser.screenshot','browser.page.screenshot','browser.screenshot_element','browser.snapshot','browser.dom.snapshot',
                'browser.accessibility.snapshot','browser.accessibility.scan','browser.extract','browser.find','browser.tabs.list',
                'browser.console.report','browser.network.report','browser.errors.report','browser.vitals','browser.wait','browser.wait_url',
                'browser.pdf','browser.observation','browser.crawl.links','browser.crawl.sitemap','browser.lighthouse','browser.responsive.matrix','browser.service_workers'
            );
            if ( in_array($canonical,$reads,true) ) return 'read';
        }
        // Structured IR is authoritative for common operation verbs. Do not let
        // objective wording such as "verifica dopo la modifica" downgrade an
        // explicit patch/run/update to a read probe, and do not let a generic
        // `run` drift semantically to an unrelated WordPress cron route.
        $op = preg_replace('/[^a-z0-9._-]+/','_',strtolower($operation));
        $op = trim((string)$op,'._-');
        $segments = array_values(array_filter(preg_split('/[._-]+/',$op) ?: array()));
        $classes = array();
        foreach($segments as $segment){
            if ( in_array($segment,array('delete','remove','destroy','drop','purge','truncate'),true) ) $classes['delete']=true;
            if ( in_array($segment,array('run','exec','execute','start','launch','spawn','terminate','kill','stop'),true) ) $classes['execute']=true;
            if ( in_array($segment,array('write','patch','update','create','set','replace','save','install','activate','deactivate','publish','unpublish','configure','assign','attach','detach','restore'),true) ) $classes['write']=true;
            if ( in_array($segment,array('get','list','read','find','search','stat','hash','status','inspect','snapshot','verify','audit','poll','describe','export'),true) ) $classes['read']=true;
        }
        // Any explicit mutation/execute verb wins over a read/status suffix.
        foreach(array('delete','execute','write','read') as $class){if(!empty($classes[$class]))return $class;}
        return 'auto';
    }

    public static function requested_effect( string $objective, array $args = array() ): string {
        $mode = strtolower((string)($args['mode'] ?? ''));
        if ( ! empty($args['read_only']) || in_array($mode,array('read_only','inspect','probe'),true) ) return 'read';
        $structured = self::structured_effect($args);
        if ( 'auto' !== $structured ) return $structured;
        // objective never changes mode/effect; the exact compiled contract governs auto.
        return 'auto';
    }

    public static function compiled_effect( array $compiled ): string {
        // Runtime mutation safety has precedence over site persistence semantics.
        // `site_effect=read` means "does not persistently change the site"; it
        // does NOT mean that a browser/session action is replay-safe.
        if ( ! empty($compiled['read_only']) ) return 'read';
        if ( ! empty($compiled['destructive']) ) return 'delete';
        if ( ! empty($compiled['mutation']) ) return 'write';
        $runtime_effect=strtolower((string)($compiled['runtime_effect']??''));
        if(in_array($runtime_effect,array('write','mutate','mutation','interaction'),true))return 'write';
        $site_effect=strtolower((string)($compiled['site_effect']??''));
        if(in_array($site_effect,array('write','mutate','mutation','unknown'),true))return 'write';
        if('read'===$site_effect)return 'read';
        $text = strtolower(implode(' ',array_map('strval',array_intersect_key($compiled,array_flip(array('intent','tool','capability','operation','kind','handler'))))));
        $t=self::tokens($text);
        if(array_intersect($t,array('delete','remove','destroy','drop','cancella','cancellare','elimina','eliminare','rimuovi','rimuovere')))return'delete';
        if(array_intersect($t,array('update','write','modify','patch','create','install','activate','publish','set','configure','aggiorna','aggiornare','modifica','modificare','crea','creare','installa','installare','attiva','attivare','pubblica','pubblicare','configura','configurare')))return'write';
        if(array_intersect($t,array('execute','run','shell','terminal','esegui','eseguire','avvia','avviare','lancia','lanciare')))return'execute';
        return 'read';
    }

    public static function prepare( string $objective, array $args = array() ): array {
        $span = class_exists('PRSTUDIO_UC_Observability') ? PRSTUDIO_UC_Observability::start('control_plane_v2.discovery',array('gen_ai.operation.name'=>'tool_discovery','mcp.method'=>'tools/call')) : array();
        $effect=self::requested_effect($objective,$args);
        $domain=sanitize_key((string)($args['domain']??''));
        $unified=''!==trim($objective)&&class_exists('PRSTUDIO_UC_Complete_Runtime_Registry')?PRSTUDIO_UC_Complete_Runtime_Registry::search_unified($objective,array('limit'=>30,'per_kind_limit'=>8,'hydrate_limit'=>72)):array();
        $grouped=is_array($unified['grouped']??null)?(array)$unified['grouped']:array();
        $unified_status=class_exists('PRSTUDIO_UC_Complete_Runtime_Registry')?PRSTUDIO_UC_Complete_Runtime_Registry::unified_status():array();
        $roles=(array)($unified_status['role_policy']??array());
        $filter_domain=static function(array $items) use ($domain):array { if(''===$domain)return $items; return array_values(array_filter($items,static fn($row)=>$domain===sanitize_key((string)($row['domain']??'')))); };
        $caps_items=$filter_domain((array)($grouped['capabilities']??array()));
        $workflow_items=$filter_domain((array)($grouped['workflows']??array()));
        $skill_items=$filter_domain((array)($grouped['skills']??array()));
        $caps=array('query'=>$objective,'items'=>array_slice($caps_items,0,8),'count'=>min(8,count($caps_items)),'source'=>'unified-operation-index-v1');
        $workflows=array('query'=>$objective,'items'=>array_slice($workflow_items,0,8),'count'=>min(8,count($workflow_items)),'source'=>'unified-operation-index-v1');
        $skills=array('query'=>$objective,'items'=>array_slice($skill_items,0,8),'count'=>min(8,count($skill_items)),'source'=>'unified-operation-index-v1','role'=>'advisory_how');
        $operation_by_kind=array();
        $execute_kinds=array_values(array_filter(array_map('strval',(array)($roles['execute']??array()))));
        foreach($execute_kinds as $kind){
            $operation_by_kind[$kind]=array();
            foreach($filter_domain((array)($grouped[$kind]??array())) as $row){ if(!is_array($row))continue; $row['kind']=$kind; $operation_by_kind[$kind][]=$row; }
        }
        $operation_items=array();
        for($round=0;$round<3 && count($operation_items)<14;$round++){
            foreach($operation_by_kind as $kind=>$rows){ if(isset($rows[$round]))$operation_items[]=$rows[$round]; if(count($operation_items)>=14)break; }
        }
        $operations=array('query'=>$objective,'items'=>$operation_items,'count'=>count($operation_items),'source'=>'unified-operation-index-v1','role'=>'execute','selection'=>'owner_kind_balanced');
        $availability_items=array();
        $availability_kinds=array_values(array_filter(array_map('strval',(array)($roles['runtime_availability']??array()))));
        foreach($availability_kinds as $kind){
            foreach($filter_domain((array)($grouped[$kind]??array())) as $row){ if(!is_array($row))continue; $row['kind']=$kind; $availability_items[]=$row; }
        }
        usort($availability_items,static fn($a,$b)=>(int)($b['score']??0)<=>(int)($a['score']??0));
        $availability=array('query'=>$objective,'items'=>array_slice($availability_items,0,8),'count'=>min(8,count($availability_items)),'source'=>'unified-operation-index-v1','role'=>'runtime_availability');
        $out=array(
            'version'=>defined('PRSTUDIO_UC_VERSION')?(string)PRSTUDIO_UC_VERSION:'2.0.0','component_version'=>self::VERSION,'requested_effect'=>$effect,
            'retrieval'=>array('mode'=>'canonical_resident_registry','resolver'=>'unified-operation-index-v1','semantic_searches'=>(''!==trim($objective)?1:0),'legacy_parallel_registry_searches'=>false,'external_api_key_required'=>false,'model_side_discovery_required'=>true,'authority_index_hash'=>(string)($unified['index_hash']??''),'exact_matches'=>(int)($unified['exact_matches']??0),'inventory_counts'=>(array)($unified_status['counts']??array()),'role_policy'=>$roles),
            'candidates'=>array('operations'=>$operations,'capabilities'=>$caps,'workflows'=>$workflows,'skills'=>$skills,'runtime_availability'=>$availability),
            'policy'=>array('independent_admission'=>true,'read_to_write_escalation'=>'deny','toolhive_admission_pattern'=>true,'cedar_for_agents_pattern'=>true),
            'durability'=>array('job_engine'=>class_exists('PRSTUDIO_UC_Job_Engine'),'idempotency'=>class_exists('PRSTUDIO_UC_Idempotency'),'continuity_server_side'=>true),
            'installation'=>array('extra_user_setup'=>false,'api_key_required'=>false,'plus_compatible_surface'=>'four public control tools; prstudio_command is the sole operational entrypoint'),
        );
        if($span && class_exists('PRSTUDIO_UC_Observability'))PRSTUDIO_UC_Observability::finish($span,'ok',array('candidate_operations'=>(int)($operations['count']??0),'candidate_capabilities'=>(int)($caps['count']??0),'candidate_workflows'=>(int)($workflows['count']??0),'candidate_skills'=>(int)($skills['count']??0),'candidate_runtime_availability'=>(int)($availability['count']??0),'requested_effect'=>$effect));
        return $out;
    }

    public static function admit( string $requested_effect, array $compiled ): array {
        $proposed=self::compiled_effect($compiled);$allowed=true;$reason='allowed';
        if('read'===$requested_effect && 'read'!==$proposed){$allowed=false;$reason='read_only_intent_cannot_escalate_to_mutation';}
        $route_json=strtolower((string)wp_json_encode($compiled));
        if('delete'===$proposed && (str_contains($route_json,'public_html root') || preg_match('/"(?:path|target)"\s*:\s*"[^"]*public_html\/?"/',$route_json))){$allowed=false;$reason='protected_root_delete_denied';}
        if(class_exists('PRSTUDIO_UC_Observability'))PRSTUDIO_UC_Observability::metric('control_plane_policy_decision', $allowed?1.0:0.0, array('requested_effect'=>$requested_effect,'proposed_effect'=>$proposed,'decision'=>$allowed?'allow':'deny','reason'=>$reason));
        return array('allowed'=>$allowed,'decision'=>$allowed?'allow':'deny','reason'=>$reason,'requested_effect'=>$requested_effect,'proposed_effect'=>$proposed);
    }
}
