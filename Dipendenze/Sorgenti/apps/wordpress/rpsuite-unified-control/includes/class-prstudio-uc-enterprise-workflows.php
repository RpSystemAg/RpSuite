<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * Canonical Enterprise Workflow gateway backed by a bounded derived runtime store.
 *
 * The ten Wave JSON documents remain the source of truth. Packaging derives a
 * compact search index plus <=100-workflow shards. Production requests therefore
 * never json_decode() the ~89 MB Wave 9 source document just to search or describe
 * one workflow.
 */
final class PRSTUDIO_UC_Enterprise_Workflows {
    public const VERSION = '2.0.0';
    public const REFERENCE_DATE = '2026-08-30';
    public const RUNTIME_STORE_VERSION = '2.0.0';
    private static ?array $index_cache = null;
    private static ?array $lookup_cache = null;
    private static ?array $opcode_cache = null;
    private static array $shard_cache = array();
    private static $design_profile_cache = false;

    private static function base_dir(): string {
        return defined( 'PRSTUDIO_UC_DIR' ) ? PRSTUDIO_UC_DIR : dirname( __DIR__ ) . '/';
    }

    private static function runtime_dir(): string {
        return self::base_dir() . 'runtime/workflows/';
    }

    private static function load_json_file( string $path ): ?array {
        $raw = false;
        if ( is_readable( $path ) ) {
            $raw = file_get_contents( $path );
        } elseif ( is_readable( $path . '.gz' ) && function_exists( 'gzdecode' ) ) {
            $compressed = file_get_contents( $path . '.gz' );
            if ( false !== $compressed ) { $raw = gzdecode( $compressed ); }
        }
        if ( false === $raw ) { return null; }
        $decoded = json_decode( $raw, true );
        return is_array( $decoded ) ? $decoded : null;
    }

    private static function index(): array {
        if ( is_array( self::$index_cache ) ) { return self::$index_cache; }
        $index = self::load_json_file( self::runtime_dir() . 'metadata.json' );
        if ( ! is_array( $index ) ) {
            self::$index_cache = array(
                'schema_version'=>self::RUNTIME_STORE_VERSION,
                'runtime_store_version'=>self::RUNTIME_STORE_VERSION,
                'reference_date'=>self::REFERENCE_DATE,
                'workflow_count'=>0,'phase_count'=>0,'waves'=>array(),'domains'=>array(),
                'registry_hash'=>'','store_error'=>'runtime_store_unavailable',
            );
            return self::$index_cache;
        }
        self::$index_cache = $index;
        return self::$index_cache;
    }

    private static function catalog_rows(): Generator {
        $path = self::runtime_dir() . 'catalog.jsonl.gz';
        $file = is_readable($path) ? gzopen($path, 'rb') : false;
        if (!$file) { throw new RuntimeException('workflow_catalog_unavailable'); }
        try {
            while (false !== ($line = gzgets($file, 32768))) {
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($row) || empty($row['id'])) { throw new RuntimeException('workflow_catalog_row_invalid'); }
                yield $row['id'] => $row;
            }
        } finally {
            gzclose($file);
        }
    }

    private static function shard( string $name ): array {
        $name = basename( $name );
        if ( isset( self::$shard_cache[ $name ] ) ) { return self::$shard_cache[ $name ]; }
        $doc = self::load_json_file( self::runtime_dir() . 'shards/' . $name );
        $items = is_array( $doc['items'] ?? null ) ? $doc['items'] : array();
        // Bound resident memory: keep only the two most recently used shards.
        if ( count( self::$shard_cache ) >= 2 ) { array_shift( self::$shard_cache ); }
        self::$shard_cache[ $name ] = $items;
        return $items;
    }

    public static function reset_for_test(): void {
        self::$index_cache = null;
        self::$lookup_cache = null;
        self::$opcode_cache = null;
        self::$shard_cache = array();
        self::$design_profile_cache = false;
    }

    private static function design_profile(): ?array {
        if ( false !== self::$design_profile_cache ) { return is_array( self::$design_profile_cache ) ? self::$design_profile_cache : null; }
        $profile = self::load_json_file( self::base_dir() . 'contract/design-intelligence-profile-v1.json' );
        self::$design_profile_cache = is_array( $profile ) && ! empty( $profile['id'] ) ? $profile : null;
        return is_array( self::$design_profile_cache ) ? self::$design_profile_cache : null;
    }

    private static function profile_summary( array $profile, bool $compact = false ): array {
        $policy = is_array( $profile['research_policy'] ?? null ) ? $profile['research_policy'] : array();
        $summary = array(
            'id'=>(string)($profile['id']??''),'version'=>(string)($profile['version']??''),
            'reference_date'=>(string)($profile['reference_date']??''),'research_before_build'=>!empty($profile['research_before_build']),
            'receipts'=>array_values((array)($profile['receipts']??array())),
            'required_input'=>(string)($policy['receipt_input']??'design_research_receipt'),
        );
        if(!$compact){$summary+=array(
            'required_chain'=>array_values((array)($profile['required_chain']??array())),
            'receipt_required_fields'=>array_values((array)($policy['receipt_required_fields']??array())),
            'stack_policy'=>(array)($profile['stack_policy']??array()),'motion_policy'=>(array)($profile['motion_policy']??array()),
            'quality_gates'=>(array)($profile['quality_gates']??array()),'completion_semantics'=>(array)($profile['completion_semantics']??array()),
        );}
        return $summary;
    }

    public static function profile_for( array $workflow, bool $compact = false ): ?array {
        $profile=self::design_profile();if(!$profile)return null;
        $domain=strtolower((string)($workflow['domain']??''));
        $text=strtolower(implode(' ',array((string)($workflow['id']??''),$domain,(string)($workflow['label']??''),(string)($workflow['description']??''),implode(' ',array_map('strval',(array)($workflow['triggers']??array()))))));
        $text=str_replace('_',' ',$text);$domains=array_map(static fn($v)=>strtolower((string)$v),(array)($profile['trigger_domains']??array()));$matched=in_array($domain,$domains,true);
        if(!$matched){foreach((array)($profile['trigger_terms']??array()) as $term){$term=strtolower(trim((string)$term));if(''!==$term&&str_contains($text,$term)){$matched=true;break;}}}
        return $matched?self::profile_summary($profile,$compact):null;
    }

    private static function enrich( array $workflow, bool $compact = false ): array {
        $profile=self::profile_for($workflow,$compact);if(!$profile)return $workflow;
        $overlays=is_array($workflow['orchestration_profiles']??null)?$workflow['orchestration_profiles']:array();$overlays['design_intelligence']=$profile;$workflow['orchestration_profiles']=$overlays;return $workflow;
    }

    private static function valid_design_research_receipt( $receipt, array $profile ): bool {
        if(!is_array($receipt))return false;foreach((array)($profile['receipt_required_fields']??array()) as $field){if(!array_key_exists((string)$field,$receipt))return false;}
        if(''===trim((string)($receipt['target']??''))||''===trim((string)($receipt['observed_at']??'')))return false;
        $sources=$receipt['sources']??null;if(!is_array($sources)||!$sources)return false;foreach($sources as $source){if(!is_array($source)||!str_starts_with((string)($source['url']??''),'https://')||''===trim((string)($source['observed_at']??'')))return false;}
        return is_array($receipt['findings']??null)&&!empty($receipt['findings'])&&is_array($receipt['unknowns']??null);
    }

    private static function metadata( array $d ): array {
        return array_intersect_key( $d, array_flip( array(
            'runtime_store_version','reference_date','workflow_count','phase_count','waves','domains','registry_hash','store_error'
        ) ) );
    }

    private static function compact( array $w ): array {
        $compact = array(
            'id'=>(string) ( $w['id'] ?? '' ), 'wave'=>(int) ( $w['wave'] ?? 0 ), 'domain'=>(string) ( $w['domain'] ?? '' ),
            'label'=>(string) ( $w['label'] ?? '' ), 'execution_mode'=>(string) ( $w['execution_mode'] ?? 'durable' ),
            'phase_count'=>(int) ( $w['phase_count'] ?? count( (array) ( $w['phases'] ?? array() ) ) ),
            'triggers'=>array_slice( array_values( (array) ( $w['triggers'] ?? array() ) ), 0, 5 ),
            'planner_assisted'=>(bool) ( $w['planner_assisted'] ?? ( 'planner_assisted' === (string) ( $w['execution_mode'] ?? '' ) ) ),
            'risk_class'=>(string) ( $w['risk_class'] ?? 'legacy' ),
            'browser_requirement'=>(string) ( $w['browser_requirement'] ?? ( 'browser' === (string) ( $w['domain'] ?? '' ) ? 'optional' : 'none' ) ),
        );
        return self::enrich($compact,true);
    }

    private static function matches_filters( array $w, string $domain, int $wave, string $risk, string $browser, string $mode ): bool {
        if ( $domain && $domain !== sanitize_key( (string) ( $w['domain'] ?? '' ) ) ) { return false; }
        if ( $wave && $wave !== (int) ( $w['wave'] ?? 0 ) ) { return false; }
        if ( $risk && $risk !== sanitize_key( (string) ( $w['risk_class'] ?? '' ) ) ) { return false; }
        if ( $browser && $browser !== sanitize_key( (string) ( $w['browser_requirement'] ?? '' ) ) ) { return false; }
        if ( $mode && $mode !== sanitize_key( (string) ( $w['execution_mode'] ?? '' ) ) ) { return false; }
        return true;
    }

    public static function catalog( array $args = array() ): array {
        $d = self::index();
        $domain = sanitize_key( (string) ( $args['domain'] ?? '' ) );
        $wave = isset( $args['wave'] ) ? (int) $args['wave'] : 0;
        $risk = sanitize_key( (string) ( $args['risk_class'] ?? '' ) );
        $browser = sanitize_key( (string) ( $args['browser_requirement'] ?? '' ) );
        $mode = sanitize_key( (string) ( $args['execution_mode'] ?? '' ) );
        $limit = max( 1, min( 100, (int) ( $args['limit'] ?? 50 ) ) );
        $offset = max( 0, min( (int) ( $d['workflow_count'] ?? 0 ), (int) ( $args['offset'] ?? 0 ) ) );
        $matched = 0;
        $rows = array();
        foreach ( self::catalog_rows() as $w ) {
            if ( ! is_array( $w ) || ! self::matches_filters( $w, $domain, $wave, $risk, $browser, $mode ) ) { continue; }
            if ( $matched >= $offset && count( $rows ) < $limit ) {
                $rows[] = self::compact( $w );
            }
            ++$matched;
        }
        $next = $offset + count( $rows );
        return self::metadata( $d ) + array(
            'items'=>$rows,'returned'=>count( $rows ),'matched'=>$matched,'offset'=>$offset,
            'has_more'=>$next < $matched,'next_offset'=>$next < $matched ? $next : null,
            'filters'=>array( 'domain'=>$domain,'wave'=>$wave,'risk_class'=>$risk,'browser_requirement'=>$browser,'execution_mode'=>$mode ),
        );
    }

    public static function get( string $id ): ?array {
        $id = sanitize_key( $id ); if ( '' === $id ) { return null; }
        if (self::$lookup_cache === null) {
            self::$lookup_cache = self::load_json_file(self::runtime_dir() . 'lookup.json') ?? array();
        }
        $locator = self::$lookup_cache[$id] ?? null;
        if (!is_string($locator)) { return null; }
        $items = self::shard($locator);
        return is_array( $items[ $id ] ?? null ) ? $items[ $id ] : null;
    }

    public static function exact_command_route(string $id): ?array {
        if (self::$opcode_cache === null) {
            self::$opcode_cache = self::load_json_file(self::runtime_dir() . 'opcodes.json') ?? array();
        }
        $route = self::$opcode_cache[$id] ?? null;
        if (!is_string($route) || !preg_match('/^[rdw][0-9]+$/D', $route)) { return null; }
        $read_only = $route[0] === 'r';
        return array('kind'=>'workflow','executor_lane'=>'workflow','mutation'=>!$read_only,'read_only'=>$read_only,
            'destructive'=>$route[0] === 'd','route_cost'=>50,'id'=>$id,'opcode'=>(int) substr($route, 1));
    }

    public static function describe( string $id ): array {
        $w = self::get( $id ); $d = self::index();
        return $w ? array( 'ok'=>true,'workflow'=>self::enrich($w),'registry_hash'=>(string) ( $d['registry_hash'] ?? '' ) )
            : array( 'ok'=>false,'reason'=>! empty( $d['store_error'] ) ? (string) $d['store_error'] : 'workflow_not_found','workflow_id'=>sanitize_key( $id ) );
    }

    private static function tokens( string $value ): array {
        $value = strtolower( remove_accents( $value ) );
        return array_values( array_unique( array_filter( preg_split( '/[^a-z0-9]+/', $value ) ?: array() ) ) );
    }

    public static function search( string $query, array $args = array() ): array {
        $d = self::index(); $q = self::tokens( $query );
        $unified = class_exists('PRSTUDIO_UC_Complete_Runtime_Registry')
            ? PRSTUDIO_UC_Complete_Runtime_Registry::search_unified($query, array('kinds'=>array('workflows'),'per_kind_limit'=>12))
            : array();
        // Keep the original semantic and exact-ID suggestions at the head of every search.
        // Use the complete workflow index for filters and continuation past those suggestions.
        $semantic = array_column($unified['grouped']['workflows'] ?? array(), null, 'id');
        $domain=sanitize_key((string)($args['domain']??'')); $wave=isset($args['wave'])?(int)$args['wave']:0;
        $risk=sanitize_key((string)($args['risk_class']??'')); $browser=sanitize_key((string)($args['browser_requirement']??''));
        $mode=sanitize_key((string)($args['execution_mode']??'')); $limit=max(1,min(100,(int)($args['limit']??20)));
        $offset=max(0,min((int)($d['workflow_count']??0),(int)($args['offset']??0))); $scored=array();
        foreach ( self::catalog_rows() as $w ) {
            if ( ! is_array( $w ) || ! self::matches_filters( $w,$domain,$wave,$risk,$browser,$mode ) ) { continue; }
            $hay = array_values( array_unique( array_map( 'strval', (array) ( $w['search_tokens'] ?? array() ) ) ) );
            $score=0; foreach($q as $token){ if(in_array($token,$hay,true)){$score+=10;} foreach($hay as $h){if(strlen($token)>=4&&str_starts_with($h,$token)){$score+=2;break;}} }
            $id=(string)$w['id'];
            if (isset($semantic[$id])) { $score=(int)$semantic[$id]['score']; }
            if ($score>0) { $scored[$id]=$score; }
        }
        uksort($scored,static fn($a,$b)=>(isset($semantic[$b])<=>isset($semantic[$a]))?:($scored[$b]<=>$scored[$a])?:strcmp($a,$b));
        $page=array_slice($scored,$offset,$limit,true);
        $rows=array();
        if ($page) {
            foreach (self::catalog_rows() as $id=>$row) {
                if (isset($page[$id])) { $rows[$id]=self::compact($row); }
                if (count($rows)===count($page)) { break; }
            }
        }
        $items=array();
        foreach($page as $id=>$score){
            $items[]=($semantic[$id]??array('kind'=>'workflows','score'=>$score))+$rows[$id];
        }
        $next=$offset+count($items);
        return array('query'=>$query,'count'=>count($items),'matched'=>count($scored),'offset'=>$offset,'has_more'=>$next<count($scored),'next_offset'=>$next<count($scored)?$next:null,'items'=>$items,'source'=>'unified-operation-index-v1+workflow-index','index_hash'=>(string)($unified['index_hash']??''),'registry_hash'=>(string)($d['registry_hash']??''),'total_workflows'=>(int)($d['workflow_count']??0),'runtime_store_version'=>(string)($d['runtime_store_version']??''));
    }

    private static function input_value( array $inputs, string $path, &$found = null ) {
        $current=$inputs;$found=true;foreach(explode('.',$path) as $part){if(!is_array($current)||!array_key_exists($part,$current)){$found=false;return null;}$current=$current[$part];}return $current;
    }
    private static function substitute( $value, array $inputs, array &$missing ) {
        if(is_array($value)){foreach($value as $k=>$v){$value[$k]=self::substitute($v,$inputs,$missing);}return $value;}
        if(!is_string($value)||!preg_match('/^\{\{input\.([A-Za-z0-9_.-]+)\}\}$/',$value,$m)){return $value;}
        $found=false;$resolved=self::input_value($inputs,$m[1],$found);if(!$found){$missing[]=$m[1];return $value;}return $resolved;
    }
    private static function inject_capability_inputs( array $phase, array $inputs, array &$missing ): array {
        $args=is_array($phase['arguments']??null)?$phase['arguments']:array();
        if('capability'!==(string)($phase['executor_kind']??'')||!class_exists('PRSTUDIO_UC_Capability_Registry')){return $args;}
        $cap=PRSTUDIO_UC_Capability_Registry::get((string)($phase['capability']??''));$schema=is_array($cap['input_schema']??null)?$cap['input_schema']:array();
        foreach(array_keys((array)($schema['properties']??array())) as $key){if(!array_key_exists($key,$args)&&array_key_exists($key,$inputs)){$args[$key]=$inputs[$key];}}
        return $args;
    }

    public static function compile( string $id, array $inputs = array(), array $phase_arguments = array() ): array {
        $w=self::get($id);if(!$w){return array('ok'=>false,'reason'=>'workflow_not_found','workflow_id'=>sanitize_key($id));}
        $design=self::profile_for($w);$missing=array();$design_receipt_valid=null;if($design){$receipt_key=(string)($design['required_input']??'design_research_receipt');$design_receipt_valid=self::valid_design_research_receipt($inputs[$receipt_key]??null,$design);$design['receipt_valid']=$design_receipt_valid;$design['advisory_only']=true;}
        foreach((array)($w['input_schema']['required']??array()) as $key){if(!array_key_exists($key,$inputs))$missing[]='inputs.'.(string)$key;}
        $phases=array();$phase_ids=array();foreach(array_values((array)($w['phases']??array())) as $phase){
            if(!is_array($phase))continue;
            $pid=sanitize_key((string)($phase['id']??('p'.(count($phases)+1))));$phase_ids[]=$pid;$phase['id']=$pid;
            $args=self::inject_capability_inputs($phase,$inputs,$missing);
            // Overrides resolve placeholders and required fields BEFORE validation.
            if(is_array($phase_arguments[$pid]??null)){$args=array_replace_recursive($args,$phase_arguments[$pid]);}
            $args=self::substitute($args,$inputs,$missing);
            if('capability'===(string)($phase['executor_kind']??'')&&class_exists('PRSTUDIO_UC_Capability_Registry')){
                $cap=PRSTUDIO_UC_Capability_Registry::get((string)($phase['capability']??''));
                foreach((array)($cap['input_schema']['required']??array()) as $key){if(!array_key_exists($key,$args))$missing[]=$pid.'.'.(string)$key;}
            }
            $phase['execution_contract_id']=(string)$w['id'].':'.$pid;
            $phase['arguments']=$args;$phase['save_as']=sanitize_key((string)($phase['save_as']??$pid))?:$pid;$phases[]=$phase;
        }
        foreach(array_keys($phase_arguments) as $pid){if(!in_array((string)$pid,$phase_ids,true))$missing[]='unknown_phase.'.(string)$pid;}
        $missing=array_values(array_unique(array_filter(array_map('strval',$missing))));sort($missing);$d=self::index();
        return array('ok'=>empty($missing),'workflow_id'=>(string)$w['id'],'workflow_version'=>(string)($w['version']??self::VERSION),'wave'=>(int)($w['wave']??0),'domain'=>(string)($w['domain']??''),'label'=>(string)($w['label']??''),'execution_mode'=>(string)($w['execution_mode']??'durable'),'decision_gate'=>$w['decision_gate']??null,'enterprise_controls'=>(array)($w['enterprise_controls']??array()),'design_intelligence'=>$design,'phases'=>$phases,'missing_inputs'=>$missing,'registry_hash'=>(string)($d['registry_hash']??''));
    }

    private static function validate_one( array $w, array &$seen, array &$errors, int &$phase_count ): void {
        $wid=(string)($w['id']??'');if(''===$wid||isset($seen[$wid])){$errors[]=array('workflow'=>$wid,'error'=>'duplicate_or_empty_id');return;}$seen[$wid]=true;
        $phase_ids=array();foreach((array)($w['phases']??array()) as $phase){++$phase_count;$kind=(string)($phase['executor_kind']??'');
            $pid=(string)($phase['id']??'');if(''===$pid||isset($phase_ids[$pid]))$errors[]=array('workflow'=>$wid,'phase'=>$pid,'error'=>'duplicate_or_empty_phase_id');$phase_ids[$pid]=true;
            if('capability'===$kind){
                $cid=(string)($phase['capability']??'');
                $cap=class_exists('PRSTUDIO_UC_Capability_Registry')?PRSTUDIO_UC_Capability_Registry::get($cid):null;
                if(!$cap){$errors[]=array('workflow'=>$wid,'phase'=>$pid,'error'=>'unknown_capability','capability'=>$cid);}
                else{
                    if(class_exists('PRSTUDIO_UC_Execution_Router'))$cap=PRSTUDIO_UC_Execution_Router::annotate_capability($cap);
                    if(array_key_exists('read_only',$phase)&&true===$phase['read_only']&&empty($cap['read_only']))
                        $errors[]=array('workflow'=>$wid,'phase'=>$pid,'error'=>'phase_read_only_capability_write_conflict','capability'=>$cid);
                    if(array_key_exists('mutation',$phase)&&false===$phase['mutation']&&empty($cap['read_only']))
                        $errors[]=array('workflow'=>$wid,'phase'=>$pid,'error'=>'phase_declares_no_mutation_but_capability_write','capability'=>$cid);
                }
            }
            elseif('tool'===$kind){if(empty($phase['tool'])){$errors[]=array('workflow'=>$wid,'phase'=>$phase['id']??'','error'=>'missing_tool');}}
            else{$errors[]=array('workflow'=>$wid,'phase'=>$phase['id']??'','error'=>'unknown_executor_kind');}
        }
    }

    public static function validate( string $id = '' ): array {
        $errors=array();$seen=array();$phase_count=0;$checked=0;$d=self::index();
        if($id){$w=self::get($id);if($w){self::validate_one($w,$seen,$errors,$phase_count);$checked=1;}else{$errors[]=array('workflow'=>sanitize_key($id),'error'=>'workflow_not_found');}}
        else{
            $manifest=self::load_json_file(self::runtime_dir().'manifest.json');
            foreach((array)($manifest['shards']??array()) as $row){$name=basename((string)($row['path']??$row['file']??''));$items=self::shard($name);if(!$items)$errors[]=array('error'=>'workflow_shard_missing_or_empty','shard'=>$name);foreach($items as $w){if(is_array($w)){self::validate_one($w,$seen,$errors,$phase_count);++$checked;}}self::$shard_cache=array();}
            if($checked!==(int)($d['workflow_count']??0)||0===$checked)$errors[]=array('error'=>'workflow_validation_coverage_incomplete','expected'=>(int)($d['workflow_count']??0),'checked'=>$checked);
        }
        return array('ok'=>empty($errors),'workflows_checked'=>$checked,'phases_checked'=>$phase_count,'errors'=>array_slice($errors,0,100),'error_count'=>count($errors),'registry_hash'=>(string)($d['registry_hash']??''),'runtime_store_version'=>(string)($d['runtime_store_version']??''));
    }
}
