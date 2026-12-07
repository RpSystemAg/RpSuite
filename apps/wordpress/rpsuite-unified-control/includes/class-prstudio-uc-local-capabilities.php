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
        $action = self::action_for($capability);
        if ('' === $action) return new WP_Error('local_capability_unknown','Unknown local capability.',array('status'=>404));
        // The authenticated MCP command/gateway must inject owner hash. This
        // cannot be supplied by an untrusted manifest or page content.
        if (empty($args['_prstudio_owner_hash']) || !preg_match('/^[a-f0-9]{64}$/D',(string)$args['_prstudio_owner_hash'])) {
            return new WP_Error('local_owner_required','Authenticated Local client owner is required.',array('status'=>403));
        }
        if(!class_exists('PRSTUDIO_UC_Bridge')) return new WP_Error('local_bridge_unavailable','Local dispatcher unavailable.',array('status'=>503));
        return PRSTUDIO_UC_Bridge::dispatch_local($action,$args);
    }
    // Capability Registry executors are real callable methods; Gateway passes
    // the authoritative capability metadata and owner, not a caller-supplied opcode.
    public static function execute(array $args, array $cap) {
        return self::dispatch_exact((string)($cap['id']??''),$args);
    }
}
