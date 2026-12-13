# RpSuite | Audit coordinato del 12 dicembre 2026

**Decisione di rilascio — BLOCCATA.** Il ramo predefinito [RpConnectorSystem](https://github.com/RpSystemAg/RpSuite/tree/RpConnectorSystem) espone ancora [997e0a5](https://github.com/RpSystemAg/RpSuite/commit/997e0a5058a6ae22d3a30f604fea426d1dfb52e3). Il [candidato 5d51333](https://github.com/RpSystemAg/RpSuite/commit/5d5133387eeaadcb35cd81befe1cdd5b27eee452) è disponibile su GitHub con il tag tecnico `rpsuite-build-coordinated-20261212-5d5133387e`. Nessun nuovo branch remoto, pull request, force push o intervento di installazione sul negozio. Il tag consente di riprodurre le prove. La consegna sul ramo ufficiale rimane incompleta.

## Perché la pagina GitHub è ferma

Ho verificato con l’API GitHub il commit più recente per ognuna delle dieci voci della radice, la destinazione di HEAD e i checksum dei pacchetti. Gli orari qui sotto sono italiani. Il file [GitHub-radice.csv](GitHub-radice.csv) riporta i dieci SHA e i collegamenti.

| Elemento | Ultima modifica pubblica | Pubblico | Candidato | Implicazione |
|---|---|---|---|---|
| RpConnector-ChatGPT.zip | 9 dicembre, 16:39 | 1.0.9 | 1.0.10 | Cambiano il manifest e la skill di configurazione. Il generatore è in Dipendenze |
| BrowserExtension/ | 11 dicembre, 13:46 | 2.0.30 | 2.0.31 | Cambiano 8 file su 412. L’ID dell’estensione rimane uguale |
| RpSuite-WordPress.zip | 11 dicembre, 13:46 | 2.0.64 | 2.0.66 | Il gateway, la sessione operativa e il catalogo di ripiego sono in questo ZIP |
| RpSuite-Local.exe | 30 novembre, 08:45 | Launcher di rebuilt.8 riutilizzato fino a .58 | Launcher ricompilato | Agente Python, runtime e componenti accessori hanno una cronologia distinta dentro Dipendenze |
| Setup.exe e Dipendenze/ | 11 dicembre, 18:11 | 3.1.0.83-rebuilt.58 | 3.1.0.83-rebuilt.60 | Aggiornamento coordinato necessario per il nuovo launcher e l’agente |

La distribuzione .58 indica [e3a9c4b](https://github.com/RpSystemAg/RpSuite/commit/e3a9c4b0e23e479cb2737a3288d9bf78d66f2f60) in RELEASE-SOURCE.txt. Ho confrontato i file pubblici e i relativi hash. La data del launcher non descrive da sola la versione completa del servizio. Né LICENSE né .gitattributes necessitavano modifiche. I [46 file modificati](Modifiche.csv) sono indicati rispetto alla base di recupero, con motivazione, hash e collegamento.

## RpConnector e contratto ChatGPT

**La scoperta è dinamica entro un perimetro definito.** Il pacchetto base non contiene un elenco di tutte le azioni né un endpoint del negozio. Il gateway tenta la discovery online di WordPress e ha uno snapshot di riserva. Il client espone nove strumenti. Il catalogo interno del candidato contiene 135 descrittori MCP, 1.377 identificativi di capability verificati dal test di inventario, 10.020 workflow e 40.770 destinazioni di fase. I nove ingressi pubblici consentono ricerca, descrizione, esecuzione strutturata e controllo del lavoro. Questi conteggi misurano entità diverse. Nessuno dimostra da solo che tutti gli esecutori siano raggiungibili.

- [Inventario di 92 percorsi](RpConnector-sorgenti.csv) con sorgenti, registro, gateway, frammenti MCP, test, generatori, versioni e SHA. Il riferimento temporale è l’ultima modifica tracciata del contenuto nel ramo sorgenti. Per un file ritirato si riporta il predecessore. Non attribuisco un significato funzionale a ogni modifica di data o di formato.
- [Confronto dei nove membri](RpConnector-ZIP.csv) fra ZIP pubblico, candidato e configurato. Gli otto membri di base comprendono plugin.json, README, logo e cinque skill. La configurazione aggiunge soltanto mcp.json. Le sei risorse invariate servono ancora per installazione, identità visiva, continuità, controllo e distribuzione. L’esecuzione di ciascuna skill dentro ChatGPT rimane da dimostrare.
- [Matrice dei nove strumenti](MCP-strumenti.csv) ottenuta interrogando il manuale del connettore esistente in sola lettura e confrontando input, output e annotazioni con i file di entrambe le versioni. Il gateway 2.0.64 esponeva una descrizione online abbreviata per command e recover rispetto allo snapshot. Gli schemi di input e output coincidono. Nel nuovo snapshot cambiano le quattro annotazioni di recover, in modo intenzionale. La nuova regressione confronta anche titolo, descrizione, schemi OAuth e metadati con la definizione PHP.
- Il vecchio mcp.json sorgente puntava a un solo sito. Non veniva incluso nello ZIP pubblico. È stato rimosso dal percorso portatile. Il manifest privato è stato separato senza cambiarne i byte. Il file published-versions.json descrive registrazioni storiche, tra cui 1.0.8. Non attesta la release corrente del workspace e non è stato usato per ridefinire identità private.
- Il configuratore verifica challenge Bearer, issuer, risorsa, DCR, PKCE S256 e compatibilità dei metadati dichiarati. Mantiene gli scope prstudio.read e prstudio.write. Rifiuta il profilo esplicitamente incompatibile e impedisce la sovrascrittura dello ZIP collegato. Sette test comprendono TLS locale, endpoint sotto directory, variante rest_route, rifiuti e concorrenza. Le quattro combinazioni fra generatori e archivi .58/.60 hanno prodotto un archivio collegato di nove membri con endpoint sintetico verificato.
- Nel gateway sono stati corretti il riferimento ai metadati OAuth in caso di scope insufficiente, la serializzazione di un risultato JSON-RPC vuoto e il controllo della mappa inputResponses di tasks/update. La famiglia di job provata non richiede input pendenti. Il polling del job originario rimane necessario quando la risposta è intermedia. Nessuna garanzia che ogni client usi l’estensione Tasks.
- **Recupero con effetti**. La descrizione precedente indicava sola lettura anche se chiusura o annullamento possono rilasciare il backup e la verifica di un redirect contatta il sito. Il candidato dichiara queste possibilità e i relativi scope. La consultazione dello stato continua a usare il percorso di lettura. Non si può dedurre l’applicazione di un’operazione dal solo esito del comando.

**Riferimenti verificati.** La [guida OpenAI al pacchetto](https://developers.openai.com/plugins/build/plugins#configure-mcp-authentication) richiede per OAuth il profilo extensions["com.openai"].auth. Lo [schema MCP generico 1.0.0](https://agent-plugins.org/schemas/1.0.0/mcp.schema.json) vieta campi aggiuntivi nel server HTTP e rifiuta il file esteso completo. Ho validato separatamente il nucleo generico e i campi specifici di OpenAI. Il file destinato a ChatGPT conserva l’estensione. Entrambi i manifest plugin superano lo [schema plugin 1.0.0](https://agent-plugins.org/schemas/1.0.0/plugin.schema.json). La [guida OAuth](https://developers.openai.com/plugins/build/auth) e la [procedura di collegamento](https://developers.openai.com/plugins/deploy/connect-chatgpt) distinguono discovery, consenso e installazione nel client.

Il gateway include MCP [2026-07-28](https://modelcontextprotocol.io/specification/2026-07-28), con profili precedenti 2025-11-25, 2025-06-18 e 2025-03-26. Il controllo si riferisce ai metodi esercitati dalle fixture di protocollo, senza estendere il risultato a ogni combinazione di client e versione. Riferimenti specifici per [strumenti](https://modelcontextprotocol.io/specification/2026-07-28/server/tools), [autorizzazione](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization) e [task](https://modelcontextprotocol.io/extensions/tasks/overview).

## Chrome, Native Messaging e Local

Ho ricostruito la corrispondenza fra i [412 file](Chrome-file.csv) della cartella pubblica, gli oggetti Git del commit, i due ZIP Chrome e la copia accanto al processo Local. Ogni file della copia installata corrisponde alla versione pubblica. Il controllo non identifica da solo il codice già caricato in ogni profilo. Le varianti con cartella e Web Store contengono gli stessi byte dei membri dopo la normalizzazione del percorso. Non ho pubblicato sul Chrome Web Store.

| Controllo | Evidenza | Limite |
|---|---|---|
| Identità | Manifest V3, Chrome minimo dichiarato 125, ID ocpopmjnfhmpbijhghggejdohfakfkpg uguale, stessi permessi e script di avvio | Chrome 125 non eseguito. I permessi estesi per debugger, siti HTTP/HTTPS, cronologia, download e preferiti richiedono un profilo autorizzato |
| Esecuzione | Chrome installato 159.0.8154.58. Prove reali con [Chrome for Testing stabile 159.0.8154.59](https://googlechromelabs.github.io/chrome-for-testing/), Playwright e profilo isolato | Nessun test su tutti i canali di Chrome, su Edge o su ogni profilo |
| Worker e pagina | 210 test Node superati. Test ZIP con worker, pannello, persistenza al riavvio e DOM. Ulteriori 69 scenari MV3 con CDP, SPA, iframe esterno, navigazione ritardata, schermate, upload, download, schede, ripresa e riconnessione | Scenari strumentati su siti sintetici. Nessuna certificazione di tutti i domini e di tutte le operazioni console/rete |
| Native Host e Playwright | Worker completo, richiesta bootstrap, processo C# su stdio, Local HTTP, WebSocket, fill e click, DOM indipendente, ripetizione controllata, due avvii. Funziona nella fixture anche con estensione .30 e agente candidato o con .31 e agente sorgente .58 | Il test sostituisce la porta di lancio di Chrome e usa porta locale e identità effimere. La revisione automatica ha respinto la registrazione HKCU temporanea. La catena completa del nuovo pacchetto con registrazione Windows reale resta aperta |
| Local osservato | Processo launcher e Native Host attivi, API locale disponibile sulla porta 19487, build .57, pairing memorizzato, un bridge collegato, protocollo estensione 2, Playwright 1.65.3 | Il controllo remoto ha rilevato due dispositivi online e cento record attivi, senza prova che tutti siano raggiungibili. Nessun comando operativo sul negozio |

Il bridge usava un valore non aggiornato nella pubblicazione della connessione dopo un distacco. Ora legge lo stato corrente e invalida la connessione prima della chiusura asincrona del socket. L’estensione pagina visite e preferiti tramite offset e next_offset. Il riscontro di una nuova visita richiede un nuovo ID. Creazione di preferiti e avvio dei download controllano identità, destinazione e stato pertinente. Un download avviato non implica che tutti i byte siano stati salvati. Riferimenti di Chrome su [ciclo di vita](https://developer.chrome.com/docs/extensions/develop/concepts/service-workers/lifecycle), [Native Messaging](https://developer.chrome.com/docs/extensions/develop/concepts/native-messaging), [cronologia](https://developer.chrome.com/docs/extensions/reference/api/history) e [download](https://developer.chrome.com/docs/extensions/reference/api/downloads).

La prova test_live_service_distinguishes_unreachable_device_from_saved_pairing riproduce Local attivo con endpoint remoto irraggiungibile. Il nuovo servizio distingue presenza del processo, disponibilità HTTP, credenziali salvate, esito e anzianità dell’ultimo polling, heartbeat ed esito delle consegne. Un comando va dichiarato riuscito solo con la propria postcondizione. Durante un task lungo un thread dedicato aggiorna la presenza. L’outbox prosegue la riconsegna delle ricevute oltre il vecchio ottavo tentativo, con backoff e vincolo all’identità di pairing. Non riesegue l’operazione per ritrovare la risposta. Sono passati 113 test Windows, inclusi quelli su 7-Zip, dopo aver reso disponibili il percorso del modulo e il runtime 7-Zip nella sessione di test.


## WordPress, WooCommerce e ciclo di vita

Ho ripreso [398921c](https://github.com/RpSystemAg/RpSuite/commit/398921ca60d910d229d27fbe781e0312a1d6be95) e il suo successore [674d85c](https://github.com/RpSystemAg/RpSuite/commit/674d85cbb025e3dd3f95b82c40aa390dc12dc8fa), verificando il tag rpsuite-build-nonfile-recovery-20261211-674d85c. Su 398921c Suite e QA Factory erano fallite. Il successore corregge l’assegnazione alla matrice QA. Per 674d85c sono riusciti [Suite](https://github.com/RpSystemAg/RpSuite/actions/runs/48862392912), [QA Factory](https://github.com/RpSystemAg/RpSuite/actions/runs/48862393026), [Build](https://github.com/RpSystemAg/RpSuite/actions/runs/48862392927) e [CodeQL](https://github.com/RpSystemAg/RpSuite/actions/runs/48862392968). Il relativo riepilogo di copertura riportava già BLOCKED. Ho ripetuto i 35 controlli dedicati, i 53 test QA e la prova integrata del precedente ZIP con SHA-256 `971e3f4b22b53692b9003291458af1444c72b2b40886f3438581f5fa32c65bf6` su WooCommerce 11.3.1. Le 17 suite WordPress sono state eseguite sul candidato aggiornato.

**Ambiente finale.** Lo ZIP 2.0.66 è stato installato in una copia isolata di [WordPress 7.2](https://wordpress.org/download/releases/) con [WooCommerce 11.3.2](https://github.com/woocommerce/woocommerce/releases/tag/11.3.2), PHP 8.5.13 e MariaDB 11.8.8. Il runner verifica inventario, hash e corrispondenza col sorgente e intercetta le e-mail e le richieste HTTP di WordPress verso l’esterno. Il profilo QA Factory distinto utilizza WordPress 7.1.5 e WooCommerce 11.3.1. Versioni del tema e degli altri plugin del negozio non inventariate in questa sessione.

**Correzioni.** Ho riprodotto il rifiuto della diciassettesima sessione. Ora il codice ammette 41 sessioni nella fixture, confronta le 40 precedenti e conserva un piano di 151 passi. Il test di integrazione apre 20 prenotazioni durevoli da processi concorrenti. Restano 512 KiB per lo stato di un singolo lavoro e 32 MiB per il relativo contenitore di backup. Il superamento produce un errore esplicito, non un taglio silenzioso di piano, giornale o cambiamenti. Una scrittura incompleta del backup viene rifiutata. La ricevuta viene predisposta prima del rilascio del backup e resta invisibile finché il lavoro è attivo. Un test di archiviazione non disponibile dimostra la conservazione di entrambi.

Due scritture riconosciute su oggetti distinti possono coesistere. Una scrittura sullo stesso oggetto resta bloccata. La riserva è per post/prodotto, termine o ordine. Restano esclusivi gli effetti dall’impronta sconosciuta, le configurazioni globali e i lavori legacy che non permettono di provare l’indipendenza. Il lock d’installazione serializza ancora le transizioni e l’esecuzione tipizzata. L’opzione condivisa deve essere riletta e riscritta in blocco. Questi limiti e il controllo globale delle code nella chiusura amministrativa impediscono di garantire parallelismo arbitrario o scalabilità illimitata.

| Operazione recuperabile | Evidenza indipendente | Esclusioni principali |
|---|---|---|
| File | Percorso esatto, backup, digest atteso, rilettura completa sul disco | Prove visuali o piani misti non coperti |
| Metadati SEO e media | Riga unica o assenza verificata, tipo, chiave e valore su post o termine | Chiavi generiche, valori serializzati o duplicati |
| Prodotto semplice | Titolo, descrizione e descrizione breve. Controllo di prezzo, stock, termini e tabella lookup | Varianti, creazione, cancellazione e aggiornamenti misti arbitrari |
| Prezzo e stock | Prezzo regolare, quantità positiva gestita, anche nella stessa mutazione. Rilettura di metadati e lookup. Quantità parziale respinta | Sconti, vendite pianificate, soglie di esaurimento, transizioni di stato |
| Tassonomia | Descrizione di un termine esistente, identità, tassonomia, nome, slug e genitore | Creazione, fusione, spostamento |
| Configurazione | Nome o descrizione del sito, verifica delle due opzioni e del sito | Altre opzioni e configurazioni di terzi |
| Ordine | Modifica del contenuto di una nota esistente con verifica del tipo, dell’ID e dell’ordine proprietario | Stato, pagamenti, rimborsi, invii, creazione di note e cancellazioni |
| Workflow ed effetti esterni | Nessuna attestazione generale. L’operazione composta prezzo e stock è coperta nel singolo aggiornamento nativo | Più mutazioni indipendenti e ricevute provider senza riscontro affidabile restano aperte |

I verificatori calcolano l’obiettivo prima dell’effetto e confrontano letture persistenti ripetute. Una corrispondenza dimostra lo stato osservato. Non dimostra quale processo lo abbia prodotto. L’interruzione prima dell’effetto non è accettata come successo. Il recupero amministrativo controlla ruolo, nonce, conferma, anzianità, impronta invariata e code inattive. La verifica della pagina pubblica è rimasta parziale per assenza del provider di cache nella fixture, anche con HTTP 200. Riferimenti delle API verificate per [opzioni](https://developer.wordpress.org/reference/functions/update_option/), [tassonomie](https://developer.wordpress.org/reference/functions/wp_update_term/), [note](https://developer.wordpress.org/reference/functions/wp_update_comment/) e [ordini WooCommerce](https://developer.woocommerce.com/docs/features/high-performance-order-storage/recipe-book/).

## Matrice dei percorsi richiesti

| # | Percorso | Risultato osservato e confine |
|---|---|---|
| 1 | ChatGPT → WordPress | Lettura di salute e manuali sul connettore esistente. Scritture su WordPress reale in isolamento tramite dispatcher con identità sintetica, verifica SQL e disco. Manca una scrittura dalla chat autenticata verso il candidato |
| 2 | ChatGPT → Local | Coda WordPress e agente isolato, persistenza e riscontro filesystem nel collaudo ospitato. Manca la chiamata da una chat collegata al candidato |
| 3 | ChatGPT → Chrome | Browser reale con verifica DOM. Manca l’intera catena chat, OAuth e avvio nativo del nuovo pacchetto |
| 4 | Arresto prima e dopo | Otto arresti PHP intenzionali con codice 77, nuova lettura da processo indipendente. Un caso prima della modifica e sette dopo |
| 5 | Recupero da nuova autorizzazione | Negazione al proprietario differente e chiusura amministrativa in WordPress. Non provato il ciclo completo di nuovo consenso ChatGPT |
| 6 | Timeout e risposta persa | Recupero della ricevuta, replay con stesso identificativo e blocco dei conflitti. Effetti esterni non coperti |
| 7 | Riavvio | Worker, browser e agente riavviati nelle fixture. Nuovi processi PHP leggono il database. Nessun riavvio del PC fisico né prova completa di riavvio del servizio database |
| 8–9 | Concorrenza | Scritture disgiunte, conflitto sulla stessa risorsa e due finalizzazioni concorrenti. Una sola chiusura riuscita |
| 10 | Oltre 16 | 41 sessioni nella fixture e 20 riserve nel database reale. Nessuna espulsione |
| 11 | Aggiornamento parziale | Quattro combinazioni HTTPS configuratore/ZIP e due combinazioni incrociate Chrome/Local. Nessuna matrice esaustiva delle vecchie installazioni |
| 12 | Pacchetti esatti | Controlli di integrità, installazione, upgrade, riparazione e accettazione descritti sotto. Nessun aggiornamento del negozio |

Il test commerciale ha riletto prodotti e prezzi, creato un carrello di due unità con subtotale 34,90 e verificato l’ordine non pagato prodotto dal checkout. Le prove ospitate usano esclusivamente dati di test. Non risultano collaudati provider di pagamento, e-mail al cliente o sistemi fiscali esterni.

## GitHub e sbarramento di rilascio

Il primo [tentativo di build](https://github.com/RpSystemAg/RpSuite/actions/runs/48955867663) si è fermato con exit 7 durante la riparazione di un’installazione incompleta in Program Files. Il launcher ricompilato aveva un hash assente dall’elenco delle coppie ammesse. Ho riprodotto il rifiuto, ricompilato il launcher e il Native Host con Roslyn deterministico e aggiunto la coppia verificata, conservando quelle precedenti. Il builder ora verifica la coppia prima del packaging. Il test negativo con un host diverso viene respinto. La [build corretta .59](https://github.com/RpSystemAg/RpSuite/actions/runs/48956687375) è riuscita. L’ulteriore correzione di recover richiede il candidato .60.



### Esiti sullo SHA 5d5133387eeaadcb35cd81befe1cdd5b27eee452

| Controllo GitHub | Esito | Che cosa dimostra |
|---|---|---|
| [Suite checks](https://github.com/RpSystemAg/RpSuite/actions/runs/48957262089) | Riuscito | Controlli automatici del sorgente |
| [Candidate Local Agent CodeQL](https://github.com/RpSystemAg/RpSuite/actions/runs/48957262108) | Riuscito | Zero segnalazioni nello specifico perimetro Python apps/windows/agent |
| [QA Factory](https://github.com/RpSystemAg/RpSuite/actions/runs/48957262181) | Riuscito | Misurazione completa prodotta. Il risultato interno è BLOCKED |
| [Build and verify](https://github.com/RpSystemAg/RpSuite/actions/runs/48957262140) | Riuscito | Tutti i passaggi completati, inclusi installazione pulita, upgrade Program Files, configuratore, prova integrata e attestazioni |

**Perché non ho pubblicato.** Il [controllo di rilascio](https://github.com/RpSystemAg/RpSuite/blob/5d5133387eeaadcb35cd81befe1cdd5b27eee452/tools/qa_factory_gate.py) richiama la [verifica di copertura](https://github.com/RpSystemAg/RpSuite/blob/5d5133387eeaadcb35cd81befe1cdd5b27eee452/tools/qa_full_system.py). Rieseguito sullo SHA esatto, ha confermato CodeQL e rifiutato la copertura operativa. La [regola documentata](https://github.com/RpSystemAg/RpSuite/blob/5d5133387eeaadcb35cd81befe1cdd5b27eee452/docs/qa-reliability.md) richiede riscontri effettivi per ogni voce. La precedente pubblicazione sperimentale .58 non costituisce autorizzazione a ripetere una deroga. Ho lasciato invariati soglie, stato di copertura e branch predefinito.

| Perimetro | Superate | Parziali | Mancanti | Totale |
|---|---:|---:|---:|---:|
| Tutte le verifiche richieste | 17.805 | 41.064 | 26.260 | 85.129 |
| Solo RpConnector | 14 | 1 | 6 | 21 |
| Solo Chrome | 479 | 29 | 44 | 552 |
| Integrazione | 14 | 0 | 17 | 31 |

I conteggi riguardano requisiti di prova. Una prova mancante non equivale a un difetto accertato. Sono parziali 40.770 fasi compilate senza prova dell’effetto. Le 6 voci mancanti del connettore riguardano le 5 skill da eseguire nel client e la misurazione interna del file CMD. Il configuratore Python raggiunge 161 righe su 179, 11 funzioni su 12 e 60 rami su 72. Il test ospitato esegue il CMD, ma questo non produce una misurazione di copertura batch. Le prove esterne non sono state trasformate manualmente in PASS. Vedi [ripartizione completa](Copertura.csv) e [dettaglio delle prove prioritarie](Prove-mancanti-prioritarie.csv).

**Provenienza e pacchetti.** Ho scaricato l’[artefatto tecnico GitHub](https://github.com/RpSystemAg/RpSuite/actions/runs/48957262140/artifacts/16609618644), con scadenza dichiarata il 19 dicembre 2026 alle 09:30 UTC, e il [verbale di accettazione](https://github.com/RpSystemAg/RpSuite/actions/runs/48957262140/artifacts/16609768247). GitHub può richiedere l’accesso per scaricarli. L’archivio tecnico non è una release. La radice rispetta le dieci voci richieste. Ho ricalcolato tutti i 1.139 digest registrati nel manifest, confrontato tutti i 2.911 file dell’archivio sorgente e verificato le sette attestazioni con repository, identità del workflow e SHA vincolati. Queste attestazioni non certificano la firma Authenticode. Il [confronto dei nove hash](SHA256-pacchetti.csv) comprende anche sorgenti e Native Host.

| Pacchetto GitHub candidato | SHA-256 |
|---|---|
| RpConnector-ChatGPT.zip | `2f10e3f98876b574f2b72be1c885dd22c8732ac92ab9d1772ca8c282125a4483` |
| RpSuite-Chrome-2.0.31.zip | `5733a7125d38e3c125bdaa57881bf3e0c0c8dc2955f01d2da918eb7ebe97d715` |
| RpSuite-WordPress.zip | `eb86b7dbf25f950cfbad84fec0150a7529c8419d92f029beabb20c587130630d` |
| RpSuite-Local.exe | `b72a6cf8bb55ec0571f0d737c00b851ba6462c41812df76aa5d3e45257045743` |
| Setup.exe | `6c0f334abfc1e1e94bf2e79012adf1772ba5c9c6cce03b53e545fe82e0aa88ce` |

Per ripetere i due controlli aggiuntivi, copiare gli script da verifica/ in una cartella di laboratorio, con la distribuzione estratta in delivery60/, i quattro ZIP locali in rebuilt60/, public-sums.txt della .58 e Chrome for Testing in chrome/chrome-win64/. Creare outputs/ accanto alla cartella di laboratorio. Dalla radice del sorgente, eseguire chrome60.py con Playwright e compare60.py passando a quest’ultimo il percorso della cartella di laboratorio. Le prove sono vincolate ai digest di questo candidato.

La ricostruzione locale ha prodotto quattro ZIP con hash diversi. Nomi, ordine e byte decompressi coincidono integralmente. Le dimensioni compresse differiscono per 8 membri del connettore, 654 di WordPress e 110 di ciascuna variante Chrome. La riproducibilità binaria fra ambienti rimane aperta. Per l’accettazione valgono i digest GitHub. Ho quindi ripetuto i sette test del connettore includendo il CMD e il Python incorporato della distribuzione, e il test MV3 puntando al vero archivio Chrome scaricato, con controllo del suo digest prima del caricamento. Ho ripetuto anche l’integrazione sullo ZIP WordPress di GitHub.

Il verbale ospitato registra cinque prove correlate superate, con prezzo letto tramite Store API, rifiuto per stock insufficiente, checkout contrassegno simulato con giacenza finale 3, lettura tramite Local, mutazione con riavvio senza duplicazione e pagina in Chromium verificata anche via HTTP. Indica espressamente tre verifiche residue, ossia sessione OAuth ChatGPT, estensione con Native Messaging e accettazione funzionale completa. Non è stato impiegato il collegamento al negozio per simulare un client di prova.

## Riproduzione e prove

Il [fascicolo QA](Evidenze-QA.zip) separa il riferimento precedente, le build locali, i test isolati e le prove GitHub. Contiene le matrici CSV, i log, le misure e il risultato del controllo di pubblicazione. I percorsi utente nei log locali sono abbreviati. Il sorgente esatto deve essere estratto senza conversione di fine riga. I comandi vanno eseguiti dalla radice sorgenti in un ambiente di test, con le dipendenze disponibili. Le variabili indicano percorsi del laboratorio, con una cartella di lavoro vuota e i pacchetti GitHub verificati in `$delivery`.

```powershell
git rev-parse HEAD
php -n tests/integration/test-admin-work-recovery.php apps/wordpress/rpsuite-unified-control
python -B -m unittest discover -s tests/qa -v
python -B tools/qa_runner.py --scope wordpress --workers 4 --state "$lab/state" --report "$lab/results.json"
python -B tools/check_delivery_layout.py "$delivery"
$env:RPSUITE_QA_CONNECTOR_DELIVERY = $delivery
python -B tests/integration/test_chatgpt_distribution.py -v
node --test apps/chrome/tests/*.test.mjs
$env:RPSUITE_QA_CHROMIUM = $chrome
python -B tests/integration/test_chrome_packaged_runtime.py
python -B tools/qa_chrome_extended.py --browser $chrome
python -B tests/integration/test_source_native_bridge.py --chrome $chrome --host-stdio
python -B tools/system_acceptance/admin_recovery.py --wordpress $core --woocommerce $woo --php $php --mariadb $mariaBin --output "$lab/recovery" --plugin-archive "$delivery/RpSuite-WordPress.zip"
python -B tools/qa_factory_gate.py --repo RpSystemAg/RpSuite --source 5d5133387eeaadcb35cd81befe1cdd5b27eee452
```

Le prove dedicate comprendono 37 controlli PHP, 53 test dell’infrastruttura QA e 17 suite WordPress superate. Le 113 prove Windows, 210 Node, 69 Chrome e 7 del connettore hanno ambiti distinti, in parte sovrapposti. L’ultimo comando deve riportare il blocco con gli artefatti correnti. Per i requisiti dell’ambiente vedere [recupero](https://github.com/RpSystemAg/RpSuite/blob/5d5133387eeaadcb35cd81befe1cdd5b27eee452/docs/work-recovery.md) e [workflow della build](https://github.com/RpSystemAg/RpSuite/blob/5d5133387eeaadcb35cd81befe1cdd5b27eee452/.github/workflows/build-distribution.yml).

## Aggiornamento minimo e ritorno alla versione precedente

**Adesso conservare l’installazione attuale.** La procedura seguente riguarda un futuro rilascio che abbia superato il controllo. Una build successiva dovrà avere hash e prove propri.

1. Sospendere la presa in carico di nuovi lavori. Riconciliare le attività pendenti e salvare database, plugin, configurazione gateway, installazione Local, stato, pairing, profilo estensione e pacchetti precedenti con i rispettivi digest. Mantenere separati dati di test e produzione.
2. Aggiornare il plugin WordPress con il gateway incluso per ottenere le correzioni di recupero e il nuovo contratto MCP. Verificare discovery, versione, strumenti e una lettura indipendente. Il solo ZIP ChatGPT non modifica il server. Nessun aggiornamento obbligatorio del core o di WooCommerce è dimostrato da queste prove.
3. Per Local aggiornare insieme launcher, agente e dipendenze. Il binario del Native Host ha lo stesso SHA-256 della .58 e può essere mantenuto se corrisponde alla coppia verificata. Usare Setup.exe per installazione nel profilo, l’updater corrispondente per Program Files o sostituire l’intera distribuzione portatile ad agente chiuso preservando lo stato esterno. Verificare pairing, heartbeat, consegna di un task sintetico e riscontro. Non è prevista una disinstallazione preventiva.
4. Per le correzioni browser aggiornare BrowserExtension nella posizione già caricata e ricaricare l’estensione. Verificare ID, versione, connessione e DOM. È possibile tenere profilo e abbinamento se superano la prova. Le combinazioni miste sono state provate solo nei casi descritti sopra.
5. Per adottare manifest e skill 1.0.10 rigenerare RpConnector-ChatGPT-Collegato.zip con il configuratore della stessa release in una cartella senza un precedente ZIP di destinazione. Verificare URL, consenso e strumenti nel client. Mantenere la connessione già valida dove endpoint, autorizzazioni e discovery restano corretti. Un aggiornamento del gateway da solo non richiede necessariamente una nuova registrazione. Non sostituire automaticamente le credenziali.

**Rollback.** Fermare nuove consegne, acquisire le ricevute e isolare le operazioni incerte. Ripristinare pacchetti e stato compatibili dell’installazione salvata. La [distribuzione pubblica di riferimento](https://github.com/RpSystemAg/RpSuite/tree/997e0a5058a6ae22d3a30f604fea426d1dfb52e3) contiene WordPress 2.0.64, Chrome 2.0.30 e connettore 1.0.9. Per il PC osservato conservare la copia Local .57 effettiva. Ripristinare la combinazione precedente di launcher, dipendenze e host, poi ricaricare l’estensione e verificare consenso, coda e postcondizioni. Evitare ripristini indiscriminati del database che cancellino ordini successivi, ripetizioni automatiche di mutazioni e sostituzione di autorizzazioni più recenti. Il rollback completo in produzione non è stato eseguito.

