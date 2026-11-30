# Installazione e aggiornamento di RpSuite

RpSuite è composto da un plugin WordPress, un gateway HTTPS con OAuth, un agente Windows, un'estensione Chrome e due plugin privati ChatGPT. Usa gli artefatti della stessa build per ogni componente.

## 1. Preparare gli artefatti

Per partire dal repository, clona `RpSystemAg/RpSuite` con un account abilitato. Il plugin richiede WordPress 6.5 o successivo e PHP 8.3 o successivo, come dichiarato nell'header. WooCommerce serve per le operazioni di commercio. Per compilazione e controlli locali servono Python 3.12+, Node.js 24 e PHP 8.3+.

```console
git clone https://github.com/RpSystemAg/RpSuite.git
cd RpSuite
python tools/check.py
python tools/release.py --output dist
```

Questo genera lo ZIP del plugin, lo ZIP Chrome e `SHA256SUMS.txt`. Per produrre il payload Windows è necessaria una base Windows approvata con runtime, launcher e Native Host. Il programma di build ne valida il manifest e gli hash prima di integrare il codice del repository.

```console
python tools/release.py --output dist --windows-base "percorso/al/payload-windows-verificato.zip"
```

La procedura con Inno Setup e i requisiti di firma sono nella [guida di rilascio](sviluppo-e-rilascio.md#windows-e-firma). Usa l'installer verificato della build coordinata per l'installazione Windows.

## 2. Installare WordPress e il gateway

1. Prima di un aggiornamento live, acquisisci un backup dei file e dello stato interessato e prova il ripristino tramite l'hosting. Controlla log e code in corso. Il rollback deve poter ripristinare soltanto il componente coinvolto, preservando ordini e sessioni.
2. In WordPress apri **Plugin → Aggiungi plugin → Carica plugin** e seleziona `RpSuite-WordPress-<versione>.zip`. Alla prima installazione attiva **RpSuite Unified Control Plane**. Per un aggiornamento usa la sostituzione in-place della cartella `rpsuite-unified-control`, quando esposta dal pannello o dal canale hosting già autorizzato. [Gestione plugin di WordPress](https://wordpress.org/documentation/article/manage-plugins/)
3. Verifica l'endpoint HTTPS effettivo del gateway e il collegamento con WordPress. Il codice sorgente del gateway è in [`standalone-gateway`](../apps/wordpress/rpsuite-unified-control/standalone-gateway/), nella cartella del plugin. Quando l'hosting pubblica una copia o una configurazione separata, aggiornala attraverso quel canale conservando endpoint OAuth, identità dell'installazione, stato privato e credenziali esistenti.

## 3. Installare Windows e Chrome

1. Esegui l'installer Windows corrispondente alla build verificata. L'installer registra il Native Messaging Host e fornisce la cartella `BrowserExtension` nell'installazione. Avvia Local e verifica la salute su `http://127.0.0.1:19487/health`.
2. Nel profilo Chrome scelto, apri `chrome://extensions`. Per la prima installazione da sorgente abilita **Modalità sviluppatore** e usa **Carica estensione non pacchettizzata** sulla cartella `BrowserExtension`. Per un aggiornamento usa **Ricarica** sulla stessa estensione e verifica in Local che sia connesso il nuovo worker. [Caricamento di un'estensione in Chrome](https://developer.chrome.com/docs/extensions/get-started/tutorial/hello-world)
3. Alla prima configurazione, usa il flusso di pairing del plugin WordPress con Local. Durante un aggiornamento conserva il pairing esistente e verifica il collegamento con il sito previsto. Playwright autonomo può operare in un contesto dedicato. Chrome serve per operare sulle schede del profilo autorizzato.

## 4. Collegare ChatGPT

RpConnector e RpSuite Personal sono plugin privati. Aprili con l'account e il workspace che hanno accesso ai plugin, completa **Connetti** quando richiesto e verifica `@RpConnector` nella chat operativa. Gli aggiornamenti applicano le skill agli stessi ID e preservano il collegamento OAuth. [Integrazione RpSuite con ChatGPT](../integrations/chatgpt/) · [Gestire gli account collegati in ChatGPT](https://help.openai.com/en/articles/20001494-connecting-and-managing-app-accounts-in-chatgpt)

## 5. Verificare l'installazione

- Apri homepage, una pagina prodotto, REST, carrello e checkout in una sessione di test. Fermati prima di ordini e pagamenti.
- Verifica le identità installate e il collegamento tra OAuth, gateway, WordPress, Local e Chrome. Prova `prstudio_health` in sola lettura attraverso RpConnector e conserva la ricevuta.
- Per il browser, apri una scheda di test, verifica URL e contenuto, poi acquisisci uno screenshot. Prova la digitazione attraverso `browser_type` su un campo innocuo e rileggi il valore.
- Per i job interrotti usa l'ID originale. Riconcilia gli effetti di una scrittura prima di inviarla una seconda volta.
- Se una nuova scrittura viene rifiutata con `prstudio_active_work_requires_verification`, segui la `next_action` di sola lettura. Il `job_id` identifica il nuovo tentativo, mentre `work_id` identifica il lavoro da ispezionare con `prstudio_recover` e `operation: work_status`. La rilettura conserva l'identità del lavoro anche dopo la chiusura automatica. Un errore di capacità del gateway si ispeziona con `gateway.capacity.inspect`. Un Bearer scaduto richiede il rinnovo OAuth e una risposta `temporarily_unavailable` richiede di attendere il ripristino del servizio.
- Per un aggiornamento massivo dei prodotti WooCommerce, passa un elenco esplicito di `product_ids` con `changes`, oppure `items` con ID e campi per prodotto. Per `tax_class` passa lo slug esistente oppure `standard`. Controlla `verified` e, per ogni prodotto, `verified_fields` e `mismatched_fields`. `processed` conta le schede esaminate, `updated` le schede con almeno un cambiamento rilevato e `already_matching` le schede che avevano già i valori richiesti.
- Nelle letture attraverso il proxy REST WordPress, usa `pagination.next_query` sulla stessa route per proseguire con gli stessi filtri. Un risultato con `has_more` ancora vero richiede ulteriori pagine. Per `429` o `503` rispetta `retry_after_ms` quando presente. Il ritardo indica l'attesa del server e lascia la verifica di una scrittura al suo job originale.
