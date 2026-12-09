<?php
/** Exercise the core updater outside wp-admin with a disposable filesystem. */

$source = realpath($argv[1]);
$fixture = sys_get_temp_dir() . '/rpsuite-core-maintenance-' . bin2hex(random_bytes(6));
$admin = $fixture . '/wp-admin/includes';
$core = $fixture . '/wp-includes';
mkdir($admin, 0700, true);
mkdir($core, 0700, true);
define('ABSPATH', $fixture . '/');
define('WPINC', 'wp-includes');

final class WP_Error {
    public function __construct(public string $code, public string $message, public array $data = array()) {}
}

function is_wp_error($result): bool { return $result instanceof WP_Error; }
function sanitize_key($value): string { return strtolower($value); }
function wp_version_check(): void {}
function get_core_updates($args): array {
    return array((object) array('response' => $GLOBALS['core_offer']));
}
function get_bloginfo($option): string { return '7.1.5'; }

function require_state($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

file_put_contents($admin . '/file.php', '<?php function request_filesystem_credentials() { return true; }');
file_put_contents($admin . '/class-wp-upgrader.php', <<<'PHP'
<?php
class Automatic_Upgrader_Skin {
    public function get_upgrade_messages(): array { return array(); }
}
class Core_Upgrader {
    public function __construct($skin) {}
    public function upgrade($offer, $options) {
        request_filesystem_credentials();
        if ($GLOBALS['core_write']) {
            file_put_contents(ABSPATH . WPINC . '/version.php', "<?php \$wp_version = '7.2';");
        }
        return $GLOBALS['core_result'];
    }
}
PHP
);
file_put_contents($core . '/version.php', "<?php \$wp_version = '7.1.5';");

try {
    require $source . '/includes/class-prstudio-uc-execution-guard.php';
    require $source . '/includes/class-prstudio-uc-complete-action-executor.php';
    $GLOBALS['core_offer'] = 'upgrade';
    $GLOBALS['core_result'] = '7.2';
    $GLOBALS['core_write'] = false;

    $result = PRSTUDIO_UC_Complete_Action_Executor::execute('/maintenance-manage', 'update_core', array('read_only' => true));
    require_state(is_wp_error($result) && $result->code === 'prstudio_executor_write_forbidden', 'Read-only update was not blocked');
    require_state(!function_exists('request_filesystem_credentials'), 'Read-only request initialized an upgrader');

    $result = PRSTUDIO_UC_Complete_Action_Executor::execute('/maintenance-manage', 'update_core', array());
    require_state(!is_wp_error($result) && $result['after'] === '7.1.5', 'Non-admin update did not reach independent version readback');
    require_state($result['_control_outcome']['verified'] === false, 'An unchanged version must not verify an update');

    $GLOBALS['core_write'] = true;
    $result = PRSTUDIO_UC_Complete_Action_Executor::execute('/maintenance-manage', 'update_core', array());
    require_state(!is_wp_error($result) && $result['after'] === '7.2', 'Upgrade receipt did not report the version on disk');
    require_state($result['_control_outcome']['verified'] === true, 'An independently verified upgrade must report success');

    $GLOBALS['core_offer'] = 'latest';
    $result = PRSTUDIO_UC_Complete_Action_Executor::execute('/maintenance-manage', 'update_core', array());
    require_state(!is_wp_error($result) && $result['_control_outcome']['mutated'] === false, 'An up-to-date site must avoid writes');
    echo "PASS: non-admin core updater bootstrap, read-only guard, no-update path and independent version readback", PHP_EOL;
} finally {
    unlink($admin . '/file.php');
    unlink($admin . '/class-wp-upgrader.php');
    unlink($core . '/version.php');
    rmdir($admin);
    rmdir(dirname($admin));
    rmdir($core);
    rmdir($fixture);
}
