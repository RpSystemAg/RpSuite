# Certificazione operativa — regole fondamentali n. 1 e n. 2

## REGOLA FONDAMENTALE N. 2 — prevenzione e rimozione dei blocchi strutturali del lavoro quotidiano

**RpSuite deve consentire di completare il lavoro reale dell'utente, non soltanto eseguire singoli comandi. Prevenire, individuare, correggere e ricollaudare i blocchi strutturali che interrompono il lavoro quotidiano è un obbligo primario, permanente e non derogabile, al pari della regola fondamentale n. 1.**

- Applicare questa regola a ogni nuova funzione, integrazione, modifica, riparazione, analisi, aggiornamento e rilascio, nonché al riesame sistematico delle funzioni esistenti e dei PASS pregressi. Prima di intervenire identificare le dipendenze condivise, i flussi utente interessati e le regressioni note; dopo l'intervento verificare nuovamente tutti gli scenari critici pertinenti, sulla stessa distribuzione canonica e, per l'accettazione, attraverso il client ChatGPT reale. Non limitarsi a testare la funzione appena modificata.
- Trattare come prioritari i difetti trasversali che impediscono il completamento: OAuth, pairing, sessioni e autenticazione esterna, scelta deterministica di dispositivo/profilo/lane/scheda, ownership, stabilità CDP, navigazione/redirect, interazioni e verifica degli effetti, job orfani o bloccati, lease scaduti o sostituiti, timeout, code, concorrenza, persistenza, checkpoint, recupero, artefatti, isolamento dei guasti e autonomia da WordPress. Includere anche errori console e Trusted Types/CSP, accessibilità e ripetibilità prestazionale quando pertinenti.
- Un lavoro pendente, interrotto o abbandonato non deve bloccare indefinitamente lavori indipendenti. Riconciliare lo stato effettivo di job, lease, risorse, proprietario ed effetti; conservare evidenze e dati di rollback; recuperare lo stesso lavoro o liberare in sicurezza soltanto le risorse non più necessarie. Non usare la sola anzianità come prova di assenza di effetti, non cancellare lavori o sessioni altrui, non ripetere mutazioni dall'esito incerto e non indebolire le autorizzazioni.
- Le operazioni lunghe, incluse scansioni, crawl integrali, audit e workflow, devono avanzare con unità di lavoro limitate, checkpoint durevoli, progressi osservabili e continuazione sullo stesso identificativo. Verificare recupero dopo timeout, disconnessione, riavvio del browser/gateway e interruzione del client; controllare completezza rispetto al perimetro richiesto, assenza di duplicazioni e integrità del risultato finale. Un campione non sostituisce un lavoro integrale; non rimuovere indiscriminatamente timeout, limiti o gate di sicurezza.
- Gestire i blocchi esterni (ad esempio limite sessioni Semrush o autenticazione richiesta) con diagnosi esplicita, sospensione circoscritta, indicazione dell'azione autorizzata necessaria e ripresa verificata dopo la risoluzione. Non aggirare policy, CSP/Trusted Types, consenso, rate limit o controlli di accesso; distinguere il difetto di RpSuite dal limite del fornitore o dal difetto della pagina. Un blocco esterno non autorizza un PASS dello scenario non completato.
- Trasformare ogni blocco reale segnalato o osservato in una regressione permanente tracciabile: identità, versione, prerequisiti, riproduzione, causa, priorità, impatto, correzione, oracolo indipendente, evidenza e stato. Riesaminare il registro delle regressioni a ogni intervento e campagna di accettazione, incluse quelle già dichiarate risolte. Se ricompare un difetto, invalidare l'attestazione operativa interessata fino a correzione e nuovo collaudo; preservare storia e denominatori.
- I blocchi strutturali critici hanno precedenza sullo sviluppo secondario e sul semplice incremento delle percentuali QA. Il lavoro indipendente può proseguire se non aggrava il blocco, ma nessun rilascio o dichiarazione di utilizzabilità complessiva è ammissibile con regressioni critiche aperte o non ricollaudate. Verificare gli scenari completi in condizioni normali e avverse applicabili, con pacchetti canonici reali, osservazioni indipendenti e condizioni ripetibili (anche rete/cache/viewport per le prestazioni). Test isolati, mock, assenza di errori e job completati senza risultato verificato non sono prove sufficienti.
- Non fermarsi alla diagnosi, al workaround, alla registrazione o al test scritto: correggere la causa, integrare, rieseguire lo scenario originale e le regressioni correlate, verificare il risultato finale e registrare l'esito. Se un prerequisito o un'autorizzazione impedisce il collaudo, mantenere il gate BLOCKED e documentare il blocco concreto e il passo minimo per rimuoverlo. Nessun deploy non autorizzato, nessuna deroga ai gate, nessuna certificazione artificiale.

Il ledger storico resta immutato. Il percorso operativo è distinto: non importa
PASS tecnici, copertura, alias, fasi o risultati simulati. La coorte è congelata
sul commit f45b0a16216def612b82920efc75857ec66a168d e sulla proiezione delle
25.829 identità operation con requisiti del ledger ufficiale 49289742115
(artefatto 16755653700). Il digest della proiezione è vincolante; la coorte viene
ricostruita dal Git immutabile senza dipendere dalla scadenza dell'artefatto.
Sono mantenute anche le identità di catalogo non direttamente eseguibili:
la classificazione e riconciliazione funzionale non può ridurre il denominatore
automaticamente. Nessun credito per alias o interfacce non provate.

Workflow: Operational usability certification. Produce frozen.json,
observations.json, ledger.json e report.json per lo SHA di distribuzione,
identità dei pacchetti, run/attempt, catalogo corrente e coorte congelata.
Il gate Distribution checks verifica anche il run operativo esatto, ricalcola
il ledger e non accetta un run verde come certificazione del prodotto.

Primo adapter: comando browser_open via MCP HTTP reale, OAuth PKCE, pairing
dall'interfaccia originale MV3, Chromium con archivio canonico installato
senza modifiche, redirect positivo e negativo, isolamento OAuth, conflitto
idempotenza, singola richiesta osservata dal server HTTP, lettura indipendente
della pagina e persistenza del job dopo riavvio del gateway. Esegue due
configurazioni: WordPress assente e WordPress irraggiungibile. Accredita
esclusivamente l'identità commands|browser_open, se entrambe le prove
soddisfano tutti gli oracoli. Nessuna promozione delle altre identità.
Non è una prova Semrush né una prova dell'app ChatGPT reale.

Il PASS dell'operazione è circoscritto al contratto MCP verificato. Il gate
di rilascio resta BLOCKED finché mancano operazioni, interfacce critiche,
accettazione reale ChatGPT o prove della versione distribuita. Le prove
dei verificatori sono test del verificatore, non del prodotto. Gli adapter
successivi devono essere specifici per contratto e generare fatti osservati
da esecuzioni reali; la macchina non ammette dichiarazioni PASS esterne.

I test non accedono alla produzione. Non cambiano i pacchetti canonici,
l'architettura o i gate precedenti. Ogni blocco di layout/pacchetto impedisce
il collaudo operativo; un artefatto mancante non attribuisce alcun credito.

## Estensione del verificatore

Gli adapter sono registrati per identità esatta, digest della definizione contrattuale, requisiti e oracolo. Aggiunto browser_click, con contatore DOM e richieste POST indipendenti, replay, negazione, isolamento e lettura del job dopo riavvio; non eredita PASS da browser_open. Le interfacce critiche richiedono adapter distinti. Il ledger registra anche la differenza delle definizioni congelate, ricostruite dal Git immutabile dal verificatore hosted. La metrica delle identità eseguibili è separata e non sostituisce la coorte originale. La sincronizzazione canonica esistente conserva i gate e rilancia anche la campagna operativa dopo il push dei pacchetti; il rilascio resta bloccato fino a prove reali.

## Estensione operativa Chromium/Edge

Aggiunti sette adapter separati per navigazione, compilazione, pressione tasto, ricaricamento, scroll, chiusura e inventario delle schede. Ogni prova usa una scheda e un nonce indipendenti, l'interfaccia MCP, un oracolo DOM/HTTP separato, replay, negazione dell'altro client e lettura dopo riavvio. La matrice hosted produce evidenze distinte per Chromium e Microsoft Edge, con verifica dell'identità del browser; il gate richiede entrambi. Nessun credito se Edge non permette il caricamento dell'estensione canonica. L'accettazione dell'app ChatGPT reale resta distinta e bloccata se la build installata non è attestata o la lane non autorizza operazioni; non viene sostituita da una chiamata MCP sintetica.

## Ricevute MCP e nuovi oracoli di lettura

Il rifiuto MCP resident usa HTTP 200 con isError=true, structuredContent.ok=false, status=rejected, terminal=true e codice esatto. L'oracolo verifica separatamente il rifiuto del device, la lettura del job da un altro principal e il conflitto di idempotenza, tutti senza job creato. Non e' sufficiente HTTP 200 o un errore generico; gli artefatti precedenti non contengono queste ricevute e non sono promossi. Aggiunti adapter per DOM con redazione dei dati sintetici, accessibilita' con nome/ruolo, stili calcolati e attesa di un elemento che appare durante il job originale. I nuovi adapter richiedono la prova di lettura, negazione, replay e persistenza per ciascun browser e modalita'. I messaggi diagnostici sono limitati alle stringhe definite dal verificatore e ai codici strutturati, senza token OAuth o contenuti di pagina.

## Artefatti e osservazioni runtime

Aggiunti adapter browser_screenshot, browser_pdf, browser_network e browser_core_web_vitals. Le prove degli artefatti recuperano i byte MCP originali, replay e dopo riavvio; verificano digest e associazione al job, rifiuto del resource/read da un altro principal, immagine MCP consegnata e pixel confrontati con una cattura indipendente. Il PDF viene decodificato con Poppler e controllato per contenuto e pagina, non solo signature. Rete: risorsa CSS realmente richiesta e caricata. Vitals: tempi di navigazione e long task indotto nel documento di fixture durante il job reale, confrontati con PerformanceObserver indipendente. browser_wait restituisce un outcome diretto, non una envelope di osservazione. Nessun PASS prima della campagna reale.
