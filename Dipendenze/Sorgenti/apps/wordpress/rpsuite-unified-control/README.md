# RpSuite WordPress 2.0.0

Per la build corrente leggere `CURRENT-STATUS-2026-09-28.md` nel pacchetto esterno. Il work viene finalizzato senza ripristino implicito; solo dopo vengono tentati flush cache e controllo pubblico anonimo. Le risposte MCP non-file grandi si leggono per pagine `entity=result`, `operation=read`, `result_ref`, `offset` senza ripetere il comando. Il validatore visita tutti i 10.020 workflow/40.770 fasi, ma la compilazione non equivale alla loro esecuzione live. Il worker Playwright isolato rifiuta ID di pagina/context inesistenti e impone budget espliciti alle osservazioni.

Il work verificato viene chiuso eliminando il prechange senza ripristinare file; solo dopo si invalidano le cache disponibili e si controlla la URL pubblica anonima senza query string. L'assenza di un provider page-cache rilevabile non è un successo verificato. Gli screenshot restano leggibili per il loro TTL di 300 secondi. I report del 24 settembre sono storici.

WordPress/WooCommerce control plane for RpSuite 2.0.0. The stable plugin folder remains `prstudio-unified-control` for upgrade compatibility.

## Execution surface

ChatGPT normally sees one operational MCP tool: `prstudio_command`. Command IR is compiled server-side to deterministic prepared routes/opcodes, automatic batch/compound execution and inline readback. The 1,364 capabilities, 10,020 workflows, 257 resident agent skills and legacy/direct executors remain internal. Registry search/describe is diagnostic compatibility only.

MCP `2026-07-28` stateless direct calls are primary; `2025-11-25`, `2025-06-18` and `2025-03-26` remain compatibility modes.

Authenticated requested mutations do not require a second application-level risk, anti-crash, work-session, write-token, preview or human-confirmation gate. OAuth authorization, schema validity and external identity requirements remain technical boundaries.

## Browser

Browser tasks are forwarded as Command IR to RpSuite Browser, which compiles deterministic macros resident-side. `browser_evaluate` (CDP `Runtime.evaluate`) and `browser_cdp` are available through the same normal `prstudio_command` surface; they do not require capability discovery, BrowserKing, an external model API key or an external workstation runtime.
## 2026-09-23 transport hotfix

The standalone MCP gateway now retries same-host WordPress handoffs through a bounded loopback transport only after a transport-level failure (`HTTP 0`). The fallback preserves the canonical Host/SNI and TLS verification and never bypasses a real HTTP response. This fixes hosting environments where the public site is reachable externally but server-to-self hairpin DNS/routing is unavailable.


## 2026-09-24 site-safe hosting hardening

This build keeps product version `2.0.0` and aligns the WordPress peer with the live-site reliability work:

- the permanent minute-level RpSuite agency worker is not restored; agency maintenance is hourly and fast work is scheduled as bounded single events only when needed;
- RpSuite GC is bounded and may run every 5 minutes to prevent stale/terminal state from accumulating;
- standalone gateway state is normalized/compacted to a hard 1 MiB ceiling;
- both durable jobs and the direct read-only/recovery handoff share a WordPress backend budget of 12 calls/minute and a circuit breaker that opens after 3 consecutive failures for 60 seconds;
- stale task/job recovery is conservative and never blindly replays an uncertain mutation;
- site-owned `wp-content/prstudio-unified-private/logs` and `backups` are preserved during policy migration;
- executable generic `db-error.php` / `php-error.php` diagnostic templates are not shipped, so site-specific early-fault drop-ins remain under site ownership;
- the JSON-Schema union-type and structured gateway-error warning fixes are included.

Host-level PHP-FPM, system cron/flock, Apache, MariaDB and provider resource controls are intentionally outside the plugin package.
