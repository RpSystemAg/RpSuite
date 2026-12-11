<?php
// Hosted disposable fixture only. Do not load this file in production.
$root = getenv('RPSUITE_COVERAGE_ROOT');
$dir = getenv('RPSUITE_PHP_COVERAGE_DIR');
$source = getenv('RPSUITE_COVERAGE_SOURCE');
if (!$root || !$dir || !is_dir($root) || !is_dir($dir) ||
    !preg_match('/^[0-9a-f]{40}$/D', $source ?: '') ||
    getenv('GITHUB_ACTIONS') !== 'true' || !function_exists('xdebug_start_code_coverage')) {
    throw new RuntimeException('Invalid hosted coverage environment');
}
$root = rtrim(realpath($root), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$root]);
// Full path enumeration for the entire plugin can exhaust hundreds of
// megabytes at export. Use bounded line coverage on the real full-package
// fixtures. Branch profiling remains available for an explicitly selected,
// exact source file and must never be inferred from line execution.
$flags = XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE;
$branch = getenv('RPSUITE_PHP_BRANCH_FILE');
if ($branch !== false && $branch !== '') {
    $candidate = realpath($root . $branch);
    if (!$candidate || !is_file($candidate) || !str_starts_with($candidate, $root)) {
        throw new RuntimeException('Invalid bounded branch coverage file');
    }
    xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$candidate]);
    $flags |= XDEBUG_CC_BRANCH_CHECK;
}
xdebug_start_code_coverage($flags);
register_shutdown_function(static function() use ($root, $dir, $source) {
    $data = xdebug_get_code_coverage();
    $files = [];
    foreach ($data as $path => $info) {
        if (!str_starts_with($path, $root)) continue;
        $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($root)));
        $metrics = ['lines'=>[], 'branches'=>[], 'functions'=>[]];
        foreach (($info['lines'] ?? $info) as $line=>$hits) {
            if (is_int($hits) && $hits !== -2) $metrics['lines'][(string)$line] = $hits > 0 ? 1 : 0;
        }
        foreach (($info['functions'] ?? []) as $fn=>$fninfo) {
            $hit=0;
            foreach (($fninfo['branches'] ?? []) as $index=>$branch) {
                $hit=max($hit, (int)!empty($branch['hit']));
                foreach (($branch['out'] ?? []) as $i=>$target) {
                    if ($target < 0) continue;
                    $metrics['branches'][$fn.':'.$index.':'.$i.':'.$target] = (int)!empty($branch['out_hit'][$i]);
                }
            }
            $metrics['functions'][$fn]=$hit;
        }
        $files[$rel]=['sha256'=>hash_file('sha256',$path),'metrics'=>array_map(static fn($v)=>(object)$v,$metrics)];
    }
    $name=$dir.'/php-'.getmypid().'-'.bin2hex(random_bytes(6)).'.json';
    if (file_put_contents($name, json_encode(['source'=>$source,'files'=>$files],JSON_THROW_ON_ERROR),LOCK_EX)===false) {
        throw new RuntimeException('Could not persist coverage');
    }
});
