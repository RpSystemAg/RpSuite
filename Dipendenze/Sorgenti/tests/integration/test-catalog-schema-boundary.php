<?php
define('PRSTUDIO_UC_TESTING', true);
require $argv[1] . '/includes/class-prstudio-uc-schema-validator.php';
while (($line = fgets(STDIN)) !== false) {
    $case = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $actual = PRSTUDIO_UC_Schema_Validator::validate($case['input'], $case['schema']);
    echo json_encode(['id' => $case['id'], 'errors' => $actual], JSON_THROW_ON_ERROR), "\n";
}
