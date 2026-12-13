# ChatGPT

Il manifest portatile di RpConnector è in `rpconnector/plugin.json`. Usa `tools/release.py` per includere il logo, la guida e le cinque skill delle due directory. [Collegamento web](INSTALLAZIONE-WEB.md). `tools/configure_chatgpt.py` genera il solo `mcp.json` configurato per il sito verificato. Il pacchetto base non contiene connessioni e le cartelle dei sorgenti non sono direttamente installabili. Il [catalogo di riserva](../../apps/wordpress/rpsuite-unified-control/standalone-gateway/public-tools.json) non prova la disponibilità dei backend.

Il registro `published-versions.json` riporta ID e versioni private osservate in passato. Il manifest di compatibilità privato di RpConnector è conservato separatamente in `registered-rpconnector.json`. Per aggiornare un plugin privato, verifica prima nel workspace autorizzato l’ID e la release corrente. Recupera la mappatura `.app.json` esistente, esclusa dal repository, e conserva il collegamento OAuth. Non sostituire un plugin registrato con il manifest portatile.

Per la diagnostica del browser, usa l'operazione tipizzata `browser_type` con la scheda e un riferimento o selettore verificato. `browser_fill` sostituisce il contenuto del campo. Dopo un rifiuto di `Input.insertText` su CDP grezzo, acquisisci il riferimento del campo prima di inviare l'operazione tipizzata e verifica il testo ricevuto dalla pagina.

Il connettore usa esclusivamente il gateway remoto, WordPress e il browser associato. Non espone l'accesso generico ai file o ai processi del PC. Per operazioni sul sito, scegli la capability residente autorizzata mediante `prstudio_capability_search` e `prstudio_capability_describe`; per il browser usa le operazioni tipizzate della scheda associata. Se la capability non è disponibile, restituisci il limite senza cercare un esecutore alternativo non dichiarato.

## Profilo di compatibilità e aggiornamento

Il generatore produce il [profilo OAuth OpenAI](https://developers.openai.com/plugins/build/plugins#configure-mcp-authentication) con `extensions["com.openai"].auth` per ogni server remoto. Lo [schema MCP generico Agent Plugins 1.0.0](https://agent-plugins.org/schemas/1.0.0/mcp.schema.json) vieta proprietà aggiuntive nel server HTTP. Il documento esteso è specifico di OpenAI. Per un controllo separato, valida il nucleo con lo schema generico e l'estensione con il contratto OAuth OpenAI. Non rimuovere l'estensione dal file di destinazione per superare una validazione generica.

Lo ZIP di base comprende otto file. Lo ZIP collegato aggiunge solo `mcp.json`. Il gateway preferisce il catalogo WordPress aggiornato in `tools/list` e conserva un elenco di ripiego. Verificare su una nuova chat la discovery e l'identità di destinazione. Gli aggiornamenti del catalogo interno non richiedono un elenco di operazioni incorporato nello ZIP.

L'aggiornamento dell'estensione caricata da cartella richiede di ricaricare la cartella verificata in Chrome. Verificare versione del worker, stato del bridge e profilo selezionato con una lettura indipendente. Il semplice riavvio del socket non prova il caricamento del nuovo codice. Conservare il pacchetto precedente fino alla prova di riconnessione.
