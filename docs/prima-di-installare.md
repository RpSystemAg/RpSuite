# RpSuite

Scarica l'intera cartella da **Code → Download ZIP**. La distribuzione espone sempre queste voci nella cartella principale.

| File o cartella | Uso |
|---|---|
| `Dipendenze/` | Runtime Windows, Native Host, sorgenti della build, checksum e aggiornamento per Program Files. |
| `Setup.exe` | Installa o aggiorna Local nel profilo Windows dell'utente. |
| `RpSuite-WordPress.zip` | Installa il plugin WordPress con il gateway incluso. |
| `BrowserExtension/` | Cartella dell'estensione da caricare nel profilo Chrome. |
| `RpConnector-ChatGPT.zip` | Pacchetto portatile con skill e configurazione del gateway MCP per nuove integrazioni. |
| `RpSuite-Local.exe` | Avvia il launcher dalla cartella estratta. |

`Dipendenze/RELEASE-SOURCE.txt` identifica il commit della distribuzione. `Dipendenze/SHA256SUMS.txt` contiene gli hash dei file. I [sorgenti e i test sono su main](https://github.com/RpSystemAg/RpSuite/tree/main).

## Windows e Chrome

Se hai già RpSuite in `C:\Program Files\RpSuite`, usa `Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe`. L'aggiornamento può riparare anche un'installazione incompleta se riconosce i binari rimasti e la registrazione Native Messaging. Conserva la configurazione e la registrazione del browser. Prima di aggiornare controlla i job in corso e prepara il rollback.

Estrai tutti i file nello stesso percorso. Verifica gli hash e lo stato della firma Authenticode prima di eseguire il setup. Carica o ricarica l'estensione nel profilo Chrome previsto e verifica versione e connessione tramite l'API di salute di Local.

## WordPress e gateway

Su un negozio attivo servono il backup mirato dei componenti e una prova di ripristino tramite un accesso hosting indipendente. Verifica le code prima della sostituzione in-place e prova il checkout senza creare ordini o effettuare pagamenti. Applica la [guida coordinata](https://github.com/RpSystemAg/RpSuite/blob/main/docs/installazione.md) per collegare e verificare anche ChatGPT.

## ChatGPT

Per usare RpConnector nella chat web, installa o riconnetti il plugin esistente in **Personalizza → Plugin** e completa l'autorizzazione OAuth se richiesta. Poi menzionalo con `@RpConnector` in una chat.

Lo ZIP portatile contiene skill e un `mcp.json` con il gateway HTTPS di Ideal Market. Il flusso di importazione locale può creare una voce disponibile solo su Desktop. Per un nuovo plugin web usa il flusso supportato per le app MCP remote nel tuo account o workspace. Per aggiornare RpConnector già collegato, apri il plugin esistente e mantieni il suo ID e il collegamento all'app. [Plugin in ChatGPT](https://help.openai.com/en/articles/20001256-plugins-in-chatgpt)

## Licenze

I sorgenti Windows, Chrome e dei connettori sono sotto [licenza MIT](https://github.com/RpSystemAg/RpSuite/blob/main/LICENSE). Il [plugin WordPress e il gateway incluso](https://github.com/RpSystemAg/RpSuite/blob/main/apps/wordpress/rpsuite-unified-control/LICENSE.txt) mantengono GPL-2.0-or-later. Le dipendenze di terze parti mantengono le proprie licenze.
