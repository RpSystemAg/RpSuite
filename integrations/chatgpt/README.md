# ChatGPT

Queste directory conservano le skill e i manifest disponibili dagli aggiornamenti verificati di RpConnector e RpSuite Personal. Il registro `published-versions.json` riporta gli ID delle release osservate. Gli schemi del servizio sono nel [plugin WordPress](../../apps/wordpress/rpsuite-unified-control/standalone-gateway/public-tools.json).

Per pubblicare un aggiornamento, applica i file al plugin privato con lo stesso ID. La definizione dell'App e il binding OAuth vanno recuperati dall'ambiente ChatGPT autorizzato e preservati durante l'aggiornamento. Le directory versionate rappresentano aggiornamenti di skill, da applicare alle installazioni private esistenti.

Per la diagnostica del browser, usa l'operazione tipizzata `browser_type` con la scheda e un riferimento o selettore verificato. `browser_fill` sostituisce il contenuto del campo. Dopo un rifiuto di `Input.insertText` su CDP grezzo, acquisisci il riferimento del campo prima di inviare l'operazione tipizzata e verifica il testo ricevuto dalla pagina.
