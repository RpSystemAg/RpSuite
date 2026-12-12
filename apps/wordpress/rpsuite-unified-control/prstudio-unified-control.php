<?php
/**
 * Plugin Name: RpSuite Unified Control Plane
 * Plugin URI:  https://prstudio.ai/
 * Update URI: false
 * Description: RpSuite execution agency: lightweight event-driven jobs, durable missions, bounded private storage, OAuth MCP, Local Core integration and an owned-tab Browser Agent.
 * Version:     2.0.65
 * Author:      PR STUDIO
 * License:     GPL-2.0-or-later
 * Text Domain: pr-studio-unified-control
 * Requires at least: 6.5
 * Tested up to: 7.1
 * Requires PHP: 8.3
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

// Unique unified constants are always safe, including during migration activation.
define( 'PRSTUDIO_UC_VERSION', '2.0.65' );
define( 'PRSTUDIO_UC_FILE', __FILE__ );
define( 'PRSTUDIO_UC_DIR', plugin_dir_path( __FILE__ ) );
define( 'PRSTUDIO_UC_URL', plugin_dir_url( __FILE__ ) );
define( 'PRSTUDIO_UC_BASENAME', plugin_basename( __FILE__ ) );

// Legacy external bridge/MCP and local Browser Runtime are OFF by default.
// They may be enabled only deliberately from wp-config.php for migration diagnostics.
if ( ! defined( 'PRSTUDIO_UC_ENABLE_LEGACY_MCP' ) ) { define( 'PRSTUDIO_UC_ENABLE_LEGACY_MCP', false ); }
if ( ! defined( 'PRSTUDIO_UC_ENABLE_LEGACY_BROWSER_RUNTIME' ) ) { define( 'PRSTUDIO_UC_ENABLE_LEGACY_BROWSER_RUNTIME', false ); }

/**
 * Resolve a runtime flag without freezing its value during static analysis.
 *
 * WordPress installations may define these constants before loading the plugin,
 * while the analysis bootstrap deliberately supplies their safe defaults.
 */
function prstudio_uc_runtime_flag( string $constant_name ): bool {
    return defined( $constant_name ) && (bool) constant( $constant_name );
}

/**
 * Ultra-cheap front-controller for MCP OAuth metadata.
 *
 * The previous parse_request callback referenced PRSTUDIO_UC_MCP_Auth_V5
 * directly, causing that class to be autoloaded on every front-end request.
 * Only the two well-known paths need it, so ordinary page views return after a
 * bounded string/path check and never touch the MCP auth stack.
 */
function prstudio_uc_maybe_serve_well_known_fast(): void {
    $uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
    if ( '' === $uri || false === strpos( $uri, '/.well-known/' ) ) { return; }
    $path = function_exists( 'wp_parse_url' ) ? (string) wp_parse_url( $uri, PHP_URL_PATH ) : (string) parse_url( $uri, PHP_URL_PATH );
    $resource_path = '/wp-json/prstudio-unified/v1/mcp';
    $allowed = array(
        '/.well-known/oauth-protected-resource',
        '/.well-known/oauth-protected-resource' . $resource_path,
        '/.well-known/oauth-authorization-server',
    );
    if ( ! in_array( untrailingslashit( $path ), array_map( 'untrailingslashit', $allowed ), true ) ) { return; }
    PRSTUDIO_UC_MCP_Auth_V5::maybe_serve_well_known();
}

$prstudio_legacy_bridge_loaded = defined( 'WPAIB_DIR' ) || class_exists( 'PRSTUDIO_AI_Bridge_Plugin', false );
$prstudio_legacy_runtime_loaded = defined( 'PRSTUDIO_BROWSER_RUNTIME_DIR' ) || class_exists( 'PRSTUDIO_Browser_Runtime', false );

// Keep legacy constant names so existing connector routes, options and adapters remain compatible.
if ( ! defined( 'WPAIB_VERSION' ) ) define( 'WPAIB_VERSION', '2.0.0' );
if ( ! defined( 'WPAIB_FILE' ) ) define( 'WPAIB_FILE', __FILE__ );
if ( ! defined( 'WPAIB_DIR' ) ) define( 'WPAIB_DIR', PRSTUDIO_UC_DIR );
if ( ! defined( 'WPAIB_URL' ) ) define( 'WPAIB_URL', PRSTUDIO_UC_URL );
if ( ! defined( 'WPAIB_BASENAME' ) ) define( 'WPAIB_BASENAME', PRSTUDIO_UC_BASENAME );
if ( ! defined( 'PRSTUDIO_BRIDGE_NAME' ) ) define( 'PRSTUDIO_BRIDGE_NAME', 'PR STUDIO Unified Control Plane' );
if ( ! defined( 'PRSTUDIO_BROWSER_RUNTIME_VERSION' ) ) define( 'PRSTUDIO_BROWSER_RUNTIME_VERSION', '2.0.0' );
if ( ! defined( 'PRSTUDIO_BROWSER_RUNTIME_FILE' ) ) define( 'PRSTUDIO_BROWSER_RUNTIME_FILE', __FILE__ );
if ( ! defined( 'PRSTUDIO_BROWSER_RUNTIME_DIR' ) ) define( 'PRSTUDIO_BROWSER_RUNTIME_DIR', PRSTUDIO_UC_DIR );
if ( ! defined( 'PRSTUDIO_BROWSER_RUNTIME_BASENAME' ) ) define( 'PRSTUDIO_BROWSER_RUNTIME_BASENAME', PRSTUDIO_UC_BASENAME );


// WooCommerce HPOS compatibility. PR STUDIO order/product operations use the
// WooCommerce CRUD layer rather than wp_posts/wp_postmeta storage assumptions.
add_action( 'before_woocommerce_init', static function (): void {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PRSTUDIO_UC_FILE, true );
    }
} );

/**
 * 17.0 loading strategy.
 *
 * 15.x required 113 class files unconditionally at file scope — about 2 MB of
 * PHP parsed on every single WordPress request, including front-end page views
 * by ordinary visitors who will never touch this plugin. Every one of those
 * files was verified to contain nothing but class declarations: no hooks
 * registered at load time, no side effects. So the requires are replaced by one
 * class-map autoloader and the classes arrive when something actually asks for
 * them.
 *
 * All 123 classes remain present and callable exactly as before; only the
 * moment of loading changed.
 */
require_once PRSTUDIO_UC_DIR . 'includes/class-prstudio-uc-autoload.php';
PRSTUDIO_UC_Autoload::register();

if ( ! $prstudio_legacy_bridge_loaded ) {
    final class PRSTUDIO_AI_Bridge_Plugin {
        private static ?self $instance = null;
        public static function instance(): self { return self::$instance ??= new self(); }
        private function __construct() {
            add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
            add_action( 'rest_api_init', array( 'WPAIB_REST', 'register_routes' ) );
            add_action( 'admin_menu', array( 'WPAIB_Admin', 'register_menu' ) );
            add_action( 'admin_init', array( 'WPAIB_Admin', 'handle_actions' ) );
            add_action( 'prstudio_bridge_report_retry', array( 'PRSTUDIO_Report', 'retry_outbox' ) );
            PRSTUDIO_Agency::init();
            PRSTUDIO_Report::init();
            PRSTUDIO_UC_Complete_Action_Executor::boot();
            PRSTUDIO_UC_Agency_Action_Executor::boot();
        }
        public function load_textdomain(): void { load_plugin_textdomain( 'pr-studio-unified-control', false, dirname( PRSTUDIO_UC_BASENAME ) . '/languages' ); }
        public static function activate(): void {
            WPAIB_Audit::install();
            $defaults = array(
                'max_file_bytes'=>8*1024*1024, 'rate_limit_per_min'=>600, 'generation'=>1,
                'report_enabled'=>true, 'market_country'=>'IT',
                'allowed_origins'=>array('https://chatgpt.com','https://chat.openai.com','https://platform.openai.com'),
            );
            $current = get_option( 'wpaib_settings', array() );
            update_option( 'wpaib_settings', wp_parse_args( is_array($current)?$current:array(), $defaults ), false );
            WPAIB_Files::ensure_backup_directory();
            if ( ! wp_next_scheduled( 'prstudio_bridge_report_retry' ) ) wp_schedule_event( time()+300, 'hourly', 'prstudio_bridge_report_retry' );
            flush_rewrite_rules( false );
        }
        public static function deactivate(): void {
            $timestamp=wp_next_scheduled('prstudio_bridge_report_retry');
            if($timestamp) wp_unschedule_event($timestamp,'prstudio_bridge_report_retry');
            PRSTUDIO_Agency::deactivate();
        }
    }
    if ( prstudio_uc_runtime_flag( 'PRSTUDIO_UC_ENABLE_LEGACY_MCP' ) ) { PRSTUDIO_AI_Bridge_Plugin::instance(); }
}

if ( ! $prstudio_legacy_runtime_loaded && prstudio_uc_runtime_flag( 'PRSTUDIO_UC_ENABLE_LEGACY_BROWSER_RUNTIME' ) ) {
    PRSTUDIO_Browser_Runtime::instance();
}

final class PRSTUDIO_Unified_Control_Plane {
    private static ?self $instance=null;
    public static function instance(): self { return self::$instance ??= new self(); }
    private function __construct() {
        // Persisted runtime settings must take effect on the current plane, including public pages.
        PRSTUDIO_UC_Complete_Action_Executor::boot();
        PRSTUDIO_UC_Agency_Action_Executor::boot();
        add_action( 'plugins_loaded', array($this,'boot'), 35 );
        // Build the complete installed-inventory map before any REST/MCP executor is exposed.
        // Ordinary front-end page views remain lightweight; the control plane warms at its own boot boundary.
        add_action( 'rest_api_init', array('PRSTUDIO_UC_Complete_Runtime_Registry','warm'), 0 );
        if ( is_admin() || wp_doing_cron() || prstudio_uc_runtime_flag( 'WP_CLI' ) ) { PRSTUDIO_UC_Complete_Runtime_Registry::warm(); }
        add_action( 'rest_api_init', array('PRSTUDIO_UC_REST','register_routes') );
        add_action( 'parse_request', 'prstudio_uc_maybe_serve_well_known_fast', 0 );
        add_action( 'rest_api_init', array('PRSTUDIO_UC_MCP_V5','register_routes'), 5 );
        // WordPress 6.9+/7.1 Abilities API: transport-neutral discovery with explicit REST opt-out.
        // The internal native-ability executor is non-public; MCP remains the authoritative remote execution plane.
        // Older WordPress versions simply never fire these hooks.
        add_action( 'wp_abilities_api_categories_init', array('PRSTUDIO_UC_Abilities','register_category') );
        add_action( 'wp_abilities_api_init', array('PRSTUDIO_UC_Abilities','register') );
        // Browser adapters are required by browser tools but registration itself
        // is deterministic and much cheaper than the full recovery boot.
        add_action( 'rest_api_init', array('PRSTUDIO_UC_Bridge','register'), 6 );
        add_action( 'admin_post_prstudio_mcp_v5_authorize', array('PRSTUDIO_UC_MCP_Auth_V5','handle_authorize') );
        add_action( 'admin_post_nopriv_prstudio_mcp_v5_authorize', array('PRSTUDIO_UC_MCP_Auth_V5','handle_authorize') );
        add_action( 'admin_menu', array('PRSTUDIO_UC_Admin','register_menu') );
        // Refresh gateway paths/URLs after migrations or host/domain changes without
        // adding filesystem work to normal storefront requests.
        add_action( 'admin_init', array('PRSTUDIO_UC_Standalone_Gateway','ensure_installation'), 1 );
        add_action( 'admin_post_prstudio_uc_pairing_code', array('PRSTUDIO_UC_Admin','pairing_code_action') );
        add_action( 'admin_post_prstudio_uc_recover_file_work', array('PRSTUDIO_UC_Admin','recover_file_work_action') );
        add_action( 'wp_ajax_prstudio_uc_ping_local', array('PRSTUDIO_UC_Admin','ping_local_action') );
        add_action( 'admin_post_prstudio_uc_revoke_device', array('PRSTUDIO_UC_Admin','revoke_device_action') );
        add_action( 'admin_post_prstudio_uc_maintenance', array('PRSTUDIO_UC_Admin','maintenance_action') );
        add_filter( 'plugin_action_links_' . PRSTUDIO_UC_BASENAME, array($this,'action_links') );
        // Hook names are written as literals rather than class constants so that
        // registering them does not itself autoload the class on every request.
        add_action( 'prstudio_uc_gc', static function (): void { PRSTUDIO_UC_GC::run(); } );
        add_action( 'prstudio_uc_deferred_migration', static function (): void { PRSTUDIO_UC_Recovery_Manager::run_deferred_migration(); } );
        // Agency/scheduler hooks are only needed in background/admin contexts.
        // Interactive MCP/REST requests must not initialize the durable worker.
        if ( is_admin() || wp_doing_cron() || prstudio_uc_runtime_flag( 'WP_CLI' ) ) { PRSTUDIO_UC_Agency_Runtime::init(); }
    }
    public static function activate(): void {
        // Activation is intentionally minimal. Migrations/integrity scans are deferred.
        PRSTUDIO_UC_Storage::ensure();
        PRSTUDIO_UC_Storage::migrate_legacy();
        // Provision the WordPress-independent public MCP ingress while WP is healthy.
        PRSTUDIO_UC_Standalone_Gateway::ensure_installation();
        PRSTUDIO_UC_Recovery_Manager::activate();
        PRSTUDIO_UC_One_Guard_Legacy_Migration::run();
        PRSTUDIO_UC_Agency_Runtime::activate();
        PRSTUDIO_UC_Interventions::install();
        PRSTUDIO_UC_SEO_Autopilot::install();
        PRSTUDIO_UC_GC::activate();
        // Enforce the ephemeral WordPress policy immediately on install/update:
        // legacy RpSuite history is purged and stale terminal rows start draining.
        PRSTUDIO_UC_GC::run( true );
        // 2.0 folds artifact retention into the single bounded GC pass.
        if ( function_exists( 'wp_clear_scheduled_hook' ) ) { wp_clear_scheduled_hook( 'prstudio_uc_artifact_cleanup' ); }
    }
    public static function deactivate(): void {
        // Never revoke Browser pairing or MCP OAuth grants/refresh generations during plugin update/deactivation.
        if ( prstudio_uc_runtime_flag( 'PRSTUDIO_UC_ENABLE_LEGACY_BROWSER_RUNTIME' ) && class_exists('PRSTUDIO_Browser_Runtime') ) { PRSTUDIO_Browser_Runtime::deactivate(); }
        if ( prstudio_uc_runtime_flag( 'PRSTUDIO_UC_ENABLE_LEGACY_MCP' ) && class_exists('PRSTUDIO_AI_Bridge_Plugin') ) { PRSTUDIO_AI_Bridge_Plugin::deactivate(); }
        if ( function_exists( 'wp_clear_scheduled_hook' ) ) { wp_clear_scheduled_hook( 'prstudio_uc_artifact_cleanup' ); }
        PRSTUDIO_UC_GC::deactivate();
        PRSTUDIO_UC_Agency_Runtime::deactivate();
    }
    public function boot(): void {
        // Recovery, durable-job reconciliation, twin/memory context and scheduler
        // maintenance are background/admin concerns. A normal interactive REST
        // or MCP request starts on the fast lane and loads none of them.
        $maintenance_context = ( is_admin() || wp_doing_cron() || prstudio_uc_runtime_flag( 'WP_CLI' ) );
        if ( ! $maintenance_context ) { return; }
        // Update-safe storage migration: plugin file replacement does not always
        // execute the activation hook. The policy marker makes this O(1) after
        // the first successful cleanup.
        PRSTUDIO_UC_Storage::migrate_legacy();
        PRSTUDIO_UC_Recovery_Manager::boot();
        PRSTUDIO_UC_One_Guard_Legacy_Migration::run();
        PRSTUDIO_UC_GC::activate();
        PRSTUDIO_UC_Interventions::install();
        PRSTUDIO_UC_SEO_Autopilot::install();
    }
    public function action_links(array $links): array { array_unshift($links,'<a href="'.esc_url(admin_url('tools.php?page=prstudio-unified-browser')).'">Configura</a>'); return $links; }
}
register_activation_hook(__FILE__,array('PRSTUDIO_Unified_Control_Plane','activate'));
register_deactivation_hook(__FILE__,array('PRSTUDIO_Unified_Control_Plane','deactivate'));
PRSTUDIO_Unified_Control_Plane::instance();
