# RpSuite

Scarica l'intera cartella da **Code → Download ZIP**. La distribuzione espone sempre queste voci nella cartella principale.

Se parti da zero, segui la [guida di prima installazione con screenshot](https://github.com/RpSystemAg/RpSuite/blob/main/docs/prima-installazione-illustrata.md).

| File o cartella | Uso |
|---|---|
| `Dipendenze/` | Runtime Windows, Native Host, sorgenti della build, checksum e aggiornamento per Program Files. |
| `Setup.exe` | Installa o aggiorna Local nel profilo Windows dell'utente. |
| `RpSuite-WordPress.zip` | Installa il plugin WordPress con il gateway incluso. |
| `BrowserExtension/` | Cartella dell'estensione da caricare nel profilo Chrome. |
| `RpConnector-ChatGPT.zip` | Pacchetto di partenza per il generatore ChatGPT. Configuralo per il tuo sito prima di caricarlo. |
| `RpSuite-Local.exe` | Avvia il launcher dalla cartella estratta. |

`Dipendenze/RELEASE-SOURCE.txt` identifica il commit della distribuzione. `Dipendenze/SHA256SUMS.txt` contiene gli hash dei file. I [sorgenti e i test sono su main](https://github.com/RpSystemAg/RpSuite/tree/main).

## Windows e Chrome

Se hai già RpSuite in `C:\Program Files\RpSuite`, usa `Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe`. L'aggiornamento può riparare anche un'installazione incompleta se riconosce i binari rimasti e la registrazione Native Messaging. Conserva la configurazione e la registrazione del browser. Prima di aggiornare controlla i job in corso e prepara il rollback.

Per una prima installazione su **Windows x64**, estrai l'intero ZIP ed esegui `Setup.exe`. Verifica gli hash e lo stato Authenticode prima di eseguire il setup. Per verificare la provenienza GitHub del file puoi usare `gh attestation verify .\Setup.exe --repo RpSystemAg/RpSuite`.

Avvia Local. Nel tuo profilo Chrome apri `chrome://extensions`, abilita **Modalità sviluppatore** e seleziona **Carica estensione non pacchettizzata** sulla cartella `BrowserExtension`. Per un aggiornamento ricarica l'estensione dalla stessa cartella. In [Local](http://127.0.0.1:19487/health) controlla che `browser_bridge.connected_sessions` sia maggiore di zero. Lo ZIP con `WebStore` nel nome, in `Dipendenze`, è il pacchetto da caricare nel portale sviluppatori Chrome.

## WordPress e gateway

Su un negozio attivo servono il backup mirato dei componenti e una prova di ripristino tramite un accesso hosting indipendente. Verifica le code prima della sostituzione in-place e prova il checkout senza creare ordini o effettuare pagamenti. Applica la [guida coordinata](https://github.com/RpSystemAg/RpSuite/blob/main/docs/installazione.md) per collegare e verificare anche ChatGPT.

## ChatGPT web

1. In WordPress apri **Strumenti → PR STUDIO → Collegamenti** e scegli **Copia indirizzo** nella sezione ChatGPT.
2. Apri `Dipendenze/Configura-RpConnector-ChatGPT.cmd`, incolla l'indirizzo e genera `RpConnector-ChatGPT-Collegato.zip`.
3. Carica lo ZIP **Collegato** in [ChatGPT → Plugin → Aggiungi](https://chatgpt.com/plugins), installalo e completa OAuth su WordPress. In una nuova chat seleziona il plugin con `@` e prova `prstudio_health`.

Se i tool non compaiono, collega l'indirizzo da **Aggiungi un server MCP personalizzato**. La [guida ChatGPT web](https://github.com/RpSystemAg/RpSuite/blob/main/integrations/chatgpt/INSTALLAZIONE-WEB.md) mostra anche questo percorso e come riconoscere `not_installed`.

## Licenze

I sorgenti Windows, Chrome e dei connettori sono sotto [licenza MIT](https://github.com/RpSystemAg/RpSuite/blob/main/LICENSE). Il [plugin WordPress e il gateway incluso](https://github.com/RpSystemAg/RpSuite/blob/main/apps/wordpress/rpsuite-unified-control/LICENSE.txt) mantengono GPL-2.0-or-later. Le dipendenze di terze parti mantengono le proprie licenze.
