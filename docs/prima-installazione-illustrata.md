# Prima installazione di RpSuite

Servono un PC Windows x64, Google Chrome e un sito WordPress HTTPS che puoi amministrare. WooCommerce è necessario per usare le funzioni del negozio. Per collegare la chat web serve un account ChatGPT abilitato alla creazione di server MCP personalizzati.

## 1. Scarica la suite da GitHub

Apri il [repository RpSuite](https://github.com/RpSystemAg/RpSuite), lascia selezionato il ramo `RpConnectorSystem` e scegli **Code → Download ZIP**. Estrai l'intera cartella. I file da usare nei passaggi successivi si trovano alla radice.

![Menu Code di GitHub con Download ZIP](images/installazione/01-github-download.png)

## 2. Installa e avvia RpSuite Local

Apri `Setup.exe` e seleziona **Installa**. Il programma registra il collegamento al browser nel profilo Windows corrente. Alla fine avvia **RpSuite Local**. Quando è attivo puoi vedere lo stato da [Local Health](http://127.0.0.1:19487/health). La proprietà **Società** del file riporta **RpSystem**. Per controllare la provenienza del download usa il checksum e l’attestazione descritti nel [README](https://github.com/RpSystemAg/RpSuite).

![Setup Windows con il monogramma RP e il pulsante Installa](images/installazione/02-setup-windows.jpg)

## 3. Installa il plugin WordPress

Nel pannello del tuo sito apri **Plugin → Aggiungi plugin → Carica plugin**. Seleziona `RpSuite-WordPress.zip` dalla cartella scaricata. Scegli **Installa adesso**, poi **Attiva plugin**. La schermata mostra il form di caricamento di un WordPress di prova.

![Pannello WordPress con il form per caricare il file ZIP](images/installazione/03-wordpress-carica-plugin.png)

## 4. Carica l’estensione in Chrome

Nel profilo Chrome che vuoi usare, apri `chrome://extensions`. Attiva **Modalità sviluppatore**, seleziona **Carica estensione non pacchettizzata** e scegli la cartella `BrowserExtension` estratta al passo 1. Verifica che compaia **RpSuite Browser Bridge**. Conserva la cartella nel percorso scelto.

![Gestione estensioni in un profilo Chromium nuovo con Carica estensione non pacchettizzata visibile](images/installazione/05-chrome-estensione.png)

## 5. Collega il PC e apri ChatGPT web

Nel tuo WordPress apri **Strumenti → PR STUDIO → Collegamenti**. Seleziona **Ping – Collega RpSuite** con Local in esecuzione. Se serve il pairing manuale, genera il codice e inseriscilo nel pannello dell’estensione insieme all'indirizzo RpSuite.

![Pannello WordPress Collegamenti con i pulsanti Ping, Copia indirizzo e Genera codice pairing](images/installazione/04-wordpress-collegamenti.png)

Nella stessa pagina seleziona **Copia indirizzo** nella sezione ChatGPT. In [ChatGPT web](https://chatgpt.com/plugins) scegli **Plugin → Aggiungi → Aggiungi server MCP personalizzato**. Incolla l'indirizzo HTTPS del tuo sito, scegli OAuth e completa il consenso su WordPress. Apri una nuova chat, seleziona **@RpConnector** e chiedi «Controlla lo stato di RpSuite usando prstudio_health». [Guida OpenAI al collegamento MCP](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt)

Lo ZIP `RpConnector-ChatGPT.zip` contiene le skill e le istruzioni portatili. Per impostare l’MCP nel tuo account, segui la [guida al collegamento web](../integrations/chatgpt/INSTALLAZIONE-WEB.md).
