# Parità degli strumenti e delle istruzioni RpConnector

Decisione del proprietario: verificare la massima equivalenza possibile per qualsiasi modello e provider e livello di ragionamento. Stato della prova: equivalenza del catalogo pubblico live e trasmissione contrattuale dimostrate; applicazione semantica da parte di ogni modello reale ancora non attestata.

## Evidenze live

Dal client ChatGPT/RpConnector connesso sono stati osservati nove strumenti MCP. Per ciascuno, prstudio_tool_manual ha restituito found=true, status=completed, schema di input e annotazioni. Gli oggetti JSON sono stati confrontati senza dipendenza dall'ordine delle chiavi con standalone-gateway/public-tools.json: 9/9 nomi, schemi e annotazioni coincidenti. Quattro richieste iniziali concorrenti non hanno prodotto risultato, ritentate individualmente con esito positivo. Nessuna mutazione, nessun token salvato. [Risultati puntuali](Browser-Chat-Contract-Live.json).

## Trasmissione per ogni provider

Il pannello riutilizza lo stesso catalogo paginato MCP inviato dal gateway, senza lista locale di operazioni. Conserva schema e annotazioni; queste ultime sono anche esplicitate nel prompt in tutti i formati provider. Per descrizioni soggette al limite del provider, la descrizione completa rimane nel medesimo messaggio di sistema. prstudio_tool_manual consente di consultare il contratto dettagliato. Un refresh incompleto o initialize senza le istruzioni attese fallisce senza sostituire l'ultimo snapshot coerente.

Le cinque skill ufficiali sono confrontate integralmente con i file SKILL.md del pacchetto ChatGPT, incluso il terminatore di riga. Tre skill operative sono presenti integralmente nel prompt; tutte e cinque sono indicizzate e disponibili tramite rpconnector_skill. Il messaggio di sistema unico mantiene il contratto anche quando il provider rifiuta il parametro native effort e la richiesta viene ritentata in modalità guida testuale.

## Riproduzione

| Prova | Esito |
|---|---|
| 9 strumenti confrontati con ChatGPT live | 9/9 schema e annotazioni identici |
| 5 skill originali confrontate con il modulo estensione | 5/5 testi esatti |
| 33 configurazioni provider × 5 livelli | 165/165 casi simulati conformi |
| Caricamento cinque skill in ogni caso | 825/825 testi esatti |
| Regressioni Node complete | 264/264 PASS |
| Catalogo paginato, alias, refresh parziale e istruzioni assenti | PASS contrattuale |

Il manuale reale prstudio_command ha restituito un envelope di 66.928 caratteri con dati canonici di 15.429 caratteri e 1.909 caratteri di guida. La nuova proiezione conserva i dati integrali e rimuove le ripetizioni dell’envelope; il test sintetico usa una guida superiore alla soglia nominale di 60.000 caratteri e verifica che sia consegnata per intero. Lo stesso percorso conserva il contratto restituito da capability_describe.

Il test esegue runMcpTurn, requestProvider, PanelMCP.discover e PanelMCP.call. Verifica gli argomenti, gli schemi annidati, le descrizioni, le annotazioni, il prompt e la continuità del contratto in ogni richiesta, incluse le risposte HTTP 422 simulate per il ripiego effort. Ogni sessione controlla che nessuna skill locale sia inviata come chiamata gateway e che la lettura MCP usi gli argomenti invariati. Sono sintetiche le risposte dei provider, non è misurata la loro capacità di inferenza.

```powershell
node --test Dipendenze/Sorgenti/apps/chrome/tests/panel-contract-parity.test.mjs
```

La garanzia riguarda ciò che RpSuite consegna effettivamente al protocollo del provider (OpenAI compatibile, Anthropic nativo e endpoint locale/personalizzato). Un modello/provider può rifiutare i tool o il contesto, o ignorare le istruzioni. Per un provider che non dispone di tool calling o che non rispetta il protocollo, non è possibile certificare l'uso operativo identico. Il pannello mantiene intatte le capacità dichiarate e non sostituisce modello o gateway.

## Distribuzione canonica

Sorgente 6a122d1a70646763fa07526fd5785ea0b94bad57. Verifica locale di layout e provenienza PASS; ZIP WordPress, gateway e ChatGPT confrontati entry per entry e conservati byte per byte.

- RpSuite-Chrome-2.0.31.zip  d5d7910851ca01f6c5826cbb9c204f575cf297ed3c241caa71c5fd003583a667
- RpSuite-Chrome-WebStore-2.0.31.zip  08b0f35203454c4ea07365cf8617462363029b72c5f32692b1e85bed3573421a

## CI

- [Suite sorgente 50785674138](https://github.com/RpSystemAg/RpSuite/actions/runs/50785674138): source/contract checks e gateway PHP indipendente PASS; log panel-contract-parity PASS e panel-parity PASS. Il job layout del checkpoint non ancora sincronizzato ha fallito con BrowserExtension differs from exact source.
- [Distribuzione 50786087040](https://github.com/RpSystemAg/RpSuite/actions/runs/50786087040) sul commit canonico 8c9c69f72e6d8647ef1b2fb20f45631fcb0f7e95: job distribution-layout SUCCESS. SHA-256 locale 3305/3305. Job operativo accodato.
- [Suite canonica 50786116596](https://github.com/RpSystemAg/RpSuite/actions/runs/50786116596): SUCCESS, inclusi source and contract checks, gateway independente, layout canonico, PostgreSQL e audit ritiro runtime. Nessuna certificazione operativa globale attribuita.
