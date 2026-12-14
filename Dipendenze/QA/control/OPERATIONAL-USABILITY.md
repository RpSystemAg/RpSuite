# Certificazione operativa — regola fondamentale n. 1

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
