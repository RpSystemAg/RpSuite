# Verifica del ciclo di orchestrazione MCP

Data: 22 dicembre 2026  
Sorgente: `fe1c3b37bf233023ae4a8772c6e8e57a7afec3eb`  
Distribuzione: ramo `RpConnectorSystem`, Browser Bridge 2.0.31

La segnalazione mostra chiamate di discovery ricevute senza un'operazione finale, una richiesta di ID per un prodotto nominato e un comando browser residente rifiutato dall’ingresso WordPress. Il fix riguarda il ciclo comune di esecuzione. Il caso prodotto è una regressione, insieme ai workflow, alle skill, al browser e ai job generici.

| Prova | Risultato |
| --- | --- |
| Suite Node dell’estensione | 313 test superati. I test dei provider usano risposte simulate. |
| Chromium MV3 su sorgenti e cartella canonica | Saluto senza avviso operativo, 33 modelli selezionabili nel fixture, rifiuto della route residente, passaggio al JSON e una chiamata `tabs` WordPress. Rinnovo con prova, OAuth PKCE e discovery riusciti su gateway HTTPS di prova. |
| Skill e workflow | Test passati per le skill originali, contratto workflow oltre la soglia del troncamento e avvio mediante comando tipizzato con conferma. |
| Continuità del job | Test passati per il lettore legacy, il medesimo identificativo terminale, la ripresa delle letture e delle skill dopo la chiusura del job e l’assenza di replay automatico. |
| Ricerca prodotto e risultato incerto | Test passati per ricerca nel dominio esatto, descrizione diretta e lettura indipendente del titolo quando la ricevuta del gateway è negativa. Lo staging locale precedente aveva osservato il nuovo titolo in MariaDB nonostante la ricevuta negativa. |

Il collaudo con i modelli reali e il gateway dell’utente resta da eseguire. Il [primo staging GitHub](https://github.com/RpSystemAg/RpSuite/actions/runs/50850975316) ha verificato installazione, lettura WooCommerce e Browser Bridge. Il [collaudo esteso precedente](https://github.com/RpSystemAg/RpSuite/actions/runs/50855358043) ha completato la prova dell’estensione. La prova WordPress si è fermata al form di consenso. Il [nuovo run di staging](https://github.com/RpSystemAg/RpSuite/actions/runs/51010351618) ha riprodotto il blocco del consenso nel runner, pur avendo completato la prova dell’estensione.

Prova del pacchetto: il commit di distribuzione `7d8e365f6cf70c8a690202c1504c20f3caa7eedb` è stato verificato anche con lo ZIP installato in Chromium 159.0.8154.6 e il gateway residente PHP reale. Quattordici prove di runtime superate, incluse azioni browser, annullamento di un lavoro attivo, accoppiamento, apertura scheda ed evidenza PNG.

GitHub Actions ha confermato il layout canonico e il manifesto SHA-256 nel [job distribution-layout](https://github.com/RpSystemAg/RpSuite/actions/runs/51011312512/job/157488053722).

## Ricollaudo con un modello reale

Il 22 dicembre 2026 lo ZIP con SHA-256 `b61262f4c556d020cecc4b9baccb22f90572c93303f61badd3f088c0be186984` è stato caricato in un profilo Chromium isolato. Con il provider NVIDIA NIM, modello `nvidia/nemotron-3.5-super-vl-120b-a12b` e ragionamento High selezionato, la chat del pannello ha scelto il dispositivo e aperto la pagina fittizia. OAuth PKCE, pairing e job sono passati dal gateway residente PHP reale. La conferma ha autorizzato la sola apertura alla pagina di collaudo.

- Catalogo autenticato: 33 ID.
- Job browser originale: `browser_bc8c8529-d5cb-4700-ba2c-e288eb96e160`.
- Una sola chiamata di apertura. Verifica indipendente dell'URL, della scheda e del marcatore nel DOM reale.
- Esito limitato al modello e al provider effettivamente provati. Il test non usa OpenRouter né il sito WordPress operativo.

Il [run WordPress 51012440071](https://github.com/RpSystemAg/RpSuite/actions/runs/51012440071) ha portato il flusso al login ma il recupero del consenso ha restituito HTTP 302. La [suite del pacchetto](https://github.com/RpSystemAg/RpSuite/actions/runs/51011379267) ha superato i controlli.

Prova Low sullo stesso ZIP: Nemotron con «Leggero · parametro API» restituito dal pannello, una sola apertura e scheda osservata indipendentemente. Job `browser_643305b3-95fd-4278-baa2-74dc23f68932`. Primo tentativo Qwen4 tramite NVIDIA NIM: nessun comando approvabile, quindi esito operativo non dimostrato. Avviato il confronto dei formati e uno scenario browser con più operazioni.

## Regressione multi-operazione dal modello reale

Lo ZIP precedente apriva una scheda con Nemotron Low, ma la sua ricevuta di coda contiene `error: []`. JavaScript considerava quell'array un errore, interrompendo la lettura del job. Il ledger PHP ha conservato il lavoro effettivamente completato `browser_6480f52e-cd79-4014-9a05-231d87531cf7`.

Il commit sorgente `ce7faee4b64d19a98eb2311520a17e06f44d7f32` corregge la semantica delle ricevute vuote. I 315 test Node sono passati, compresa la nuova regressione con ricevute PHP in coda e terminali. Lo ZIP canonico ha SHA-256 `813b8b019a1c4f172f1d65847707ac3449f39aaac707a37ccf907ac1cd45a2e8`.

Con il nuovo ZIP e Nemotron Low reali, il job `browser_854ab6d6-783c-4960-8775-23308232b8bb` ha aperto la scheda. Il job indipendente `browser_0da556e2-4857-44d6-8725-dcf780a5e90f` ha verificato l'URL mediante l'elenco delle schede. La prova estesa si è fermata sulla proposta browser_fill, che non rispettava il filtro preciso del collaudo; non è stata approvata. Un tentativo supplementare si è fermato prima dell'esecuzione con errore generico nel pannello. Sono ancora mancanti la compilazione, il clic e il PNG dal modello Low nella sequenza completa.

MiniMax M3.1 Flash e Step 5 Preview su NVIDIA NIM in Low hanno terminato il turno per timeout, senza una proposta eseguibile; l’esito resta non dimostrato. Il fixture deterministico con Live PHP e Chromium ha riprodotto CDP_SESSION_BUSY causato dall’osservatore Playwright collegato. Con il debugger dell’osservatore rilasciato, il ledger ha poi registrato terminali completed per apertura, lista schede, compilazione, clic e DOM. Il controllo finale degli effetti e del PNG è ancora in corso.

### Sequenza browser completa

Con lo ZIP `813b8b019a1c4f172f1d65847707ac3449f39aaac707a37ccf907ac1cd45a2e8`, configurazione Low, endpoint locale di prova che risponde al protocollo del modello, browser Chromium e gateway PHP reali, il pannello ha effettuato queste operazioni:

| Operazione | Job originale ed esito |
| --- | --- |
| Apertura | `browser_7d0120a3-0ab0-4b49-8c06-91664ec97866` completato |
| Elenco schede | `browser_e820f7d2-d0c0-4c20-855e-0f46327301cf` completato |
| Compilazione | `browser_796c1c5e-76c5-46a4-aaff-9d1754760467` completato |
| Clic | `browser_ac70d295-ebfb-426c-857a-2d37f1d47663` completato |
| DOM | `browser_7b7ed9a4-011b-4c14-b226-b74e3a98b2f7` completato |
| Screenshot | `browser_74a58651-264e-430e-a4f7-6897e1c39fd4` completato |

Oracoli indipendenti: valore del campo e output nella pagina corrispondenti al testo di prova, contatore clic esattamente 1 e blocco PNG con intestazione valida. L'osservatore Chromium è stato disconnesso durante l'esecuzione per lasciare il CDP all'estensione. Questa prova usa risposte controllate del modello. Un nuovo tentativo con Nemotron reale in Low non ha proposto un comando utilizzabile; il pannello mostrava un errore generico e sarà necessario riprodurlo con la nuova diagnostica.

[Suite checks](https://github.com/RpSystemAg/RpSuite/actions/runs/51021388267) e [layout canonico](https://github.com/RpSystemAg/RpSuite/actions/runs/51021356613/job/157521892565) del pacchetto con la correzione delle ricevute vuote sono entrambi riusciti.

Con lo ZIP canonico aggiornato alla diagnostica del protocollo, SHA-256 `125ebe050a75122b42e47c69a3bfcade05f7fc6dc6eadb83123cc71858be9af7`, il modello reale Inkling 2 Small (`thinkingmachines/inkling-2-small`, endpoint gratuito NVIDIA NIM, Low, Auto) ha completato `browser.devices`. La proposta successiva non esponeva un campo operation ammesso dal filtro QA. L'approvazione è stata rifiutata; nessuna apertura o altra mutazione osservata. Il risultato rimane incompleto; non certifica la compatibilità operativa.

### Timeout, conferme e protocollo del modello

Il ricollaudo Inkling Low Auto sullo ZIP `97e1b9675bd2bb30363069dd6559f1e8ac4961be64db77e5130a5a785420192c` ha completato solo `browser.devices` e ha raggiunto il timeout cumulativo del turno. Il nuovo ZIP `5c6075525270188833494805367c3ff5cb5d902959cd42c18dcf93f1b1096bff` rinnova la finestra ai singoli stadi e la sospende durante la conferma manuale.

Nella prova controllata su quest'ultimo ZIP, Chromium e PHP reali, il timer locale del pannello è stato ridotto strumentalmente da 300 a 20 secondi e ogni approvazione è stata trattenuta 25 secondi: tre conferme rimaste disponibili. Le azioni e gli oracoli indipendenti (valore campo, output pagina, un clic esatto, PNG valido) sono riusciti. Job completati, nell’ordine apertura, elenco schede, compilazione, clic, DOM, screenshot: `browser_c2a194f5-ab3a-4af9-afc2-e1a9282b5273`, `browser_02a4143b-5d14-4617-a51f-c4ad3d4fc631`, `browser_ab96280c-78c0-4dd2-bd4e-72155e0d43a0`, `browser_7cd85d68-0f0e-41bd-92c9-86879758a9de`, `browser_13ea356a-634d-4a93-9f90-e713dc7d71ab`, `browser_f607ea46-5d28-46b3-8a7f-89c0559c8e6a`. Risposte del modello controllate.

Inkling Low JSON sul medesimo ZIP ha restituito un template testuale con il nome prstudio_command e un oggetto name/args contenente browser.devices. Nessuna chiamata MCP è partita perché il parser lo trattava come testo. La regressione ora verifica un envelope completo autonomo, respinge testo misto e nomi incoerenti, conserva i controlli dello schema e dell’approvazione.

Staging WooCommerce/MariaDB locale: login Chromium e OAuth superati; ricerca esatta del prodotto riuscita, aggiornamento inviato. Lettura DB indipendente al fallimento del polling: title_saved=True, title_changes=1. Il job ha restituito wordpress_application_error con upstream HTTP 401 invalid_token. Il salvataggio è osservato, il percorso completo resta fallito.

Ricollaudo dopo la correzione del template: Inkling 2 Small reale, Low con parametro API, modalità JSON, Chrome ZIP `8580bfeebc8e3677d009bf2e74a02d684c27dbb7d6538b21e2059d119ea753aa`. Il gateway reale ha completato `browser.devices`. La proposta successiva non ha superato la validazione JSON, nessuna scheda è stata aperta. [Staging GitHub](https://github.com/RpSystemAg/RpSuite/actions/runs/51027854715) fallito nel flusso di consenso Linux dopo il login. [Suite GitHub](https://github.com/RpSystemAg/RpSuite/actions/runs/51027854384) riuscita; [certificazione operativa](https://github.com/RpSystemAg/RpSuite/actions/runs/51027854389) fallita.

Sul pacchetto Chrome `52df41ecef77464ef23f8c488c109ace7fe988eef1e7003a77e47d524f654cb4` e gateway `7d2cf5a4cc1c3389773d94b5445ad5ae9b58ec176026666fff10d8419697ffe1`, Chromium e PHP reali, il modello di prova controllato ha eseguito discovery, apertura, elenco schede, compilazione, clic, lettura DOM, screenshot e rilettura della risorsa MCP originale. Oracoli: testo appaiato nel campo e output, un solo clic, PNG valido sia nel job sia nella lettura risorsa, immagine ricevuta dal modello. Job nell’ordine: `browser_649d45bb-e48a-47eb-95e7-8bb1db47b040`, `browser_c5c38da5-be62-47c4-aef4-82d2b3bc87ad`, `browser_25f8d3e2-1a33-4d3f-ae00-1b165c8bfb23`, `browser_7652ff75-b54a-4b1e-a083-266ef88dfcc3`, `browser_edddd745-5b5c-4999-ad78-8da51c56870a`, `browser_6466617e-e7a7-43b8-9cd8-168f35286086`. Inkling 2 Small reale Low JSON sullo stesso pacchetto: discovery completata, risposta successiva senza testo o chiamata (finish_reason stop), flusso incompleto.

### Ricollaudo WordPress dopo la correzione HTTP

Staging locale con i pacchetti canonici del commit `f3ad18d6015fe5f930c9a7f3cea6e4cf725a9439`, WordPress 7.1.5, WooCommerce 11.3.1, PHP 8.5.13, MariaDB 11.8.8 e plugin RpSuite 2.0.66 (SHA-256 `59f5313e0b1afd9d6fbf6e11513c46f939cd50653649ad83bf23afaf234608f0`). Login e consenso OAuth PKCE, rifiuto senza token HTTP 401, ricerca titolo, modifica, lettura indipendente del database e verifica dell’API Store riusciti. Il callback firmato ha risposto HTTP 200 dopo 15,31 secondi. Il job `job_b260fb7c231b199a33b4340a` è arrivato a completed e l’invio idempotente ha restituito lo stesso job terminale senza una seconda modifica. Prova attraverso il gateway con richiesta di collaudo strutturata.

L’inventario corrente ha 25.829 voci, comprese 10.020 definizioni di workflow, 1.364 capability, 256 skill e 206 azioni browser. Il conteggio misura la superficie del catalogo, senza attribuire collaudo operativo alle singole voci.

Inkling Low JSON sullo ZIP `4150ad89ea19603e0fdb97ff301b4859f62b7f486b74ec81fc956c8cb7197cb0`: discovery reale `browser.devices` completata, proposta successiva giudicata JSON non valida anche dopo il recupero consentito, apertura assente. Suite estensione locale 320/320 e layout conforme.

La comparazione dell’inventario corrente con la coorte congelata al commit `f45b0a16216def612b82920efc75857ec66a168d` ha verificato 25.829 identificativi e impronte delle definizioni. Zero identificativi mancanti, aggiunti o modificati. Lo [staging GitHub del pacchetto f3ad18d](https://github.com/RpSystemAg/RpSuite/actions/runs/51110383166) ha superato sia WordPress/WooCommerce sia le 14 verifiche reali del runtime Chrome. [Suite GitHub](https://github.com/RpSystemAg/RpSuite/actions/runs/51110376456) completata con esito positivo sullo stesso commit. La verifica di inventario non equivale a una prova operativa di ogni voce né al confronto con il modello ChatGPT Sol 6.2 High.

Step 5 Preview di StepFun reale, endpoint gratuito NVIDIA NIM, Low selezionato e Auto, sullo ZIP `4150ad89ea19603e0fdb97ff301b4859f62b7f486b74ec81fc956c8cb7197cb0`: timeout prima della prima proposta, livello effettivo non confermato dal provider e nessuna azione. Sullo stesso ZIP il collaudo controllato in Low e modalità nativa ha recuperato una risposta vuota iniettata dopo `browser.devices`, senza ripetere la discovery. Job terminali di apertura, elenco schede, compilazione, clic, lettura DOM e screenshot: `browser_f2d777a8-7e06-4b1e-b3bc-bafe946ccfbf`, `browser_e6664bcb-5d25-4a05-85c1-a839c3093c6b`, `browser_eba9c931-0c51-43ff-ad2d-f14d8d62ce89`, `browser_284cfdd1-8937-4a63-888a-bcfeb2f67c71`, `browser_7e8fec9d-7e53-4942-8e19-f0f7c68e5d26`, `browser_814b4b72-cf1f-44c9-b8eb-52d1e7c547e1`. Confermati output, un solo clic, PNG e risorsa MCP originale.

Catalogo modelli reale sullo ZIP `4150ad89ea19603e0fdb97ff301b4859f62b7f486b74ec81fc956c8cb7197cb0`: confronto degli identificativi restituiti dall’endpoint autenticato NVIDIA NIM `/v1/models` e dall’elenco del pannello Chrome, 33/33 con insiemi uguali. Ricerca e selezione di Inkling 2 Small riuscite. La prova copre il catalogo effettivamente restituito per quella chiave. [Suite GitHub sul commit del pacchetto](https://github.com/RpSystemAg/RpSuite/actions/runs/51111803250) riuscita.

### Esito della regressione WordPress con risposta persa

Staging locale completato sullo SHA `5352a79847187cba8fead3969e61cdf1dbd5346a` e WordPress ZIP `59f5313e0b1afd9d6fbf6e11513c46f939cd50653649ad83bf23afaf234608f0`. Job normale `job_3dac5feaaf5ff4fb261683b1` completato con replay sullo stesso job. Il secondo callback PHP ha salvato una sola volta e la sua risposta è stata ritardata dal proxy di prova oltre il timeout del worker. Il job `job_d155df7f391e5dd6e9c9efff` ha restituito `execution_result_unverified` e `do_not_repeat_mutation`, con un solo dispatch accertato. Il replay ha restituito lo stesso job senza mutazioni ulteriori. Lettura indipendente MariaDB e Store API riuscita a ogni fase, inclusa verifica del prezzo originale. [Run GitHub della nuova regressione](https://github.com/RpSystemAg/RpSuite/actions/runs/51113253375) in coda al momento della registrazione.

Lo [staging esteso GitHub](https://github.com/RpSystemAg/RpSuite/actions/runs/51113253375) è poi passato anche sul runner Linux, insieme alla [suite](https://github.com/RpSystemAg/RpSuite/actions/runs/51113253406). La [certificazione operativa](https://github.com/RpSystemAg/RpSuite/actions/runs/51114417968) resta fallita. Nuova enumerazione autenticata NVIDIA NIM: 33 ID e zero ID DeepSeek. Le schede NVIDIA di V4 Flash, V4.1 Flash e V4 Pro 0813 indicano Free Endpoint Deprecated. API pubblica OpenRouter: 487 ID, 15 ID diretti :free con prezzi input/output zero, nessun DeepSeek tra questi. Il dato OpenRouter è pubblico e non attesta un entitlement del cliente.

Con lo ZIP `4150ad89ea19603e0fdb97ff301b4859f62b7f486b74ec81fc956c8cb7197cb0`, Poolside Laguna XS 2.1 reale, endpoint gratuito NVIDIA NIM, Low inviata via parametro API, Auto. RpSuite ha selezionato il dispositivo, aperto una scheda e verificato l’URL. Completati `browser_5f2875f4-2d68-442c-bfd6-f22ca761755d` (apertura), `browser_ab81139c-080d-4b22-87ff-4dc623218cf5` (elenco), `browser_86464363-0f77-411e-b9bf-5a7643ad6df5` (compilazione) e `browser_5980010c-75ef-4b22-8933-6ad0e9fa88f4` (clic). La successiva lettura DOM era indirizzata al selettore previsto, ma senza read_only; è stata trattenuta dalla conferma e rifiutata dal filtro del collaudo. Screenshot non raggiunto in quel tentativo.

ZIP Chrome `1a80465ab6a0ee6414d6b17b6d33be3ea205f5849e8ff0ad1a0ad998c7108a0c`. Prova controllata con Chromium/PHP reali: recuperata risposta modello vuota e poi una risposta HTTP 400 all’immagine (due tentativi per la negoziazione del parametro Low). Completati tutti i job browser una sola volta per le mutazioni, verificato un solo clic, PNG valido nella risposta e nella risorsa e immagine caricata nel pannello con dimensioni non nulle. Job: `browser_d8857ae4-ba7a-4117-b1bc-9848496a98e1`, `browser_5dd4c91b-11ee-4b05-baba-c15c0fdf6857`, `browser_c3898439-baf8-4927-8ea0-3043b32e37ea`, `browser_1e49ca0e-1141-442d-9b87-90436871e15f`, `browser_21db4881-bbf5-466f-8fac-f1685e219dad`, `browser_cfa6a1b6-0848-4396-87a0-7b6d3cf00063`. Nei nuovi tentativi Laguna reali il test ha concluso discovery e si è fermato prima dell’apertura. Una proposta esplicitamente osservata: browser.open anziché browser_open.

Controlli PHP dei workflow: paginazione e filtro di discovery, compilazione di 10.020 route e 40.770 fasi preparate, 10.020 rifiuti di fasi sconosciute, 18 verifiche di snapshot. Il dry-run ha eseguito zero fasi operative. La suite di continuità ha verificato checkpoint, identità del task originale, lock di sola lettura e nessun replay di un workflow già completato nei fixture.

### Modello gratuito reale in Low: sequenza browser completata

Poolside Laguna XS 2.1 (`poolside/laguna-xs-2.1`), endpoint gratuito NVIDIA NIM, Low (parametro API accettato), modalità Auto. Profilo Chromium isolato, gateway PHP reale, ZIP `e340ccdaa8d905356fdd542c346d3106fbd5aee0b913a501dc68a9eb7f65ce79`, consegna `d29363b5c9443e3e6b0c5fd0e80a968cdc13fced`. Sequenza completata in tre turni del pannello. URL e marcatore della scheda riletti, campo e output conformi, un solo clic osservato, PNG valido e visibile (14.149 byte, SHA-256 `d8395897b3374ec2f52ec639f44d8d79fe52212c7071041cd4942ac7196a3e1b`). Nessun errore finale.

Job originali, in ordine cronologico: elenco schede `browser_8e685a9e-973b-4b9d-a7ff-8d6cd690ab68`, apertura `browser_5564e139-fd2c-47be-95e1-bfe8399691be`, letture schede `browser_5671efc2-16af-4fad-b579-3dccfec5e402` e `browser_92fe5c22-a6e6-4268-9764-d76fed10e0b8`, compilazione `browser_0c55e2a3-f8fc-4e3c-b943-de2b199cdddc`, clic `browser_84b98697-70b0-4512-bb4e-be2f34687728`, DOM `browser_ea25aa55-096c-4c13-92c6-9b278708f1cc`, screenshot `browser_8b3eebe5-5152-4f36-8b52-e62da0f409f8`. Lo staging WordPress esteso ha un [PASS separato](https://github.com/RpSystemAg/RpSuite/actions/runs/51113253375) con comandi strutturati. Laguna non ha eseguito quel test e il riferimento Sol 6.2 High sullo stesso staging resta assente.
