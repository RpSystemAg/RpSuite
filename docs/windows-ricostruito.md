# RpSuite Local per Windows

La build `3.1.0.83-rebuilt.20` usa il launcher e l’agente del repository, Python 3.15.2, Playwright 1.65.2 e un nuovo Native Host compilabile dai sorgenti.

L’installer copia i file in `%LOCALAPPDATA%\Programs\RpSuite Local` e registra il Native Host per Chrome e Edge per l’utente corrente. Dal menu Start apri **RpSuite Local**. Il pulsante per Chrome copia negli appunti il percorso della cartella `BrowserExtension`. Da `chrome://extensions`, abilita **Modalità sviluppatore** e usa **Carica estensione non pacchettizzata** con quella cartella.

Il pacchetto WordPress si trova anche in `Resources\RpSuite-WordPress.zip` nella cartella d’installazione. Per associare un sito, segui la [guida d’installazione](installazione.md). Il launcher cerca lo stato in `%LOCALAPPDATA%\RpSuite\M11-Isolated`. L’installer lascia quella cartella disponibile anche dopo la disinstallazione.

## Cartella RpConnectorSystem

La distribuzione sul desktop e nel ramo GitHub `RpConnectorSystem` espone `Setup.exe`, `RpSuite-Local.exe`, `RpSuite-WordPress.zip`, `BrowserExtension` e `Dipendenze`. Su un nuovo PC, esegui `Setup.exe` per installare Local e registrare il collegamento con Chrome ed Edge. Il launcher usa `Dipendenze` per runtime, agente, Native Host e risorse interne. Il manifest Native Messaging della distribuzione sul desktop è `Dipendenze\native-host\com.rpsuite.browser_bridge.json`. Dopo uno spostamento della cartella, aggiorna i riferimenti a quel manifest nel registro di Windows se erano configurati per puntare alla distribuzione sul desktop.

Se il registro punta già a una distribuzione `RpConnectorSystem` valida, il setup conserva quel collegamento. Per la paginazione dello snapshot DOM autonomo riusa `next_arguments`, incluso `expected_fingerprint`. Se ricevi `snapshot_changed`, riparti dalla prima pagina. L’osservazione Playwright prova a consegnare il PNG tramite l’archivio privato di WordPress. Il risultato indica `local_file` quando il trasferimento fallisce o l’immagine supera il limite di 6 MiB.

Le operazioni desktop UI Automation e le richieste con `shell_name: powershell` usano il motore Windows PowerShell 5.1 caricato da `RpSuite-Local.exe` nella propria sessione. L’installazione usa la libreria già presente in Windows. Per una sessione in più passaggi, apri un processo gestito con `shell_name: powershell`, invia i comandi attraverso lo stesso identificativo di processo e leggi i flussi di uscita con il relativo offset.

## Rapporti di crawl

Per salvare il rapporto di `browser.crawl.links`, usa `prstudio_command` con `operation_kind` impostato su `tool`, `domain` ed `entity` su `browser` e `export_json: true` dentro `args`, insieme a `url` e ai limiti di scansione. Il browser salva i file nella propria cartella Download, sotto `RpSuite-Crawl`, e restituisce percorsi, byte e SHA-256. Se `concatenate_in_order` è vero, ricomponi il JSON concatenando i byte dei file nell’ordine restituito. `inline_complete` indica se il risultato integrale rientra nella risposta MCP. `partial`, `edges_truncated` e `discovered_truncated` indicano i limiti della scansione.

## Ricompilare

Usa Windows x64 con .NET Framework 4.8, Python con pip e Inno Setup 6.7.4. Il compilatore usato per questa build è `tasks\net472\csc.exe` del pacchetto [Microsoft.Net.Compilers.Toolset 4.14.0](https://www.nuget.org/packages/Microsoft.Net.Compilers.Toolset/4.14.0). Scarica l’archivio Windows embeddable x64 di [Python 3.15.2](https://www.python.org/downloads/release/python-3152/).

```powershell
npm ci --ignore-scripts --prefix tools/playwright-driver
python -m pip --isolated download --require-hashes --only-binary=:all: --platform win_amd64 --python-version 3.15 --abi cp315 --dest wheels -r apps/windows/install/requirements-win-x64.txt
python tools/build_windows_rebuilt.py --csc <csc.exe> --iscc <ISCC.exe> --python-zip <python-3.15.2-embed-amd64.zip> --wheels wheels --output dist --staging <cartella-nuova>
```

La ricetta di build controlla l’hash del runtime e la corrispondenza dell’ID Chrome, poi compila i due eseguibili e genera l’inventario SHA-256 del payload. Per un collaudo del ponte con l’agente avviato e senza un sito associato, esegui `tests/integration/test_rebuilt_native_host.py` indicando la cartella d’installazione. Per provare anche il browser, passa il percorso di Chrome for Testing a `--chrome` e una cartella per un nuovo profilo di prova a `--profile`. Usa il Python incluso nell’installazione per avere Playwright.

Per produrre anche la cartella a cinque elementi, aggiungi `--portable <nuova-cartella-esterna>` al comando di build. Eseguilo da un checkout Git pulito con le directory di staging e output fuori dal checkout. La build verifica gli hash pubblicati delle dipendenze Windows prima dell’installazione e include i sorgenti del checkout nella distribuzione.

Il driver Playwright mantiene l’API Python 1.65.2 e usa una ricompilazione della sola libreria di utilità Playwright Core 1.65.1. Il lockfile npm corregge le versioni di Hono, del suo adattatore Node, di ip-address e di minimatch. Il build verifica le esportazioni del modulo e rigenera le notifiche di licenza e gli hash dei due file modificati nel RECORD di Playwright.
