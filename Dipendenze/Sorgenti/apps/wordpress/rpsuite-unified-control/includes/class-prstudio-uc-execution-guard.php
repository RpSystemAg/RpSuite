<?php
if(!defined('ABSPATH')&&!defined('PRSTUDIO_UC_TESTING')){exit;}
final class PRSTUDIO_UC_Execution_Guard {
 private static array $stack=array();
 private static array $authorization=array();
 // Entered only by the MCP HTTP handler after OAuth/signature verification; never populated from command arguments.
 public static function enter_authorization(array $auth): void {self::$authorization[]=$auth;}
 public static function leave_authorization(): void {array_pop(self::$authorization);}
 public static function has_authorization(): bool {return !empty(self::$authorization);}
 public static function authorized_context(bool $write=false): ?array {
  if(!self::$authorization)return null;$auth=end(self::$authorization);$scopes=preg_split('/\s+/',(string)($auth['scope']??''));
  if(empty($auth['client_id'])||!in_array($write?'prstudio.write':'prstudio.read',$scopes,true))return null;
  return $auth;
 }

 public static function simulation(array $args): bool {return !empty($args['dry_run'])||in_array(strtolower((string)($args['mode']??'')),array('inspect','probe'),true);}
 public static function read_only_requested(array $args): bool {return !empty($args['read_only'])||in_array(strtolower(trim((string)($args['mode']??''))),array('read_only','inspect','probe'),true);}
 public static function enter(array $args): void {self::$stack[]=self::restricted()||self::read_only_requested($args)||self::simulation($args);}
 public static function leave(): void {array_pop(self::$stack);}
 public static function restricted(): bool {return in_array(true,self::$stack,true);}
 public static function assert_write(array $args=array()) {if(self::restricted()||self::simulation($args)||self::read_only_requested($args))return new WP_Error('prstudio_executor_write_forbidden','This request is read-only or simulated; the mutation owner cannot write.',array('status'=>409,'executed'=>false,'mutated'=>false,'verified'=>false,'human_action_required'=>false));return true;}
}
