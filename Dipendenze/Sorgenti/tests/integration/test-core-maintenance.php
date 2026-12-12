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
function wp_update_plugins(): void {}
function wp_update_themes(): void {}
function get_site_transient($name): object {
    $target = $name === 'update_plugins' ? 'fixture/plugin.php' : 'fixture-theme';
    return (object) array('response' => array($target => (object) array('new_version' => '2.0')));
}
function wp_get_translation_updates(): array { return array((object) array('language' => 'it_IT')); }
function wp_get_theme($name): object {
    return new class {
        public function get($name): string { return '1.0'; }
    };
}

function require_state($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$dependencies = array('request_filesystem_credentials', 'WP_Filesystem', 'get_filesystem_method',
    'download_url', 'unzip_file', 'copy_dir', 'wp_tempnam');
$definitions = array_map(static fn($fn) => "function {$fn}() { return true; }", $dependencies);
file_put_contents($admin . '/file.php', "<?php " . implode(' ', $definitions));
file_put_contents($admin . '/update.php', '<?php');
file_put_contents($admin . '/plugin.php', '<?php function get_plugins() { return ["fixture/plugin.php" => ["Version" => "1.0"]]; }');
file_put_contents($admin . '/class-wp-upgrader.php', <<<'PHP'
<?php
class Automatic_Upgrader_Skin {
    public function get_upgrade_messages(): array { return array('Fixture download failed.'); }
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
class Plugin_Upgrader {
    public function __construct($skin) {}
    public function upgrade($plugin, $options) { request_filesystem_credentials(); return null; }
}
class Theme_Upgrader {
    public function __construct($skin) {}
    public function upgrade($theme, $options) { request_filesystem_credentials(); return null; }
}
class Language_Pack_Upgrader {
    public function __construct($skin) {}
    public function bulk_upgrade($offers) { request_filesystem_credentials(); return array(null); }
}
PHP
);
file_put_contents($core . '/version.php', "<?php \$wp_version = '7.1.5';");

try {
    require $source . '/includes/class-prstudio-uc-execution-guard.php';
    require $source . '/includes/class-prstudio-uc-admin-upgrader.php';
    require $source . '/includes/class-prstudio-uc-command-compiler.php';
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
    foreach (array('update_plugins', 'update_themes', 'update_translations') as $action) {
        $result = PRSTUDIO_UC_Complete_Action_Executor::execute('/maintenance-manage', $action, array());
        require_state(!is_wp_error($result) && !$result['_control_outcome']['verified'] && $result['succeeded'] === 0,
            "A failed {$action} download was reported as verified");
    }
    $result = PRSTUDIO_UC_Command_Compiler::execute_builtin('wordpress_plugin_update', array('plugins' => array('fixture/plugin.php')));
    require_state(!is_wp_error($result) && !$result['verified'] && !$result['updated_plugins'],
        'The compiler reported a failed plugin download as verified');

    unlink($admin . '/update.php');
    $result = PRSTUDIO_UC_Admin_Upgrader::load('Core_Upgrader');
    require_state(is_wp_error($result) && $result->code === 'prstudio_upgrader_context_unavailable' && $result->data['status'] === 503,
        'A missing admin dependency must fail before dispatch');
    echo "PASS: isolated updater bootstrap, core disk readback, bulk failure receipts, compiler and missing dependency handling", PHP_EOL;
} finally {
    unlink($admin . '/file.php');
    unlink($admin . '/plugin.php');
    if (is_file($admin . '/update.php')) { unlink($admin . '/update.php'); }
    unlink($admin . '/class-wp-upgrader.php');
    unlink($core . '/version.php');
    rmdir($admin);
    rmdir(dirname($admin));
    rmdir($core);
    rmdir($fixture);
}
