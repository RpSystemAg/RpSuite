# Collegare RpConnector a ChatGPT web

`RpConnector-ChatGPT.zip` è il pacchetto base. Per il browser usa l’URL HTTPS del gateway RpConnector e il consenso OAuth del gateway. Il plugin WordPress serve per le operazioni WordPress.

Connetti il server MCP all’URL `https://gateway.example/index.php` effettivamente predisposto. Se usi lo ZIP configurato, fornisci lo stesso URL al configuratore. Completato OAuth, chiama `prstudio_command(operation="browser.pairing.create")` e associa l’estensione con l’endpoint e il codice restituiti. Verifica `browser.devices`, quindi apri una scheda di prova e osserva lo screenshot dal job originale.

## Aggiornamento e prova autonoma (RpConnector 1.0.11)

Scarica il pacchetto ChatGPT, il gateway e l'estensione dalla stessa distribuzione canonica del ramo `RpConnectorSystem`. Controlla `Dipendenze/RELEASE-SOURCE.txt` e `Dipendenze/SHA256SUMS.txt`. La versione 1.0.11 del connettore aggiorna le istruzioni operative; non sostituisce il runtime del gateway o dell'estensione. Mantieni il collegamento MCP/OAuth esistente se è già associato al gateway corretto.

Per una nuova connessione o un aggiornamento, usa l'URL HTTPS del gateway autonomo, ad esempio `https://gateway.example/index.php`, anche nel configuratore dello ZIP. Non serve installare WordPress. Dopo la connessione, verifica `prstudio_health`, `browser.devices`, un job browser effettivo e la lettura del suo risultato tramite `prstudio_job` sullo stesso job_id. La sola risposta di salute non basta.

In caso di interruzione, rileggi il job originale e conserva device_id, tab_id e chiave di idempotenza. Un lease scaduto dopo l'avvio non autorizza la ripetizione di una mutazione. Le ricevute terminali possono essere consegnate dopo una riconnessione; non sostituire il job per recuperarle. Se WordPress non risponde, continua il lavoro browser indipendente sul gateway autonomo.

## Connessioni WordPress esistenti (compatibilità legacy)

1. Installa e attiva `RpSuite-WordPress.zip` sul tuo WordPress. Apri **Strumenti → PR STUDIO → Collegamenti** e scegli **Copia indirizzo** nella sezione ChatGPT.
2. Con Python 3 già installato, esegui `python Dipendenze/configure_chatgpt.py RpConnector-ChatGPT.zip` (su Windows puoi usare anche `Dipendenze/Configura-RpConnector-ChatGPT.cmd`). Incolla l'indirizzo copiato e premi Invio. Il generatore interroga i metadati OAuth pubblici del tuo sito e crea `RpConnector-ChatGPT-Collegato.zip` accanto allo ZIP di partenza.
3. In [ChatGPT web → Plugin](https://chatgpt.com/plugins) scegli **Aggiungi → Carica l'archivio del plugin** e seleziona `RpConnector-ChatGPT-Collegato.zip`. Installa il plugin e completa il consenso WordPress quando ChatGPT lo richiede.
4. In una nuova chat web seleziona il plugin con `@` e chiedi «Esegui `prstudio_health` e riportami il risultato del tool». Il collegamento è confermato quando ricevi la risposta del tool. Per verificare il browser, carica l'estensione e completa il pairing diretto con lo stesso WordPress.

Lo ZIP configurato contiene l'indirizzo MCP e gli endpoint OAuth del tuo sito. Il generatore usa Python 3 già disponibile e non inserisce credenziali o token. La registrazione del client e il consenso avvengono in ChatGPT e WordPress. [Formato documentato da OpenAI](https://developers.openai.com/plugins/build/plugins#configure-mcp-authentication)

## Collegamento diretto dalla chat web

Usa questo percorso se ChatGPT non espone i tool dopo l'importazione dello ZIP o se preferisci configurare il server dal browser.

1. In [ChatGPT web → Plugin](https://chatgpt.com/plugins) scegli **Aggiungi → Aggiungi un server MCP personalizzato**.
2. Incolla l'indirizzo HTTPS del gateway autonomo (oppure l'indirizzo WordPress solo per una connessione legacy). Scegli **OAuth**. In **Impostazioni OAuth avanzate** è disponibile la **Registrazione dinamica del client (DCR)** quando il server la pubblicizza. Dai un nome riconoscibile al collegamento.
3. Seleziona **Crea come plugin**, autorizza la connessione sul gateway selezionato e installa il plugin se l'interfaccia lo chiede.
4. Nella nuova chat seleziona con `@` il **collegamento MCP** appena creato e prova `prstudio_health`. Se compare `not_installed`, controlla nella scheda del plugin che sia installato nello stesso account o workspace della chat, poi ripeti in una nuova chat.

Disponibilità, installazione e strumenti dipendono dal piano, dal workspace e dalla modalità ChatGPT. [Guida OpenAI al collegamento MCP](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt)

## Genera lo stesso ZIP da terminale

Se usi un ambiente con Python, estrai i sorgenti e passa il percorso dello ZIP base al generatore. Incolla l'indirizzo MCP HTTPS del gateway selezionato quando richiesto.

```console
python tools/configure_chatgpt.py /percorso/RpConnector-ChatGPT.zip
```
