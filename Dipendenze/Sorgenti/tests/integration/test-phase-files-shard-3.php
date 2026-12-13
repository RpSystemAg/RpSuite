<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||$argc!==3)exit(2);
$argv[]='--bulk';$argc=count($argv);
require dirname(__DIR__,3).'/QA/control/phase_pilot.php';
