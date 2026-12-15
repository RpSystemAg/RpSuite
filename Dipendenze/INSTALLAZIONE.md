# RpSuite — installazione di RpConnector e dell’estensione

> Per un aggiornamento verifica provenienza, SHA-256 e ricevute QA del ramo ufficiale. L’attestazione della sorgente identifica il contenuto dei pacchetti e il gate di rilascio conferma quando sono qualificati per l’installazione.

## Gateway RpConnector autonomo

ChatGPT si collega via OAuth al gateway HTTPS RpConnector. L’estensione Chrome o Edge si associa allo stesso gateway. Il gateway autonomo gestisce coda, risultati e artefatti browser. Per mantenere accesso al browser anche durante un guasto dell’hosting WordPress, usa un host indipendente dal sito.

1. Estrai `Dipendenze/RpConnector-Gateway.zip` e pubblica il contenuto di `standalone-gateway` sull’host PHP con HTTPS. Usa una cartella privata distinta dalla radice web e imposta `RPSUITE_GATEWAY_STATE_DIR` con il suo percorso assoluto sia per il server sia per la CLI.
2. Esegui `php provision-resident-gateway.php init --public-url=https://gateway.example/index.php --document-root=/percorso/pubblico`. Instrada `/.well-known/oauth-authorization-server` e `/.well-known/oauth-protected-resource` allo stesso `index.php`, preservando il percorso originale.
3. Esegui `php provision-resident-gateway.php approval --document-root=/percorso/pubblico` prima del consenso OAuth in ChatGPT. Imposta come server MCP lo stesso URL HTTPS e usa il codice monouso nella pagina di autorizzazione.
4. In ChatGPT chiama `prstudio_command(operation="browser.pairing.create")`. Incolla nell’estensione l’endpoint e il codice restituiti, poi usa `browser.devices` e il `device_id` per indirizzare i job browser. Segui sempre il `job_id` originale fino all’esito.
5. Se serve anche WordPress, configura sul gateway `RPSUITE_WORDPRESS_MCP_URL` con l’endpoint MCP HTTPS del sito e `RPSUITE_WORDPRESS_BRIDGE_SECRET` con la chiave di firma del gateway installato sul sito. La separazione delle credenziali mantiene indipendente OAuth di RpConnector. La modalità precedente di pairing WordPress resta descritta qui sotto.

Per leggere una sitemap, usa `prstudio_command` con `operation=browser_sitemap_crawl`, `read_only=true`, `args.device_id` e `args.url`. Leggi il risultato del job originale con `prstudio_job` e segui `next_action` per ogni pagina. Verifica che il conteggio degli URL unici coincida con `total`, che il fingerprint resti uguale su tutte le pagine e che `inventory_complete` sia vero. In caso di `SITEMAP_SNAPSHOT_CHANGED`, ricomincia da offset zero. La richiesta non invia credenziali e richiede l’URL finale della sitemap, senza redirect. Per gli URL segnalati da Semrush serve una verifica individuale del loro stato HTTP.

Per una sessione ospite, abilita l'accesso in incognito o InPrivate nei dettagli dell'estensione nel profilo dedicato al lavoro. Con tutte le altre finestre private chiuse, usa `browser_guest_open` con `device_id`, `url` e una `idempotency_key`. Conserva `device_id`, `context_id` e `tab_id` nelle operazioni successive. `browser_guest_close` richiede il dispositivo e il contesto originali. Il browser gestisce cookie e storage privati. Il contesto dura fino alla chiusura del browser e supporta un solo lavoro ospite per profilo.

## Connessioni WordPress precedenti

1. Scarica i pacchetti dal ramo ufficiale `RpConnectorSystem` e verifica gli SHA-256 e le ricevute QA del commit.
2. Esegui backup e verifica dei job attivi prima di aggiornare WordPress. Installa `RpSuite-WordPress.zip` da Plugin → Aggiungi plugin → Carica plugin.
3. Nel profilo Chrome autorizzato apri `chrome://extensions`, abilita la modalità sviluppatore e carica la cartella `BrowserExtension`, oppure usa il canale Web Store quando pubblicato.
4. In WordPress apri Strumenti → PR STUDIO → Collegamenti. Copia l'indirizzo e genera un codice pairing temporaneo. Inseriscili nell'estensione e verifica il sito associato.
5. In ChatGPT configura il server MCP HTTPS con OAuth oppure usa lo ZIP RpConnector configurato per il sito. Il generatore Python è facoltativo e usa un interprete Python 3 già disponibile, non incluso nella suite.
6. Verifica `prstudio_health`, apertura di una scheda di prova autorizzata, lettura DOM, screenshot, ricevuta del task e assenza di richieste native. Non ripetere scritture incerte: riconcilia l'effetto con l'ID originale.

Per le installazioni esistenti, preservare dati, sessioni e ricevute prima del ritiro del precedente componente. La cancellazione dal repository non disinstalla programmi già presenti sui PC.

## Stato e tracciabilità

Sorgenti modificabili: `Dipendenze/Sorgenti`. Le versioni precedenti sono recuperabili dalla cronologia Git, non dalla distribuzione corrente. `Dipendenze/RELEASE-SOURCE.txt` identifica il commit sorgente esatto dei pacchetti ripristinati; non attesta una release approvata. Il completamento della bonifica, il collaudo e l'adeguamento dei gate sono obbligatori.
