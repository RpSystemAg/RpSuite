<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/* GENERATED from RPSUITE-CONTRACT.json; source hash: 9ce8f79220b030ed23b2d6e237149de8b693d076750395c6608c1519cab75b12 */
$path = __DIR__ . '/action-hot-index.json';
$raw = is_readable( $path ) ? file_get_contents( $path ) : false;
if ( false === $raw ) {
    $gz_path = $path . '.gz';
    if ( is_readable( $gz_path ) ) {
        $gz_raw = file_get_contents( $gz_path );
        $raw = is_string( $gz_raw ) && function_exists( 'gzdecode' ) ? gzdecode( $gz_raw ) : false;
    }
}
$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
return is_array( $data ) ? $data : array();
