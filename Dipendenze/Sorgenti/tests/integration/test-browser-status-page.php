<?php
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$value)); }
function sanitize_text_field($value) { return trim((string)$value); }
final class PRSTUDIO_UC_Store {
    public static function browser_devices() {
        $rows = [];
        for ($index = 0; $index < 90; ++$index) {
            $rows[] = ['device_uuid'=>"fixture-$index", 'status'=>'active', 'online'=>$index < 2,
                'connection_status'=>$index < 2 ? 'online' : 'offline',
                'id'=>$index+1, 'token_hash'=>'private-fixture', 'capabilities'=>str_repeat('x', $index === 0 ? 60000 : 9000)];
        }
        return $rows;
    }
    public static function dispatchable_browser_devices() { return self::browser_devices(); }
    public static function public_device($row) {
        unset($row['id'], $row['token_hash']);
        return $row;
    }
}
final class PRSTUDIO_UC_OCR { public static function status() { return []; } }
final class PRSTUDIO_UC_REST {
    public static function integration_capabilities() { return ['ok'=>true]; }
    public static function browser_extension_summary($history, $page) {
        return ['devices'=>array_column($page, 'device_uuid')];
    }
}
require $argv[1] . '/includes/class-prstudio-uc-bridge.php';

function check_page($condition, $label) {
    if (!$condition) { throw new RuntimeException($label); }
    echo 'PASS ', $label, PHP_EOL;
}

$offset = 0;
$seen = [];
do {
    $page = PRSTUDIO_UC_Bridge::dispatch(null, ['limit'=>100,'offset'=>$offset,'target'=>'live'], ['action'=>'playwright_status']);
    $ids = array_column($page['devices'], 'device_uuid');
    check_page($ids === $page['extension_local_studio']['devices'], 'extension summary follows the device cursor');
    check_page(strlen(json_encode($page)) < 51000 && !str_contains(json_encode($page), 'private-fixture'), 'status stays below transport budget and strips private fields');
    if ($offset === 0) { check_page($page['devices'][0]['details_omitted'] === true, 'oversized single record advances with explicit compact detail'); }
    $seen = array_merge($seen, $ids);
    $offset = $page['page']['next_offset'];
} while ($offset !== null);
check_page(count($seen) === 90 && count(array_unique($seen)) === 90, 'all devices remain reachable once with their exact cursor');
$online = PRSTUDIO_UC_Bridge::dispatch(null, ['device_status'=>'online','target'=>'live'], ['action'=>'playwright_status']);
check_page(array_column($online['devices'], 'device_uuid') === ['fixture-0','fixture-1'] && $online['page']['next_offset'] === null,
    'online filter has consistent paging');
