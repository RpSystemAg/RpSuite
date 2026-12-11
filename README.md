# RpSuite

Scarica l'intera cartella da **Code → Download ZIP**. La distribuzione espone sempre queste voci nella cartella principale.

Se parti da zero, segui la [guida di prima installazione con screenshot](https://github.com/RpSystemAg/RpSuite/blob/74cdab1359c0330344c21e3b105d24ae21c8235c/docs/prima-installazione-illustrata.md).

| File o cartella | Uso |
|---|---|
| `Dipendenze/` | Runtime Windows, Native Host, sorgenti della build, checksum e aggiornamento per Program Files. |
| `Setup.exe` | Installa o aggiorna Local nel profilo Windows dell'utente. |
| `RpSuite-WordPress.zip` | Installa il plugin WordPress con il gateway incluso. |
| `BrowserExtension/` | Cartella dell'estensione da caricare nel profilo Chrome. |
| `RpConnector-ChatGPT.zip` | Pacchetto di partenza per il generatore ChatGPT. Configuralo per il tuo sito prima di caricarlo. |
| `RpSuite-Local.exe` | Avvia il launcher dalla cartella estratta. |

`Dipendenze/RELEASE-SOURCE.txt` identifica il commit della distribuzione. `Dipendenze/SHA256SUMS.txt` contiene gli hash dei file. I [sorgenti e i test esatti della distribuzione](https://github.com/RpSystemAg/RpSuite/blob/RpConnectorSystem/Dipendenze/RpSuite-sorgenti-rebuilt.51.zip) sono inclusi nella stessa pagina, dentro Dipendenze.

## Regola di pubblicazione e manutenzione

La sola pagina pubblica di riferimento e consegna è [RpSuite](https://github.com/RpSystemAg/RpSuite), sul branch predefinito `RpConnectorSystem`. Questa regola vale per ChatGPT, Codex e ogni altro collaboratore. Non pubblicare aggiornamenti su branch secondari e non aprire pull request per le consegne. I branch e worktree locali servono soltanto per sviluppare e testare in isolamento.

Mantieni invariata la radice della distribuzione: `.github/`, `BrowserExtension/`, `Dipendenze/`, `.gitattributes`, `LICENSE`, `README.md`, `RpConnector-ChatGPT.zip`, `RpSuite-Local.exe`, `RpSuite-WordPress.zip`, `Setup.exe`. Aggiorna i pacchetti nelle posizioni esistenti, preservando compatibilità, sicurezza, checksum e verifiche funzionali. I sorgenti esatti devono essere raggiungibili dalla storia della distribuzione, inclusi nell'archivio sorgenti esistente in Dipendenze e identificati da `Dipendenze/RELEASE-SOURCE.txt`. Il commit di consegna deve avere come genitori la precedente distribuzione e, se necessario, il commit sorgente verificato. Non importare la radice sorgente nella radice pubblica. Rigenera i metadati e i checksum ad ogni nuova build.

Prima della consegna esegui i test pertinenti e verifica build, manifest e layout. Per la verifica remota pre-pubblicazione usa un tag tecnico temporaneo `rpsuite-verify-<identificativo>` sul commit candidato, non un branch remoto. Attendi il successo effettivo dei controlli Distribution checks (layout e installazione Windows) sullo stesso SHA; poi pubblica quel commit con push fast-forward sul branch predefinito e rimuovi il tag tecnico dopo la verifica. Non disabilitare controlli, non usare force push e non cancellare storia. La consegna è completa solo dopo il riscontro della pagina predefinita e dei risultati CI; il lavoro non ancora pubblicato non è una consegna.

## Copertura funzionale

Apri [Distribution checks](https://github.com/RpSystemAg/RpSuite/actions/workflows/distribution.yml?query=branch%3ARpConnectorSystem) e seleziona l'esecuzione relativa alla distribuzione che stai usando. Il job `functional-coverage` pubblica un riepilogo per componente e l'artefatto `rpsuite-functional-coverage` con inventario dei file, matrice dei requisiti e risultati delle prove. Il report identifica il commit della distribuzione, il sorgente attestato e il digest del manifest.

Nel report `passed` indica una prova riuscita nell'ambiente specificato, `failed` una prova fallita, `blocked` una verifica in attesa di ambiente o accettazione e `uncovered` un obbligo ancora senza prova funzionale. I risultati Windows provengono dal job di installazione della stessa esecuzione. Le fixture OAuth e WordPress usano dati sintetici.

Il job `windows-system` esegue un flusso su WordPress, WooCommerce e Local della distribuzione con un database temporaneo e una sessione Chromium dedicata. L'artefatto `rpsuite-system-acceptance` conserva le ricevute e il risultato del flusso. Le istruzioni per riprodurlo si trovano in `docs/functional-coverage.md` dentro l'archivio sorgenti.

Per verificare l'accettazione integrale, avvia **Run workflow** con `require_complete`. Il job fallisce se restano lacune e pubblica comunque il report. Il risultato di accettazione si applica al commit esaminato.

## Windows e Chrome

Se hai già RpSuite in `C:\Program Files\RpSuite`, usa `Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe`. L'aggiornamento può riparare anche un'installazione incompleta se riconosce i binari rimasti e la registrazione Native Messaging. Conserva la configurazione e la registrazione del browser. Prima di aggiornare controlla i job in corso e prepara il rollback.

Per una prima installazione su **Windows x64**, estrai l'intero ZIP ed esegui `Setup.exe`. Verifica gli hash e lo stato Authenticode prima di eseguire il setup. Per verificare la provenienza GitHub del file puoi usare `gh attestation verify .\Setup.exe --repo RpSystemAg/RpSuite`.

Setup arresta prima i processi Local appartenenti all'utente e recupera anche i runtime rimasti dopo una disinstallazione precedente. La nuova disinstallazione arresta Local prima di rimuovere i file, elimina i componenti installati e rimuove soltanto la registrazione Native Messaging appartenente all'installazione. La disinstallazione interattiva offre anche la rimozione della configurazione, dell’associazione WordPress e dello stato locale (incluso quello condiviso con la versione portatile). Per la disinstallazione silenziosa completa dello stato aggiungi /PURGELOCALSTATE. Lo spazio di lavoro personale viene sempre conservato; gli aggiornamenti mantengono configurazione e associazione.

Avvia Local. Nel tuo profilo Chrome apri `chrome://extensions`, abilita **Modalità sviluppatore** e seleziona **Carica estensione non pacchettizzata** sulla cartella `BrowserExtension`. Per un aggiornamento ricarica l'estensione dalla stessa cartella. In [Local](http://127.0.0.1:19487/health) controlla che `browser_bridge.connected_sessions` sia maggiore di zero. Lo ZIP con `WebStore` nel nome, in `Dipendenze`, è il pacchetto da caricare nel portale sviluppatori Chrome.

## WordPress e gateway

Su un negozio attivo servono il backup mirato dei componenti e una prova di ripristino tramite un accesso hosting indipendente. Verifica le code prima della sostituzione in-place e prova il checkout senza creare ordini o effettuare pagamenti. Applica la [guida coordinata](https://github.com/RpSystemAg/RpSuite/blob/74cdab1359c0330344c21e3b105d24ae21c8235c/docs/installazione.md) per collegare e verificare anche ChatGPT.

## ChatGPT web

1. In WordPress apri **Strumenti → PR STUDIO → Collegamenti** e scegli **Copia indirizzo** nella sezione ChatGPT.
2. Apri `Dipendenze/Configura-RpConnector-ChatGPT.cmd`, incolla l'indirizzo e genera `RpConnector-ChatGPT-Collegato.zip`.
3. Carica lo ZIP **Collegato** in [ChatGPT → Plugin → Aggiungi](https://chatgpt.com/plugins), installalo e completa OAuth su WordPress. In una nuova chat seleziona il plugin con `@` e prova `prstudio_health`.

Se i tool non compaiono, collega l'indirizzo da **Aggiungi un server MCP personalizzato**. La [guida ChatGPT web](https://github.com/RpSystemAg/RpSuite/blob/74cdab1359c0330344c21e3b105d24ae21c8235c/integrations/chatgpt/INSTALLAZIONE-WEB.md) mostra anche questo percorso e come riconoscere `not_installed`.

## Licenze

I sorgenti Windows, Chrome e dei connettori sono sotto [licenza MIT](https://github.com/RpSystemAg/RpSuite/blob/74cdab1359c0330344c21e3b105d24ae21c8235c/LICENSE). Il [plugin WordPress e il gateway incluso](https://github.com/RpSystemAg/RpSuite/blob/74cdab1359c0330344c21e3b105d24ae21c8235c/apps/wordpress/rpsuite-unified-control/LICENSE.txt) mantengono GPL-2.0-or-later. Le dipendenze di terze parti mantengono le proprie licenze.
