# RpSuite Local per Windows

Questa distribuzione è sperimentale, con deroga una tantum del 2026-12-11 alla sola completezza della copertura funzionale. I gate di sicurezza e installazione non sono derogati.

La build `3.1.0.83-rebuilt.58` usa il launcher e l’agente del repository, Python 3.15.2, Playwright 1.65.3 e il Native Host compilabile dai sorgenti. Il campo `release_version` di `/health` e `local.status` identifica la build in esecuzione. Il setup riporta **RpSystem** come editore e usa il monogramma RP del launcher.

L’installer copia i file in `%LOCALAPPDATA%\Programs\RpSuite Local` e registra il Native Host per Chrome e Edge per l’utente corrente. Dal menu Start apri **RpSuite Local**. Il pulsante per Chrome copia negli appunti il percorso della cartella `BrowserExtension`. Da `chrome://extensions`, abilita **Modalità sviluppatore** e usa **Carica estensione non pacchettizzata** con quella cartella.

La build include un setup separato per l'installazione 3.1.0.83 registrata in `C:\Program Files\RpSuite`. L'aggiornamento mantiene l'identità di installazione originale e sostituisce i file del pacchetto in-place. Il file `agent-config.json`, lo stato nel profilo utente e il percorso del manifest Native Messaging restano disponibili. Il controllo preliminare riconosce sia il vecchio formato dell'inventario sia quello delle build ricostruite. Il workflow Windows collauda questo percorso con un profilo temporaneo e un agente in esecuzione.

Il pacchetto WordPress si trova anche in `Resources\RpSuite-WordPress.zip` nella cartella d’installazione. Per associare un sito, segui la [guida d’installazione](installazione.md). Il launcher cerca lo stato in `%LOCALAPPDATA%\RpSuite\M11-Isolated`. L’installer lascia quella cartella disponibile anche dopo la disinstallazione.

## Cartella RpConnectorSystem

La distribuzione sul desktop e nel ramo GitHub `RpConnectorSystem` espone `Setup.exe`, `RpSuite-Local.exe`, `RpSuite-WordPress.zip`, `BrowserExtension` e `Dipendenze`. Su un nuovo PC, esegui `Setup.exe` per installare Local e registrare il collegamento con Chrome ed Edge. Il launcher usa `Dipendenze` per runtime, agente, Native Host e risorse interne. Il manifest Native Messaging della distribuzione sul desktop è `Dipendenze\native-host\com.rpsuite.browser_bridge.json`. Dopo uno spostamento della cartella, aggiorna i riferimenti a quel manifest nel registro di Windows se erano configurati per puntare alla distribuzione sul desktop.

## Ripresa automatica nelle chat di ChatGPT

Dalla versione 2.0.25 l’estensione segue le chat nelle quali selezioni `@RpConnector`. Considera la lunghezza del testo visibile, i turni dell’utente e la durata della risposta. Quando una conversazione attiva supera 36.000 caratteri visibili, raggiunge 18 turni dell’utente o la stessa risposta risulta in corso da sette minuti, attende che il compositore sia libero. Le soglie sono stime locali. ChatGPT gestisce la propria finestra di contesto.

L’estensione chiede alla chat corrente un checkpoint breve. Con lavoro ancora aperto, apre una scheda in modalità **Chat** con la sessione del browser, seleziona l’app RpConnector e invia il mandato e i riferimenti a job e lavori. La nuova chat verifica con il gateway proprietà, ricevute ed effetti prima di riprendere. Se ChatGPT mostra di aver raggiunto il limite prima del checkpoint, la nuova chat parte da una riconciliazione in sola lettura.

Il passaggio usa il compositore del sito e la connessione già associata a RpConnector. Se ChatGPT richiede di ricollegare l’app, mostra il relativo stato nel pannello dell’estensione. **Ripresa in Chat** mostra anche l’esito di consegna e il link alla nuova chat.

Se il registro punta già a una distribuzione `RpConnectorSystem` valida, il setup conserva quel collegamento. Per la paginazione dello snapshot DOM autonomo riusa `next_arguments`, incluso `expected_fingerprint`. Se ricevi `snapshot_changed`, riparti dalla prima pagina. L’osservazione Playwright prova a consegnare il PNG tramite l’archivio privato di WordPress. Il risultato indica `local_file` quando il trasferimento fallisce o l’immagine supera il limite di 6 MiB.

Le operazioni desktop UI Automation e le richieste con `shell_name: powershell` usano il motore Windows PowerShell 5.1 caricato da `RpSuite-Local.exe` nella propria sessione. L’installazione usa la libreria già presente in Windows. Per una sessione in più passaggi, apri un processo gestito con `shell_name: powershell`, invia i comandi attraverso lo stesso identificativo di processo e leggi i flussi di uscita con il relativo offset.

La ricevuta di `local.process.start` conferma l'avvio e restituisce il `process_id`. Usa `local.process.status` per verificare lo stato del figlio. Per leggere tutto il flusso di uscita, segui `next_arguments` di `local.process.read` finché hai raggiunto il termine del flusso. In un processo ancora in esecuzione possono aggiungersi altri byte allo stesso offset. Anche `local.archive.inspect` espone `next_arguments` per continuare l'elenco dei file di un archivio.

## Rapporti di crawl

Per salvare il rapporto di `browser.crawl.links`, usa `prstudio_command` con `operation_kind` impostato su `tool`, `domain` ed `entity` su `browser` e `export_json: true` dentro `args`, insieme a `url` e ai limiti di scansione. Il browser salva i file nella propria cartella Download, sotto `RpSuite-Crawl`, e restituisce percorsi, byte e SHA-256. Se `concatenate_in_order` è vero, ricomponi il JSON concatenando i byte dei file nell’ordine restituito. `inline_complete` indica se il risultato integrale rientra nella risposta MCP. `partial`, `edges_truncated` e `discovered_truncated` indicano i limiti della scansione.

## Letture di file via connettore

Per `local.fs.read`, riusa `next_arguments` per la pagina successiva. Il cursore comprende `expected_sha256` e il Local interrompe la lettura se il file è cambiato. Ogni pagina espone il proprio hash e il numero effettivo di byte. Le pagine via WordPress sono limitate a 24 KiB di testo o 32 KiB di dati binari in Base64.

## Archivi 7z

Il runtime include il programma autonomo 7-Zip 26.06 x64 in runtime/tools/7zip, con licenze e sorgente upstream. La creazione e l'estrazione 7z controllano nomi, collisioni, limiti di byte e hash SHA-256 dei singoli file; i risultati restano non verificati se l'evidenza esatta manca. Gli archivi solidi di terze parti possono richiedere più tempo per le letture per membro. La build usa archivi non solidi per contenere questo costo.

## Ricompilare

Usa Windows x64 con .NET Framework 4.8, Python con pip e Inno Setup 6.7.4. Il compilatore usato per questa build è `tasks\net472\csc.exe` del pacchetto [Microsoft.Net.Compilers.Toolset 4.14.0](https://www.nuget.org/packages/Microsoft.Net.Compilers.Toolset/4.14.0). Scarica l’archivio Windows embeddable x64 di [Python 3.15.2](https://www.python.org/downloads/release/python-3152/). Scarica anche 7zr.exe, 7z2606-extra.7z e 7z2606-src.7z dalla [release 7-Zip 26.06](https://github.com/ip7z/7zip/releases/tag/26.06) in una cartella separata; il builder confronta gli SHA-256 pubblicati e copia il binario x64 verificato senza installazioni globali.

```powershell
npm ci --ignore-scripts --prefix tools/playwright-driver
python -m pip --isolated download --require-hashes --only-binary=:all: --platform win_amd64 --python-version 3.15 --abi cp315 --dest wheels -r apps/windows/install/requirements-win-x64.txt
python tools/build_windows_rebuilt.py --csc <csc.exe> --iscc <ISCC.exe> --python-zip <python-3.15.2-embed-amd64.zip> --sevenzip <cartella-download-7zip> --wheels wheels --output dist --staging <cartella-nuova>
```

La ricetta di build controlla l’hash del runtime e la corrispondenza dell’ID Chrome, poi compila i due eseguibili e genera l’inventario SHA-256 del payload. Per un collaudo del ponte con l’agente avviato e senza un sito associato, esegui `tests/integration/test_rebuilt_native_host.py` indicando la cartella d’installazione. Per provare anche il browser, passa il percorso di Chrome for Testing a `--chrome` e una cartella per un nuovo profilo di prova a `--profile`. Usa il Python incluso nell’installazione per avere Playwright.

Per produrre anche la cartella a cinque elementi, aggiungi `--portable <nuova-cartella-esterna>` al comando di build. Eseguilo da un checkout Git pulito con le directory di staging e output fuori dal checkout. La build verifica gli hash pubblicati delle dipendenze Windows prima dell’installazione e include i sorgenti del checkout nella distribuzione.

Per una distribuzione firmata, passa `--sign-command` con il comando Sign Tool di Inno Setup e il segnaposto `$f`. Il compilatore applica lo stesso firmatario a entrambi i setup e ai disinstallatori. Controlla la firma Authenticode e il firmatario atteso dei file pubblicati dopo la build.

Il driver Playwright usa il pacchetto Python 1.65.3 e ricompila la libreria di utilità con le dipendenze del lockfile npm. Il build verifica le esportazioni del modulo e aggiorna le notifiche di licenza e gli hash dei file modificati nel RECORD di Playwright. L'avvio usa percorsi Win32 estesi per i moduli nativi inclusi e indica a Windows il percorso esatto dell'eseguibile Node.js. Il collaudo copia il runtime in un percorso lungo con caratteri accentati e usa Chromium per digitare testo e acquisire un'immagine.

Il build applica correzioni mirate al bundle Playwright Core verificato e alle dipendenze JavaScript. Le tracce conservano le risorse HTTP, HTTPS, blob e le immagini raster inline. Il launcher Electron Windows passa gli argomenti direttamente all'eseguibile. Il parser INI rifiuta i segmenti riservati e applica le opzioni annidate a nuovi oggetti, preservando gli array. I valori usati negli script browser e nel codice generato da Zod vengono codificati come dati, inclusi i caratteri significativi per HTML e i separatori Unicode. I collaudi verificano le opzioni INI, la validazione Zod, il binding browser e gli URL salvati nello snapshot di una traccia.

## Connessione OAuth e ripresa (rebuilt.24)

Dopo un consenso amministratore esplicito, un client che dichiara il grant refresh_token riceve una connessione rinnovabile con gli stessi scope, anche quando non richiede offline_access. I grant ancora validi non vengono eliminati per far spazio a nuove connessioni. La revoca rimane efficace. Un access token storico privo di refresh token non puo essere trasformato dal browser in una nuova autorizzazione. L’estensione conserva il passaggio per 24 ore durante una richiesta di autorizzazione della piattaforma; dopo la riconnessione verifica identita, scheda e messaggio gia inviato. Non simula il consenso e non reinvia messaggi gia consegnati.

## Verifica pre-installazione (rebuilt.25)

Le letture Local conservano caratteri UTF-8 anche con pagine di un byte; una pagina può avanzare fino a completare il carattere. Hash della pagina e del file riferiti allo stesso handle, errore esplicito se il file cambia durante la lettura. I batch mantengono gli esiti per singolo file. Le route local.process.read, local.process.status e local.process.list non vengono più confuse. Per comandi Windows complessi fornire argv esplicito o il contratto PowerShell. Le richieste dirette WordPress note non caricano tutto il catalogo enterprise solo per risolvere la definizione. La proiezione metadata viene rigenerata e confrontata dal controllo workflow_index.

### Rebuilt.26
Compact command routes; native read-only PDF/DOCX/XLSX via local.analysis.file; pinned parser dependencies; targeted driver security updates. PDF: offset page (zero-based), text_offset character. DOCX: offset character. XLSX: sheet, offset row, column_start, column_limit, data_only (cached values). Continue using returned offsets and expected_sha256. No OCR, rendering, formula recalculation or document writing. Parser subprocess timeout: 25 s. Legacy Office formats are explicitly unsupported.

Il setup per utente registra l'avvio automatico di RpSuite nel registro dell'utente corrente. Sostituisce il vecchio percorso Program Files solo se il launcher storico non esiste; una registrazione estranea o attiva non viene sovrascritta. La disinstallazione rimuove soltanto la propria registrazione.

### Browser isolato: contratto operativo MCP

Usare `prstudio_command` con `operation: local.playwright.launch`. Conservare entrambi i riferimenti restituiti: `local_browser_ref` e `local_agent_device_id`, da passare in `args` a ogni operazione successiva. Le operazioni esatte sono `local.playwright.navigate`, `local.playwright.observe`, `local.playwright.fill`, `local.playwright.click`, `local.playwright.press`, `local.playwright.close`. Per `observe` impostare `read_only: true`.

Per `fill` specificare un selettore univoco (o un locator role/name/text) e `value`. Per `click` o `press` specificare il bersaglio e, per poter attestare l'effetto, una postcondizione testuale esatta: `args.postcondition = {"selector":"#status","text":"Salvato"}`; per `press` indicare anche `key`. La postcondizione deve diventare vera dopo l'azione: un testo già presente non è prova di un nuovo effetto. L'assenza di evidenza produce un esito non verificato, non autorizza la ripetizione del comando. Leggere lo stato effettivo prima di un nuovo tentativo. Una ricevuta DOM non certifica la persistenza lato server, che deve essere verificata separatamente quando richiesta.

Seguire sempre `next_action` sullo stesso job/task e rispettare `poll_after_ms` e l'eventuale `error.retry_at`.
