<?php
define('ABSPATH', __DIR__);
define('RANK_MATH_VERSION', 'fixture');
final class WP_Error {
    public function __construct(public string $code, public string $message = '', public array $data = array()) {}
}
function is_wp_error($x) { return $x instanceof WP_Error; }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function wp_json_encode($value) { return json_encode($value); }
function wp_slash($value) { return is_string($value) ? addslashes($value) : $value; }
function do_action(...$args) {}
function get_term($id, $taxonomy = '') {
    if ($id !== 42 || !in_array($taxonomy, array('', 'product_brand'), true)) { return null; }
    return (object) array('term_id'=>42, 'taxonomy'=>'product_brand');
}
$store = array('rank_math_focus_keyword'=>'Keyword precedente');
$writes = 0;
$compare = array();
function get_term_meta($id, $key = '', $single = false) {
    global $store;
    return $store[$key] ?? '';
}
function update_term_meta($id, $key, $value, $before = '') {
    global $store, $writes, $compare;
    $compare[] = $before;
    if ($before !== '' && get_term_meta($id, $key, true) !== $before) { return false; }
    $store[$key] = stripslashes($value);
    $writes++;
    return true;
}
final class WPAIB_Audit { public static function log(...$args) {} }
final class PRSTUDIO_Report { public static function record_change(...$args) {} }

$root = $argv[1];
require $root . '/includes/class-wpaib-enterprise.php';
require $root . '/includes/class-prstudio-uc-complete-action-executor.php';
function require_result($test, $label) {
    if (!$test) { throw new RuntimeException($label); }
    echo 'PASS ', $label, PHP_EOL;
}

$requested = "Keyword una, Keyword due, Olio d'oliva, Keyword quattro";
$target = array('object_type'=>'term', 'object_id'=>42, 'taxonomy'=>'product_brand');
$existing = WPAIB_Enterprise::get_object_meta($target + array('keys'=>array('rank_math_focus_keyword','client_secret')));
require_result($existing['meta'] === array('rank_math_focus_keyword'=>'Keyword precedente'), 'Rank Math term metadata reads exact key and excludes secrets');
$route = new ReflectionMethod(PRSTUDIO_UC_Complete_Action_Executor::class, 'route_seo_manage');
$result = $route->invoke(null, 'assign_primary_keyword', $target + array('keyword'=>$requested, 'expected_before'=>'Keyword precedente'));
require_result(is_array($result) && ($result['requested_effect_verified'] ?? false) && $result['after'] === $requested, 'four keywords persist through the term metadata API');
require_result($compare === array('Keyword precedente') && $writes === 1, 'non-empty baseline reaches WordPress compare-before-write argument');
$conflict = $route->invoke(null, 'assign_primary_keyword', $target + array('keyword'=>'Other', 'expected_before'=>'stale'));
require_result(is_wp_error($conflict) && $conflict->code === 'wpaib_meta_conflict' && $writes === 1, 'stale baseline refuses update');
$wrong_taxonomy = $route->invoke(null, 'assign_primary_keyword', array_replace($target, array('taxonomy'=>'product_cat', 'keyword'=>'Other')));
require_result(is_wp_error($wrong_taxonomy) && $wrong_taxonomy->code === 'prstudio_seo_term_not_found' && $writes === 1, 'wrong taxonomy refuses update');
$wrong_id = $route->invoke(null, 'assign_primary_keyword', $target + array('term_id'=>43, 'keyword'=>'Other'));
require_result(is_wp_error($wrong_id) && $wrong_id->code === 'prstudio_seo_term_target_conflict' && $writes === 1, 'conflicting target refuses update');
$guard = WPAIB_Enterprise::update_object_meta($target + array('key'=>'rank_math_focus_keyword', 'value'=>'Other', 'read_only'=>true));
require_result(is_wp_error($guard) && $guard->code === 'prstudio_executor_write_forbidden' && $writes === 1, 'mutation owner protects the read-only lock');
$readback = WPAIB_Enterprise::get_object_meta($target + array('keys'=>array('rank_math_focus_keyword')));
require_result($readback['meta']['rank_math_focus_keyword'] === $requested, 'independent term read matches stored spelling and punctuation');
