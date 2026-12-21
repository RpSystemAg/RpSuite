# Browser Bridge - parita RpConnector

Stato: **PARTIAL / BLOCKED per accettazione operativa**. Ramo ufficiale RpConnectorSystem, versione estensione 2.0.31, riferimento di partenza 96c868f01. La specifica allegata menziona uno ZIP che non era disponibile. Base usata: sorgente ufficiale.

## Intervento e prove

- Catalogo MCP pubblico completo (9 strumenti nelle definizioni ufficiali), paginazione, annotazioni e schemi; istruzioni initialize e cinque skill ufficiali. Il gateway valida e autorizza sempre.
- Selettore Auto/Leggero/Medio/Alto/Extra alto, persistenza Chrome storage, etichetta dell'effort API accettato o della guida testuale. NVIDIA xhigh ripiega su high; il protocollo Anthropic conserva i blocchi thinking. Parametri adattivi e budget legacy verificati tramite fixture; compatibile e locale simulano HTTP 422 e ricaduta nella guida testuale. Nessun cambio automatico di modello.
- Riuso OAuth per endpoint e callback; registrazione nuova solo dopo risposta esplicita invalid_client oppure assenza di registrazione. Il gateway WordPress può rispondere con una pagina HTML generica: questo caso non distingue un client invalido da altri errori. Nessun token persistito.
- Scoperta e descrizione di capability, validazione schema e gestione JSON errato, conferma delle scritture, stop sui conflitti, readback separato per titolo e URL, ripresa del job in memoria con lo stesso handle. Non esiste garanzia di continuita dopo chiusura del pannello senza stato persistito del lavoro; stato operativo da riconciliare sul gateway.
- Correzione del formato reale WordPress data/result.result osservato tramite ChatGPT.

## Matrice automatizzata

Node 24.18.0, scenari sintetici. Le tre colonne sono protocolli/provider simulati, non modelli di inferenza reale. A=Auto, L=Leggero, M=Medio, H=Alto, X=Extra alto. Le chiavi idempotenti della fixture sono sintetiche. Errori gateway e argomenti esatti sono nel JSON associato.

| Scenario | OpenAI protocollo (A/L/M/H/X) | Anthropic protocollo (A/L/M/H/X) | NVIDIA protocollo (A/L/M/H/X) | Chiamate gateway per prova |
|---|---|---|---|---|
| open | 5/5 PASS fixture | 5/5 PASS fixture | 5/5 PASS fixture | 5 |
| redirect | 5/5 mismatch atteso | 5/5 mismatch atteso | 5/5 mismatch atteso | 5 |
| resume | 5/5 PASS fixture | 5/5 PASS fixture | 5/5 PASS fixture | 6 |
| product_read | 5/5 PASS fixture | 5/5 PASS fixture | 5/5 PASS fixture | 3 |
| product_title | 5/5 PASS fixture | 5/5 PASS fixture | 5/5 PASS fixture | 4 |
| foreign | 5/5 PASS fixture | 5/5 PASS fixture | 5/5 PASS fixture | 3 |
| verification | 5/5 PASS fixture | 5/5 PASS fixture | 5/5 PASS fixture | 3 |

90 casi fixture PASS e 15 redirect non conformi rilevati come atteso. Ogni variante NVIDIA include inizialmente una proposta JSON malformata e ne verifica la correzione senza invio al gateway. Il caso resume interrompe una lettura del job e controlla che l'apertura appaia una sola volta. Il conflitto foreign nel sorgente non rivela il work_id: il pannello riporta tale assenza e indica Tools > PR STUDIO. Il conflitto active include work_id. Conferma scrittura una volta; lettura non richiede conferma.

- Regressioni Node: 226/226 sul sorgente finale, compreso il wrapper CI della matrice.
- UI MV3 effettiva sulla cartella canonica: Chromium Headless 149, 320 x 690 px, tre controlli senza overflow, persistenza Extra alto dopo reload, opzione senza conferma inizialmente disattivata e nuovamente disattivata dopo reload, nessuna pageerror. Screenshot [Browser-Chat-Parity-320px.png](Browser-Chat-Parity-320px.png). Chrome installato 159.0.8154.108 non ha caricato l'estensione unpacked; non attestato su Chrome branded.
- Client reale ChatGPT/RpConnector: search e describe commerce.product.read terminali; lettura prodotto 91084 completed, terminal true, ID 91084 riscontrato in data. Nessun titolo modificato. browser.devices in errore command_route_unresolved; tabs in errore result_readback_limit_exceeded. Il difetto browser osservato riguarda la risposta gateway/connettore, non prova una deviazione di un modello.
- Nessun modello reale OpenAI, Anthropic, Nemotron, OpenRouter o locale raggiunto dal pannello. Credenziali MCP e provider assenti dall'ambiente di esecuzione. Il confronto live tramite il connettore ChatGPT usa un'autorizzazione differente. Non e dimostrata la parita operativa universale: un modello senza tool calling, o che non produce argomenti corretti, non può ottenere garanzia di risultato. I controlli impediscono di simulare un successo o reiterare una mutazione incerta.
- Nessuna modifica in produzione. L'operazione titolo richiede un ambiente WooCommerce isolato e autorizzato per il collaudo di persistenza reale.

## Distribuzione canonica

Sorgente esatto 7f13aa9b971b25e87234ed13b8a667dc83b6e797, versione 2.0.31. I pacchetti WordPress, gateway e ChatGPT sono stati confrontati entry per entry e conservati byte per byte dopo la verifica di equivalenza del payload. BUILD-INFO.json non modificato. SHA-256 dei pacchetti Chrome:
- RpSuite-Chrome-2.0.31.zip  688befff6017ac75d67d23e30f075ba148e4bf8bb8a7696020d1c35bdc364ef2
- RpSuite-Chrome-WebStore-2.0.31.zip  36d3e32ad8ddbc6c45a4c880baa2c7302150a3d6bb40c4b3d18ace78f7e6fccb

### CI sul commit di distribuzione 07aa756534576aa75111deb2d75f2786b8a1e690

- [Suite checks 50781956397](https://github.com/RpSystemAg/RpSuite/actions/runs/50781956397): SUCCESS. Log conferma panel-parity PASS e gateway PHP indipendente, con due prove in modalità WordPress assente/offline, incluse richieste HTTP loopback con modello simulato e identità browser di proprietà.
- [Distribution checks 50781885313](https://github.com/RpSystemAg/RpSuite/actions/runs/50781885313): job distribution-layout SUCCESS (provenienza, contenuti esatti e SHA-256); job operational-qa ancora in progress alla rilevazione.
- [Verifica ritiri runtime 50781885371](https://github.com/RpSystemAg/RpSuite/actions/runs/50781885371): SUCCESS. [Verifica Local 50781885355](https://github.com/RpSystemAg/RpSuite/actions/runs/50781885355): SUCCESS. [Verifica denominazione Browser Studio 50781885368](https://github.com/RpSystemAg/RpSuite/actions/runs/50781885368): SUCCESS. [Real QA phase pilot 50781885352](https://github.com/RpSystemAg/RpSuite/actions/runs/50781885352): SUCCESS.
- [QA Factory 50781885296](https://github.com/RpSystemAg/RpSuite/actions/runs/50781885296) pending e [Operational usability certification 50781885384](https://github.com/RpSystemAg/RpSuite/actions/runs/50781885384) in progress alla rilevazione. Nessuna certificazione di accettazione operativa e nessuna inferenza reale garantita.

## Riproduzione

Dalla radice del ramo:
```powershell
node Dipendenze/Sorgenti/apps/chrome/tests/panel-parity-harness.mjs
node --test Dipendenze/Sorgenti/apps/chrome/tests/panel-parity.test.mjs
node --test Dipendenze/Sorgenti/apps/chrome/tests/panel-mcp.test.mjs Dipendenze/Sorgenti/apps/chrome/tests/panel-chat.test.mjs
```

Per collaudo live **solo lettura**: impostare nell'ambiente RPSUITE_MCP_ENDPOINT e RPSUITE_MCP_TOKEN; opzionalmente RPSUITE_PROVIDER, RPSUITE_MODEL, RPSUITE_API_KEY, RPSUITE_PROVIDER_ENDPOINT, RPSUITE_EFFORT per un provider reale. Non inserire valori nel repository o nel log. Eseguire `node Dipendenze/Sorgenti/apps/chrome/tests/panel-parity-harness.mjs --live-read`. Il percorso live consente solo ricerca e descrizione della capability, lettura del prodotto 91084 e polling.

Per ricaricare l'estensione di sviluppo, aprire chrome://extensions, attivare Modalità sviluppatore, selezionare la cartella canonica BrowserExtension tramite Carica estensione non pacchettizzata (o ricaricare la stessa cartella già installata). Aprire il pannello, configurare un provider, autorizzare il gateway, scegliere il ragionamento accanto a Invia. La distribuzione non e certificata per produzione.

## Evidenza

- [Sequenze esatte dei 105 casi](Browser-Chat-Parity-Trace.json)
- [OpenAI Chat Completions](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create)
- [Anthropic effort](https://platform.claude.com/docs/en/build-with-claude/effort)
- [OpenRouter reasoning](https://openrouter.ai/docs/guides/best-practices/reasoning-tokens)
- [NVIDIA NIM modello](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-super-vl-120b-a12b)
