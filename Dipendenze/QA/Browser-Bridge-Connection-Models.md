# Verifica Browser Bridge — connessione, cataloghi e orchestrazione

Data: 21 dicembre 2026  
Sorgenti: `62c275a329fa51853b69c88a3998dd2f96e39a51`  
Distribuzione: ramo `RpConnectorSystem`, Browser Bridge 2.0.31

| Verifica | Risultato osservato |
| --- | --- |
| Suite Node dell’estensione | 307 test superati. |
| Rinnovo WordPress in Chromium MV3 con gateway HTTPS di prova | Il rifiuto 403 lascia dispositivo e chiave in memoria locale. Il nuovo codice, l’ID e la chiave precedente sul percorso REST associato consentono il rinnovo. |
| OAuth in Chromium MV3 | Il pannello precompila l’endpoint MCP associato. Discovery, registrazione, consenso con callback tramite Chrome, PKCE, inizializzazione e catalogo completati con il gateway di prova. |
| Cataloghi pubblici tramite l’adattatore consegnato | NVIDIA NIM ha restituito 33 ID in una risposta HTTP 200. OpenRouter ha restituito 484 ID in cinque risposte HTTP 200. Corrispondenza completa degli ID restituiti anche per Kilo (474), Venice (145), Novita (47), Hugging Face (108) e Vercel (549). Richieste senza credenziali utente. |
| Catalogo autenticato simulato in Chromium MV3 | Visualizzate tutte le 33 voci, ricerca per nome, selezione del modello e mantenimento dell’ID nel campo manuale. |
| Contratto MCP e istruzioni | Matrice per tutti i 33 profili integrati, sui cinque livelli di ragionamento, con risposte simulate sia nel formato nativo sia nel formato JSON. Stessi schemi, istruzioni del gateway e testi delle skill. |
| Compatibilità JSON in Chromium MV3 | Con livello Extra alto, il provider simulato rifiuta le chiamate native. Il pannello passa al formato JSON, esegue una sola chiamata MCP e usa il risultato nel turno successivo. |
| Casi di errore | Modello o pagina assente, collegamento di paginazione estraneo, catalogo incompleto, richiesta MCP fuori catalogo, argomenti non validi, scrittura rifiutata, prova di proprietà mancante. |

Esecuzione locale dei test con `node --test Dipendenze/Sorgenti/apps/chrome/tests/*.test.mjs`. La prova Chromium è stata eseguita sulle sorgenti e su `BrowserExtension` con un profilo isolato e un gateway HTTPS di prova. La matrice verifica il contratto che l’estensione trasmette e interpreta. Il catalogo autenticato, le funzionalità di ciascun modello e il livello effettivamente applicato dipendono dal provider, dall’account e dal modello. Le prove locali non includono il sito WordPress operativo dell’utente.

Nei controlli pubblici supplementari, Groq, Mistral, Cohere, Perplexity e Together hanno restituito HTTP 401 e Cerebras HTTP 403. Queste risposte non consentono di verificare i rispettivi cataloghi autenticati.

GitHub Actions ha verificato layout e SHA-256 per il commit di distribuzione `8d5d134053cf64bfa705eb7425a9e7599670658c`. [Job di distribuzione](https://github.com/RpSystemAg/RpSuite/actions/runs/50838800459).
