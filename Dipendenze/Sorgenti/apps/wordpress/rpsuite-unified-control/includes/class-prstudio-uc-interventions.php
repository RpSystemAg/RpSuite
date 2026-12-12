<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/**
 * Request-scoped intervention view.
 *
 * Cross-session intervention history is intentionally not stored on WordPress
 * in RpSuite 2.0.0. Local Core/caller may retain durable history externally.
 */
final class PRSTUDIO_UC_Interventions {
    public const VERSION = '2.0.0';
    public const APPLIED='applied', REJECTED='rejected', REVERTED='reverted', SUPERSEDED='superseded', FAILED='failed', PROPOSED='proposed';
    private const STATES=array(self::PROPOSED,self::APPLIED,self::REJECTED,self::REVERTED,self::SUPERSEDED,self::FAILED);
    private const SETTLED=array(self::APPLIED,self::REJECTED,self::SUPERSEDED);
    private static array $rows=array();

    public static function table(): string { global $wpdb; return isset($wpdb)?$wpdb->prefix.'prstudio_uc_interventions':''; }
    public static function install(): void {
        // Remove the legacy history table instead of recreating it.
        if(!isset($GLOBALS['wpdb'])||!is_object($GLOBALS['wpdb']))return;global $wpdb;$table=self::table();
        if(''!==$table){$exists=(string)$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table));if($exists===$table)$wpdb->query('DROP TABLE `'.str_replace('`','``',$table).'`');}
        if(function_exists('delete_option'))delete_option('prstudio_uc_interventions_schema');
    }
    public static function normalize_entity( string $type, $id ): string {
        $type=sanitize_key($type);$id=is_scalar($id)?trim((string)$id):'';if(''===$type||''===$id)return'';
        if('url'===$type){$id=strtolower((string)preg_replace('#^https?://#i','',$id));$id=rtrim($id,'/');}
        return substr($type.':'.$id,0,190);
    }
    private static function key(string $entity,string $intervention):string{return $entity.'|'.sanitize_key($intervention);}
    public static function record( string $entity_key, string $intervention_key, string $state, array $meta = array() ): bool {
        if(''===$entity_key||''===$intervention_key)return false;if(!in_array($state,self::STATES,true))$state=self::PROPOSED;
        $key=self::key($entity_key,$intervention_key);$old=self::$rows[$key]??array();
        if(self::PROPOSED===$state&&in_array((string)($old['state']??''),self::SETTLED,true)){$old['occurrences']=(int)($old['occurrences']??1)+1;$old['updated_gmt']=gmdate('c');self::$rows[$key]=$old;return true;}
        self::$rows[$key]=array('entity_key'=>$entity_key,'intervention_key'=>sanitize_key($intervention_key),'state'=>$state,'impact'=>sanitize_key((string)($meta['impact']??'unknown')),'summary'=>sanitize_text_field((string)($meta['summary']??'')),'detail'=>$meta['detail']??null,'evidence_ref'=>sanitize_text_field((string)($meta['evidence_ref']??'')),'correlation_id'=>sanitize_text_field((string)($meta['correlation_id']??'')),'occurrences'=>(int)($old['occurrences']??0)+1,'updated_gmt'=>gmdate('c'),'persisted'=>false);
        return true;
    }
    public static function state_of( string $entity_key, string $intervention_key ): string {return(string)(self::$rows[self::key($entity_key,$intervention_key)]['state']??'');}
    public static function filter_new( array $findings, bool $include_settled = false ): array {
        if($include_settled)return array_values($findings);$out=array();foreach($findings as $finding){if(!is_array($finding))continue;$entity=(string)($finding['entity_key']??'');$ikey=(string)($finding['intervention_key']??$finding['key']??'');$state=(''!==$entity&&''!==$ikey)?self::state_of($entity,$ikey):'';if(!in_array($state,self::SETTLED,true))$out[]=$finding;}return$out;
    }
    public static function backlog( array $args = array() ): array {
        $prefix=trim((string)($args['entity_key']??''));$impact=sanitize_key((string)($args['impact']??''));$limit=max(1,min(200,(int)($args['limit']??50)));$items=[];
        foreach(self::$rows as $row){if(in_array((string)$row['state'],self::SETTLED,true))continue;if(''!==$prefix&&!str_starts_with((string)$row['entity_key'],$prefix))continue;if(''!==$impact&&(string)$row['impact']!==$impact)continue;$items[]=$row;}
        return array('ok'=>true,'count'=>min($limit,count($items)),'items'=>array_slice($items,0,$limit),'persistence'=>'request_scope_only');
    }
    public static function stats(): array {$states=[];foreach(self::$rows as $row){$s=(string)($row['state']??'unknown');$states[$s]=($states[$s]??0)+1;}return array('ok'=>true,'total'=>count(self::$rows),'states'=>$states,'persistence'=>'request_scope_only');}
    public static function supersede_entity( string $entity_key, string $reason = 'entity_replaced' ): int {$n=0;foreach(self::$rows as &$row){if((string)($row['entity_key']??'')!==$entity_key)continue;$row['state']=self::SUPERSEDED;$row['summary']=sanitize_text_field($reason);$row['updated_gmt']=gmdate('c');$n++;}unset($row);return$n;}
}
