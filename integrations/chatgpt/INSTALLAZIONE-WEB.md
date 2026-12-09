# Collegare il proprio WordPress a ChatGPT web

1. Installa e attiva `RpSuite-WordPress.zip` su un sito che amministri. In WordPress apri **Strumenti → PR STUDIO → Collegamenti** e seleziona **Copia indirizzo** nella sezione ChatGPT. Usa l'indirizzo HTTPS completo riportato dalla tua installazione, anche se il sito è in una sottocartella.
2. Su [ChatGPT web](https://chatgpt.com/plugins) apri **Plugin → Aggiungi → Aggiungi server MCP personalizzato**. Incolla l'endpoint, scegli OAuth e seleziona la registrazione dinamica del client (DCR) quando disponibile. Dai al collegamento il nome **RpConnector**. Completa il consenso OAuth sul tuo WordPress.
3. Apri una nuova chat web, seleziona **@RpConnector** e chiedi «Controlla lo stato di RpSuite usando prstudio_health». Per verificare anche il PC, avvia Local, carica l'estensione e completa il pairing con lo stesso WordPress.

La creazione di server MCP personalizzati dipende dal tuo piano ChatGPT e dai permessi del workspace. Consulta la [guida OpenAI](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt) se l'opzione di aggiunta manca.

`RpConnector-ChatGPT.zip` contiene le skill e le istruzioni. Il collegamento web si crea con i passaggi sopra. Se un client compatibile richiede invece uno ZIP con `mcp.json`, estrai lo ZIP dei sorgenti da `Dipendenze` e, dalla radice dei sorgenti, esegui:

```powershell
$endpoint = Read-Host 'Incolla il tuo Endpoint MCP HTTPS'
python tools/release.py --output dist --chatgpt-mcp-url $endpoint
```

Il risultato è `dist/RpConnector-ChatGPT-Collegato.zip`. Il comando inserisce esclusivamente l'URL del server. L'autorizzazione OAuth avviene nel client. ChatGPT web richiede una connessione remota abilitata sull'account.
