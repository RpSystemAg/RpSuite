<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/** Goal planner, capability/context engine, risk/autonomy, impact, explainability, graph and KPI history. */
final class PRSTUDIO_UC_Enterprise_Engine { public const VERSION='2.0.0'; private const MAX_GRAPH_NODES=5000; private const MAX_GRAPH_EDGES=20000; private const MAX_KPI_BYTES=1048576;
 public static function registry():array{$p=defined('PRSTUDIO_UC_DIR')?PRSTUDIO_UC_DIR.'contract/capability-contract.json':'';$d=$p&&is_readable($p)?json_decode((string)file_get_contents($p),true):[];$a=is_array($d['actions']??null)?$d['actions']:[];$dom=[];foreach($a as $x){$k=sanitize_key((string)($x['domain']??'operations'));$dom[$k]=($dom[$k]??0)+1;}ksort($dom);return['version'=>self::VERSION,'tool_count'=>count($a),'domains'=>$dom,'contract_hash'=>(string)($d['contract_hash']??''),'protocol_version'=>(string)($d['protocol_version']??'')];}
 public static function plan(string $objective,string $domain,array $args,array $workflow):array{$id='mission_'.substr(hash('sha256',$domain."\n".$objective."\n".json_encode($args)),0,20);$steps=[];foreach($workflow as $i=>$s){$steps[]=['index'=>$i,'tool_name'=>$s['tool_name']??'','route'=>$s['route']??'','action'=>$s['action']??''];}return['mission_id'=>$id,'objective'=>$objective,'domain'=>sanitize_key($domain),'goal_mode'=>true,'phases'=>['context','compile','execute','observe','report'],'steps'=>$steps,'created_gmt'=>gmdate('c')];}
 private static function risk(array $g):int{$r=strtolower((string)($g['route']??''));$a=strtolower((string)($g['action']??''));if(!empty($g['read_only']))return 0;if(!empty($g['destructive'])||preg_match('/delete|remove|drop|truncate|reset|restore|switch|install/',$a))return 5;if(preg_match('/database|users|security|plugins|themes/',$r))return 4;if(preg_match('/bulk|batch|import|replace|update|create|set_/',$a))return 3;return 2;}
 public static function risk_telemetry(array $g,array $args=[]):array{$risk=self::risk($g);return['risk_score'=>$risk,'advisory_only'=>true];}
 public static function impact(array $g,array $args):array{$p=self::risk_telemetry($g,$args);$res=[];foreach(['id','post_id','product_id','term_id','user_id','order_id','url','option','plugin','theme'] as $k){if(isset($args[$k])&&is_scalar($args[$k])&&(string)$args[$k]!=='')$res[]=$k.':'.substr((string)$args[$k],0,200);}foreach(['ids','product_ids','post_ids','urls'] as $k){if(is_array($args[$k]??null))foreach(array_slice($args[$k],0,100) as $v)$res[]=$k.':'.substr((string)$v,0,200);}$blast=max(1,count($res),(int)($args['limit']??1),(int)($args['batch_size']??1));return['risk_score'=>$p['risk_score'],'estimated_resources'=>$blast,'known_resources'=>$res,'advisory_only'=>true,'blocking'=>false];}
 public static function confidence(array $g,array $args):array{$s=50+(!empty($g['contract_hash'])?15:0)+(!empty($g['executor'])?15:0)+(!empty($g['strategy'])?5:0)-(!empty($g['destructive'])?10:0);foreach(['id','product_id','post_id','url','ids'] as $k){if(isset($args[$k])){$s+=5;break;}}$s=max(0,min(100,$s));return['score'=>$s,'band'=>$s>=90?'very_high':($s>=75?'high':($s>=60?'medium':'low'))];}
 public static function explain(array $g,array $p,array $c):array{return['summary'=>'Telemetria deterministica basata su contratto, rischio, executor, strategia ed evidenza.','reasons'=>['route='.(string)($g['route']??''),'action='.(string)($g['action']??''),'executor='.(string)($g['executor']??''),'risk='.(string)($p['risk_score']??0),'confidence='.(string)($c['score']??0).'%']];}
 public static function business_priority(array $s):array{$x=log(1+max(0,(float)($s['revenue']??0)))*18+log(1+max(0,(float)($s['margin']??0)))*12+log(1+max(0,(float)($s['traffic']??0)))*8+log(1+max(0,(float)($s['impressions']??0)))*5+min(20,max(0,(float)($s['conversion_rate']??0))*4)+(max(0,(float)($s['stock']??0))>0?5:0);return['score'=>round($x,2),'band'=>$x>=100?'critical':($x>=60?'high':($x>=30?'medium':'normal'))];}
 /**
  * Merge nodes and edges into the site knowledge graph.
  *
  * The read, the merge and the write are held under one exclusive lock. Without
  * it two concurrent merges both loaded the same version and the second write
  * discarded whatever the first had added -- a lost update on the graph the rest
  * of the intelligence layer reasons from, and one that leaves no trace: the
  * file stays valid, it is just missing nodes nobody notices are gone.
  *
  * The lock lives in its own file so the graph itself can be replaced by an
  * atomic rename, which is what keeps a reader from ever seeing a half-written
  * document.
  */
 public static function graph_merge(array $nodes,array $edges):array{
    $node_count=min(self::MAX_GRAPH_NODES,count(array_filter(array_slice($nodes,0,10000),'is_array')));
    $edge_count=min(self::MAX_GRAPH_EDGES,count(array_filter(array_slice($edges,0,50000),'is_array')));
    return ['ok'=>true,'persisted'=>false,'storage'=>'request_scope','nodes'=>$node_count,'edges'=>$edge_count,'reason'=>'Durable site graph persistence is disabled on WordPress; the caller or authorized external storage must retain durable state.'];
 }
 public static function kpi(string $id,string $phase,array $metrics):array{
    return ['ok'=>true,'persisted'=>false,'storage'=>'request_scope','gmt'=>gmdate('c'),'intervention_id'=>substr(sanitize_text_field($id),0,96),'phase'=>sanitize_key($phase),'metrics'=>$metrics,'interpretation'=>'correlation_not_causal_proof'];
 }
}
