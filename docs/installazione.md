# Installazione e aggiornamento di RpSuite

RpSuite è composto da un plugin WordPress, un gateway HTTPS con OAuth, un agente Windows, un'estensione Chrome e due plugin privati ChatGPT. Usa gli artefatti della stessa build per ogni componente.

## 1. Preparare gli artefatti

La [cartella di distribuzione](https://github.com/RpSystemAg/RpSuite/tree/RpConnectorSystem) è nel ramo `RpConnectorSystem`. I sorgenti sono in `main`. Per Windows, identifica l'installer adatto alla tua installazione e verifica hash e stato della firma Authenticode. Il plugin richiede WordPress 6.5 o successivo e PHP 8.3 o successivo. WooCommerce serve per le operazioni di commercio.

Per compilare o controllare i sorgenti, clona il ramo `main`. Servono Python 3.12+, Node.js 24 e PHP 8.3+.

```console
git clone --branch main https://github.com/RpSystemAg/RpSuite.git
cd RpSuite
python tools/check.py
python tools/release.py --output dist
```

`tools/release.py` genera gli ZIP WordPress, Chrome e ChatGPT, con `SHA256SUMS.txt`. Per ricostruire il pacchetto Windows dai sorgenti usa `tools/build_windows_rebuilt.py` secondo la [guida di rilascio](sviluppo-e-rilascio.md#windows-e-firma).

## 2. Installare WordPress e il gateway

1. Prima di un aggiornamento live, acquisisci un backup dei file e dello stato interessato e prova il ripristino tramite l'hosting. Controlla log e code in corso. Il rollback deve poter ripristinare soltanto il componente coinvolto, preservando ordini e sessioni.
2. In WordPress apri **Plugin → Aggiungi plugin → Carica plugin** e seleziona `RpSuite-WordPress.zip`. Alla prima installazione attiva **RpSuite Unified Control Plane**. Per un aggiornamento usa la sostituzione in-place della cartella `rpsuite-unified-control`, quando esposta dal pannello o dal canale hosting già autorizzato. [Gestione plugin di WordPress](https://wordpress.org/documentation/article/manage-plugins/)
3. Verifica l'endpoint HTTPS effettivo del gateway e il collegamento con WordPress. Il codice sorgente del gateway è in [`standalone-gateway`](../apps/wordpress/rpsuite-unified-control/standalone-gateway/), nella cartella del plugin. Quando l'hosting pubblica una copia o una configurazione separata, aggiornala attraverso quel canale conservando endpoint OAuth, identità dell'installazione, stato privato e credenziali esistenti.

## 3. Installare Windows e Chrome

1. Alla prima installazione usa `Setup.exe`. Se RpSuite è già in `C:\Program Files\RpSuite`, usa `Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe`. L'installer fornisce la cartella `BrowserExtension` e predispone il Native Messaging Host. Avvia Local e verifica la salute su `http://127.0.0.1:19487/health`.
2. Nel profilo Chrome scelto, apri `chrome://extensions`. Per la prima installazione da sorgente abilita **Modalità sviluppatore** e usa **Carica estensione non pacchettizzata** sulla cartella `BrowserExtension`. Per un aggiornamento usa **Ricarica** sulla stessa estensione e verifica in Local che sia connesso il nuovo worker. [Caricamento di un'estensione in Chrome](https://developer.chrome.com/docs/extensions/get-started/tutorial/hello-world)
3. Alla prima configurazione, usa il flusso di pairing del plugin WordPress con Local. Durante un aggiornamento conserva il pairing esistente e verifica il collegamento con il sito previsto. Playwright autonomo può operare in un contesto dedicato. Chrome serve per operare sulle schede del profilo autorizzato.

## 4. Collegare ChatGPT

Se hai già un RpConnector collegato, aprilo in **Personalizza → Plugin** con l'account che ha accesso, completa **Connetti** quando richiesto e seleziona il plugin con `@RpConnector` nella chat web. Gli aggiornamenti del plugin esistente preservano il suo ID e il collegamento OAuth.

Per una nuova connessione nella chat web:

1. Installa e attiva il plugin WordPress sul tuo sito e identifica l'endpoint MCP pubblico del gateway. Su un'installazione standard, il percorso è `/wp-json/prstudio-unified/v1/mcp` sul tuo dominio HTTPS.
2. In ChatGPT web apri **Plugin → Aggiungi → Aggiungi server MCP personalizzato**. Inserisci l'endpoint del tuo sito, scegli OAuth e usa la registrazione dinamica del client (DCR) quando offerta dal gateway.
3. Crea e installa il plugin. Completa l'autorizzazione sul tuo WordPress, apri una nuova chat web, selezionalo con `@` e prova una lettura con `prstudio_health`.

OpenAI documenta il supporto MCP completo su Business ed Enterprise/Edu con i permessi previsti. Su Pro le nuove connessioni personalizzate hanno accesso di lettura e recupero. Lo ZIP del repository contiene il sorgente portatile e può essere importato da un client compatibile. Le voci contrassegnate **Solo Desktop** richiedono un ambiente di esecuzione locale. [Connessione di server MCP personalizzati](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt) · [Integrazione RpSuite con ChatGPT](../integrations/chatgpt/)

## 5. Verificare l'installazione

- Apri homepage, una pagina prodotto, REST, carrello e checkout in una sessione di test. Fermati prima di ordini e pagamenti.
- Verifica le identità installate e il collegamento tra OAuth, gateway, WordPress, Local e Chrome. Prova `prstudio_health` in sola lettura attraverso RpConnector e conserva la ricevuta.
- Per il browser, apri una scheda di test, verifica URL e contenuto, poi acquisisci uno screenshot. Prova la digitazione attraverso `browser_type` su un campo innocuo e rileggi il valore.
- Per i job interrotti usa l'ID originale. Riconcilia gli effetti di una scrittura prima di inviarla una seconda volta.
- Se una nuova scrittura viene rifiutata con `prstudio_active_work_requires_verification`, segui la `next_action` di sola lettura. Il `job_id` identifica il nuovo tentativo, mentre `work_id` identifica il lavoro da ispezionare con `prstudio_recover` e `operation: work_status`. La rilettura conserva l'identità del lavoro anche dopo la chiusura automatica. Un errore di capacità del gateway si ispeziona con `gateway.capacity.inspect`. Un Bearer scaduto richiede il rinnovo OAuth e una risposta `temporarily_unavailable` richiede di attendere il ripristino del servizio.
- Per un aggiornamento massivo dei prodotti WooCommerce, passa un elenco esplicito di `product_ids` con `changes`, oppure `items` con ID e campi per prodotto. Per `tax_class` passa lo slug esistente oppure `standard`. Controlla `verified` e, per ogni prodotto, `verified_fields` e `mismatched_fields`. `processed` conta le schede esaminate, `updated` le schede con almeno un cambiamento rilevato e `already_matching` le schede che avevano già i valori richiesti.
- Nelle letture attraverso il proxy REST WordPress, usa `pagination.next_query` sulla stessa route per proseguire con gli stessi filtri. Un risultato con `has_more` ancora vero richiede ulteriori pagine. Per `429` o `503` rispetta `retry_after_ms` quando presente. Il ritardo indica l'attesa del server e lascia la verifica di una scrittura al suo job originale.
