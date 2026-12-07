# RpSuite

Scarica l'intera cartella da **Code → Download ZIP**. La distribuzione espone sempre queste voci nella cartella principale.

| File o cartella | Uso |
|---|---|
| [Dipendenze](Dipendenze/) | Runtime Windows, Native Host, sorgenti della build, checksum e aggiornamento per Program Files. |
| [Setup.exe](Setup.exe) | Installa o aggiorna Local nel profilo Windows dell'utente. |
| [RpSuite-WordPress.zip](RpSuite-WordPress.zip) | Installa il plugin WordPress con il gateway incluso. |
| [BrowserExtension](BrowserExtension/) | Cartella dell'estensione da caricare nel profilo Chrome. |
| [RpConnector-ChatGPT.zip](RpConnector-ChatGPT.zip) | Crea un plugin privato ChatGPT e collega il gateway via OAuth. |
| [RpSuite-Local.exe](RpSuite-Local.exe) | Avvia il launcher dalla cartella estratta. |

[RELEASE-SOURCE.txt](Dipendenze/RELEASE-SOURCE.txt) identifica il commit della distribuzione. [SHA256SUMS.txt](Dipendenze/SHA256SUMS.txt) contiene gli hash dei file. I [sorgenti e i test sono su main](https://github.com/RpSystemAg/RpSuite/tree/main).

## Windows e Chrome

Se hai già RpSuite in `C:\Program Files\RpSuite`, usa [Aggiorna-RpSuite-ProgramFiles.exe](Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe). Cerca l'installazione registrata in quel percorso e conserva il file di configurazione e la registrazione Native Messaging esistente. Prima di aggiornare controlla i job in corso e prepara il rollback.

Estrai tutti i file nello stesso percorso. Verifica gli hash e lo stato della firma Authenticode prima di eseguire il setup. Carica o ricarica l'estensione nel profilo Chrome previsto e verifica versione e connessione tramite l'API di salute di Local.

## WordPress e gateway

Su un negozio attivo servono il backup mirato dei componenti e una prova di ripristino tramite un accesso hosting indipendente. Verifica le code prima della sostituzione in-place e prova il checkout senza creare ordini o effettuare pagamenti. Applica la [guida coordinata](https://github.com/RpSystemAg/RpSuite/blob/main/docs/installazione.md) per collegare e verificare anche ChatGPT.

## ChatGPT

Per una nuova connessione privata, usa `RpConnector-ChatGPT.zip` nel flusso di creazione plugin di ChatGPT e completa l'autorizzazione OAuth del sito. Lo ZIP contiene le skill e il file `mcp.json` con il gateway di Ideal Market. Per un altro sito, imposta l'endpoint MCP e gli scope pubblicati dal suo gateway prima di creare il plugin. Per aggiornare un plugin personale già collegato, usa il flusso di aggiornamento del suo ID esistente.

## Licenze

I sorgenti Windows, Chrome e dei connettori sono sotto [licenza MIT](LICENSE). Il [plugin WordPress e il gateway incluso](https://github.com/RpSystemAg/RpSuite/blob/main/apps/wordpress/rpsuite-unified-control/LICENSE.txt) mantengono GPL-2.0-or-later. Le dipendenze di terze parti mantengono le proprie licenze.
