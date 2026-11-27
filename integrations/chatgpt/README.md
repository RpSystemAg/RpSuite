# ChatGPT

Queste directory conservano le skill e i manifest disponibili dagli aggiornamenti verificati di RpConnector e RpSuite Personal. Il registro `published-versions.json` riporta gli ID delle release osservate. Gli schemi del servizio sono nel [plugin WordPress](../../apps/wordpress/rpsuite-unified-control/standalone-gateway/public-tools.json).

Per pubblicare un aggiornamento, applica i file al plugin privato con lo stesso ID. La definizione dell'App e il binding OAuth vanno recuperati dall'ambiente ChatGPT autorizzato e preservati durante l'aggiornamento. Le directory versionate rappresentano aggiornamenti di skill, da applicare alle installazioni private esistenti.

Per la diagnostica del browser, usa l'operazione tipizzata `browser_type` con la scheda e un riferimento o selettore verificato. `browser_fill` sostituisce il contenuto del campo. Dopo un rifiuto di `Input.insertText` su CDP grezzo, acquisisci il riferimento del campo prima di inviare l'operazione tipizzata e verifica il testo ricevuto dalla pagina.

Per i file del PC, usa `prstudio_command` con `domain: local` ed `entity: filesystem`. `local.fs.read_many` accetta `paths` e restituisce un esito per file. Passa `next_index` in `start_index` con lo stesso elenco per leggere la pagina seguente. Per cercare per nome e contenuto, avvia `local.fs.search.start` con `path`, `glob` e, se necessario, `content`. Quando il job del connettore restituisce `search.id`, usa `local.fs.search.results` con `search_id` e `offset`. Attendi `search.poll_after_ms` quando la ricerca è in corso e la pagina non è ancora disponibile. `local.fs.search.list` elenca le ricerche dell'identità corrente e `local.fs.search.cancel` annulla una ricerca identificata. Per una ricerca interrotta per riavvio di Local, riusa lo stesso ID.
