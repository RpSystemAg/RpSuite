<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/** Compatibility tombstone: no capability is executed through the retired native recovery bridge. */
final class PRSTUDIO_UC_Local_Recovery_Entrypoint {
    public static function execute( array $request ) {
        return new WP_Error( 'prstudio_native_executor_retired', 'Local Core WP-CLI recovery is retired. Use the authorized WordPress or paired browser execution path.', array( 'status'=>410, 'retryable'=>false, 'executed'=>false, 'mutated'=>false ) );
    }
}
