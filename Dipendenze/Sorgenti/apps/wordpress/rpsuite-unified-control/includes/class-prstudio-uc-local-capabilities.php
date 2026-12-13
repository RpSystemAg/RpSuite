<?php
if (!defined('ABSPATH') && !defined('PRSTUDIO_UC_TESTING')) { exit; }
/** Discoverable, authorized handoff: never executes Local instructions in PHP. */
final class PRSTUDIO_UC_Local_Capabilities {
    private const ROUTES = array(
        'local.skill.list'=>'skill.list', 'local.skill.get'=>'skill.get', 'local.skill.match'=>'skill.match',
        'local.skill.register'=>'skill.register', 'local.skill.delete'=>'skill.delete',
        'local.workflow.list'=>'workflow.list', 'local.workflow.get'=>'workflow.get',
        'local.workflow.register'=>'workflow.register', 'local.workflow.delete'=>'workflow.delete',
        'local.workflow.plan'=>'workflow.plan', 'local.workflow.execute'=>'workflow.execute',
        'local.workflow.resume'=>'workflow.resume', 'local.subtask.list'=>'subtask.list',
    );
    public static function action_for(string $capability): string {
        return self::ROUTES[$capability] ?? '';
    }

    public static function dispatch_exact(string $capability, array $args) {
        // Keep historical capability IDs resolvable, but never perform a native handoff.
        return new WP_Error('prstudio_native_executor_retired','Native Local capabilities are retired.',array('status'=>410,'retryable'=>false,'executed'=>false,'mutated'=>false));
    }
    // Capability Registry executors are real callable methods; Gateway passes
    // the authoritative capability metadata and owner, not a caller-supplied opcode.
    public static function execute(array $args, array $cap) {
        return self::dispatch_exact((string)($cap['id']??''),$args);
    }
}
