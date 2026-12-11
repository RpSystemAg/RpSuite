<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal operator surface for PR STUDIO, including guarded work reconciliation.
 *
 * P32 deliberately removes operational history, diagnostics and maintenance
 * controls from wp-admin. Runtime state remains available to the suite through
 * its typed MCP/capability surfaces; this page is only for connecting ChatGPT and pairing Chrome; Local runs outside wp-admin.
 */
final class PRSTUDIO_UC_Admin {
	private const P32_MIGRATION_OPTION = 'prstudio_uc_p32_minimal_dashboard_migrated';

	public static function register_menu(): void {
		self::run_history_migration_once();
		add_management_page(
			'PR STUDIO Collegamenti',
			'PR STUDIO',
			'manage_options',
			'prstudio-unified-browser',
			array( __CLASS__, 'render' )
		);
	}

	public static function pairing_code_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Accesso negato.', 403 );
		}
		check_admin_referer( 'prstudio_uc_pairing_code' );
		$code = PRSTUDIO_UC_Auth::create_pairing_code();
		set_transient( 'prstudio_uc_pairing_display_' . get_current_user_id(), $code, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'tools.php?page=prstudio-unified-browser' ) );
		exit;
	}

	/**
	 * One-time P32 cleanup of admin-facing historical baggage.
	 *
	 * The migration preserves only configuration and live execution state that
	 * is still required. Historical memory, interventions, audits, screenshots,
	 * snapshots and terminal job/task state are retired by the storage policy.
	 *
	 * Existing terminal browser/task history is allowed to drain through the
	 * normal GC with compact retention; revoked Chrome identities are removed
	 * immediately because they are neither executable nor needed for pairing.
	 */
	public static function run_history_migration_once(): array {
		if ( ! function_exists( 'get_option' ) || get_option( self::P32_MIGRATION_OPTION, false ) ) {
			return array( 'migrated' => false, 'reason' => 'already_done' );
		}
		if ( ! class_exists( 'PRSTUDIO_UC_Store' ) || ! PRSTUDIO_UC_Store::schema_ready() ) {
			return array( 'migrated' => false, 'reason' => 'store_not_ready' );
		}

		$removed_revoked = 0;
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'delete' ) ) {
			$deleted = $wpdb->delete(
				PRSTUDIO_UC_Store::devices_table(),
				array( 'status' => 'revoked' ),
				array( '%s' )
			);
			$removed_revoked = false === $deleted ? 0 : (int) $deleted;
		}

		$gc_report = array();
		if ( class_exists( 'PRSTUDIO_UC_GC' ) ) {
			// 2.0.0 storage windows are fixed by policy. Do not persist a second
			// admin retention taxonomy that can drift from the runtime GC.
			delete_option( PRSTUDIO_UC_GC::OPTION );
			$gc_report = PRSTUDIO_UC_GC::run( true );
			if ( defined( 'PRSTUDIO_UC_GC::LAST_RUN_OPTION' ) ) {
				delete_option( PRSTUDIO_UC_GC::LAST_RUN_OPTION );
			}
		}

		update_option(
			self::P32_MIGRATION_OPTION,
			array(
				'completed_gmt' => gmdate( 'c' ),
				'revoked_devices_removed' => $removed_revoked,
			),
			false
		);

		return array(
			'migrated' => true,
			'revoked_devices_removed' => $removed_revoked,
			'gc' => $gc_report,
		);
	}

	public static function ping_local_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'code' => 'admin_required' ), 403 );
		}
		check_ajax_referer( 'prstudio_uc_ping_local', 'nonce' );
		$code = PRSTUDIO_UC_Auth::create_pairing_code();
		if ( '' === $code ) { wp_send_json_error( array( 'code' => 'pairing_unavailable' ), 503 ); }
		wp_send_json_success( array( 'code' => $code, 'site_url' => home_url( '/' ), 'api_base' => rest_url( 'prstudio-unified/v1' ) ) );
	}

	public static function reconcile_work_action(): void {
        if(!current_user_can('manage_options'))wp_die('Accesso negato.',403);
        if('POST'!==($_SERVER['REQUEST_METHOD']??''))wp_die('Metodo non consentito.',405);
        $id=sanitize_text_field(wp_unslash($_POST['work_id']??''));
        $revision=sanitize_text_field(wp_unslash($_POST['work_revision']??''));
        check_admin_referer('prstudio_uc_reconcile_work_'.$id);
        $result=PRSTUDIO_UC_Work_Session::admin_reconcile_work($id,$revision);
        $code=is_wp_error($result)?$result->get_error_code():'reconciled';
        wp_safe_redirect(admin_url('tools.php?page=prstudio-unified-browser&work_recovery='.rawurlencode($code).'#prstudio-work-recovery'));
        exit;
    }

    private static function render_work_recovery(): void {
        if(!class_exists('PRSTUDIO_UC_Work_Session'))return;
        $rows=PRSTUDIO_UC_Work_Session::admin_recovery_rows();
        ?>
        <section class="prstudio-connect-card" id="prstudio-work-recovery">
            <h2>Recupero lavori persistenti</h2>
            <p>La riconciliazione usa solo evidenze terminali registrate. Non annulla modifiche e non chiude lavori con esito incerto.</p>
            <?php if(isset($_GET['work_recovery'])): ?>
                <p><?php echo esc_html(sanitize_key(wp_unslash($_GET['work_recovery']))); ?></p>
            <?php endif; ?>
            <?php if(!$rows): ?><p>Nessun lavoro attivo.</p><?php else: ?>
            <table class="widefat striped"><thead><tr><th>Lavoro</th><th>Ultimo checkpoint</th><th>Verifica</th><th>Azione</th></tr></thead><tbody>
            <?php foreach($rows as $row): ?>
                <tr><td><code><?php echo esc_html($row['work_id']); ?></code><p><?php echo esc_html(implode(', ',$row['scope']).' | '.$row['updated_gmt']); ?></p></td>
                <td><?php echo esc_html($row['last_state']); ?></td>
                <td><?php echo esc_html($row['gate_state'].' | file: '.$row['file_count']); ?></td>
                <td><?php if($row['can_reconcile']): ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="prstudio_uc_reconcile_work">
                        <input type="hidden" name="work_id" value="<?php echo esc_attr($row['work_id']); ?>">
                        <input type="hidden" name="work_revision" value="<?php echo esc_attr($row['revision']); ?>">
                        <?php wp_nonce_field('prstudio_uc_reconcile_work_'.$row['work_id']); ?>
                        <?php submit_button('Riconcilia lavoro verificato','secondary','submit',false); ?>
                    </form>
                <?php else: ?>Evidenza terminale insufficiente. Nessun rilascio automatico.<?php endif; ?></td></tr>
            <?php endforeach; ?>
            </tbody></table><?php endif; ?>
        </section>
        <?php
    }

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$code = get_transient( 'prstudio_uc_pairing_display_' . get_current_user_id() );
		if ( $code ) {
			delete_transient( 'prstudio_uc_pairing_display_' . get_current_user_id() );
		}
		$mcp_url = PRSTUDIO_UC_MCP_Auth_V5::mcp_url();
		?>
		<div class="wrap prstudio-connect">
			<style>
				.prstudio-connect{max-width:920px}
				.prstudio-connect h1{font-size:24px;font-weight:650;margin-bottom:6px}
				.prstudio-connect .lead{max-width:720px;color:#50575e;font-size:14px;line-height:1.55;margin-top:0}
				.prstudio-connect-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:22px}
				.prstudio-connect-card{background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:22px;box-shadow:0 1px 2px rgba(16,24,40,.04)}
				.prstudio-connect-card h2{font-size:17px;margin:0 0 10px}
				.prstudio-connect-card p{color:#50575e;line-height:1.5;margin:8px 0}
				.prstudio-value{display:flex;align-items:center;gap:8px;margin:14px 0;flex-wrap:wrap}
				.prstudio-value code{flex:1;min-width:220px;overflow-wrap:anywhere;background:#f6f7f7;border:1px solid #e2e4e7;border-radius:8px;padding:11px 12px;font-size:12.5px;color:#1d2327}
				.prstudio-pair-code{font-size:18px!important;font-weight:700;letter-spacing:.04em}
				.prstudio-note{font-size:12.5px!important;color:#646970!important}
				.prstudio-copy-status{font-size:12px;color:#0a7a3f;min-height:18px}
				@media(max-width:782px){.prstudio-connect-grid{grid-template-columns:1fr}}
			</style>

			<h1>PR STUDIO — Collegamenti</h1>
			<p class="lead">Il flusso resta quello abituale: usa lo stesso indirizzo RpSuite e il codice pairing per collegare Chrome; usa lo stesso indirizzo RpSuite in ChatGPT. Local Core viene gestito dall’applicazione Windows e dal bridge browser, non da questa pagina. Il gateway è standalone rispetto al bootstrap WordPress, quindi non devi configurare tunnel, API key o un secondo endpoint.</p>

			<?php if ( $code ) : ?>
				<div class="notice notice-success inline"><p><strong>Codice pairing generato.</strong> Scade tra 10 minuti.</p></div>
			<?php endif; ?>

			<section class="prstudio-connect-card">
			<h2>1. Ping: collega WordPress a RpSuite</h2>
			<p>Installa RpSuite Local e l'estensione, poi usa questo pulsante: il pairing WordPress avviene automaticamente nel browser autorizzato.</p>
			<button type="button" class="button button-primary" id="prstudio-uc-ping-local">Ping - Collega RpSuite</button>
			<span id="prstudio-uc-ping-status" role="status" aria-live="polite"></span>
		</section>
		<div class="prstudio-connect-grid">
				<section class="prstudio-connect-card">
					<h2>3. Collega ChatGPT (con autorizzazione del tuo account)</h2>
					<p>Questo è l’unico indirizzo RpSuite da copiare. Usalo in ChatGPT Plus per <strong>RpConnector</strong>; puoi incollare lo stesso indirizzo anche nel campo URL WordPress dell’estensione, che ne usa automaticamente l’origine del sito per il pairing.</p>
					<div class="prstudio-value">
						<code id="prstudio-mcp-url"><?php echo esc_html( $mcp_url ); ?></code>
						<button type="button" class="button" data-copy-target="prstudio-mcp-url">Copia indirizzo</button>
					</div>
					<div class="prstudio-copy-status" aria-live="polite"></div>
				</section>

				<section class="prstudio-connect-card">
					<h2>2. Recupero manuale del pairing</h2>
					<p>Genera il codice temporaneo e, nell’estensione PR STUDIO, incolla lo stesso indirizzo RpSuite mostrato sopra più questo codice pairing. Il codice scade dopo 10 minuti.</p>
					<?php if ( $code ) : ?>
						<div class="prstudio-value">
							<code id="prstudio-pair-code" class="prstudio-pair-code"><?php echo esc_html( $code ); ?></code>
							<button type="button" class="button" data-copy-target="prstudio-pair-code">Copia codice</button>
						</div>
						<div class="prstudio-copy-status" aria-live="polite"></div>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="prstudio_uc_pairing_code">
						<?php wp_nonce_field( 'prstudio_uc_pairing_code' ); ?>
						<?php submit_button( $code ? 'Genera un nuovo codice' : 'Genera codice pairing', 'primary', 'submit', false ); ?>
					</form>
					<p class="prstudio-note">Il pairing attivo continua a funzionare anche se questa pagina non mostra dispositivi, sessioni o cronologia.</p>
				</section>

			</div>
            <?php self::render_work_recovery(); ?>
		</div>
		<script>
		(() => {
			const ping = document.getElementById('prstudio-uc-ping-local');
			const pingStatus = document.getElementById('prstudio-uc-ping-status');
			if (ping && pingStatus) ping.addEventListener('click', async () => {
				const localOrigin = 'http://127.0.0.1:19487';
				const localWindow = window.open(localOrigin + '/setup?rp_onboard=1', 'rpsuite_local_onboard');
				if (!localWindow) { pingStatus.textContent = 'Consenti la finestra Local per completare il Ping.'; return; }
				ping.disabled = true;
				pingStatus.textContent = 'Preparazione collegamento...';
				let ready = false;
				let sent = false;
				let payload = null;
				const sendWhenReady = () => {
					if (!ready || !payload || sent) return;
					sent = true;
					localWindow.postMessage({ type: 'rpsuite-ping-connect', payload }, localOrigin);
					payload = null;
					pingStatus.textContent = 'Richiesta inviata a RpSuite Local.';
				};
				const onMessage = (event) => {
					if (event.origin !== localOrigin || event.source !== localWindow) return;
					if (event.data?.type === 'rpsuite-local-ready') { ready = true; sendWhenReady(); }
					if (event.data?.type === 'rpsuite-ping-result') {
						pingStatus.textContent = event.data.ok ? 'Local e WordPress collegati.' : 'Ping non riuscito: ' + String(event.data.code || 'errore');
						ping.disabled = false;
						window.removeEventListener('message', onMessage);
					}
				};
				window.addEventListener('message', onMessage);
				try {
					const body = new URLSearchParams({ action: 'prstudio_uc_ping_local', nonce: <?php echo wp_json_encode( wp_create_nonce( 'prstudio_uc_ping_local' ) ); ?> });
					const response = await fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, {
						method: 'POST', credentials: 'same-origin', body, cache: 'no-store'
					});
					const data = await response.json();
					if (!response.ok || !data.success || !data.data?.code) throw new Error('wordpress_ping_unauthorized');
					payload = { ...data.data, admin_origin: window.location.origin };
					sendWhenReady();
				} catch(error) {
					payload = null;
					pingStatus.textContent = 'Ping non disponibile: ' + String(error?.message || 'errore');
					ping.disabled = false;
					window.removeEventListener('message', onMessage);
				}
			});
			// Retire the obsolete dashboard-only Local credential without contacting Local.
			try { window.localStorage.removeItem('prstudioLocalCoreWordPressLinkV1'); } catch (_) {}
			document.querySelectorAll('[data-copy-target]').forEach((button) => {
				button.addEventListener('click', async () => {
					const target = document.getElementById(button.dataset.copyTarget || '');
					if (!target) return;
					const value = target.textContent.trim();
					try {
						await navigator.clipboard.writeText(value);
						const status = button.closest('.prstudio-connect-card')?.querySelector('.prstudio-copy-status');
						if (status) status.textContent = 'Copiato.';
					} catch (_) {
						window.prompt('Copia questo valore:', value);
					}
				});
			});

		})();
		</script>
		<?php
	}

	/**
	 * Compatibility no-ops for stale admin forms from pre-P32 pages cached in a
	 * browser tab. They intentionally perform no maintenance/history mutation.
	 */
	public static function revoke_device_action(): void { self::redirect_from_legacy_action( 'prstudio_uc_revoke_device' ); }
	public static function maintenance_action(): void { self::redirect_from_legacy_action( 'prstudio_uc_maintenance' ); }

	private static function redirect_from_legacy_action( string $nonce_action ): void {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Accesso negato.', 403 ); }
		check_admin_referer( $nonce_action );
		wp_safe_redirect( admin_url( 'tools.php?page=prstudio-unified-browser' ) );
		exit;
	}
}
