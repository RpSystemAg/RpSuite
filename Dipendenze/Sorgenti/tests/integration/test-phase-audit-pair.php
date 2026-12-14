<?php
declare(strict_types=1);
// Factory-only wrapper: actual paired-process audit harness, not a second implementation.
if(PHP_SAPI!=='cli'||$argc!==3||getenv('GITHUB_ACTIONS')!=='true')exit(2);
$argv[]='--bulk';$argc=count($argv);
require dirname(__DIR__,3).'/QA/control/audit_phase_pair.php';
