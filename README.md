# RpSuite

RpConnector e l’estensione Chrome o Edge sono i componenti principali. Il gateway HTTPS di RpConnector autentica ChatGPT e l’estensione, consegna i job browser e conserva gli esiti e gli artefatti. Queste operazioni funzionano anche senza WordPress. Il plugin integra le operazioni WordPress e WooCommerce quando il sito è configurato e disponibile.

Il gateway è distribuito in `Dipendenze/RpConnector-Gateway.zip`. Per installazione, OAuth, pairing ed eventuale collegamento WordPress, consulta la [guida di installazione](Dipendenze/INSTALLAZIONE.md).

## ChatGPT web

Usa l’URL del gateway autonomo per configurare il server MCP e autorizzarlo. Il [collegamento a ChatGPT web](Dipendenze/Sorgenti/integrations/chatgpt/INSTALLAZIONE-WEB.md) descrive anche l’uso dello ZIP del connettore.

## Stato e tracciabilità

Sorgenti modificabili: `Dipendenze/Sorgenti`. Le versioni precedenti sono recuperabili dalla cronologia Git, non dalla distribuzione corrente. `Dipendenze/RELEASE-SOURCE.txt` identifica il commit sorgente esatto dei pacchetti ripristinati; non attesta una release approvata. Il completamento della bonifica, il collaudo e l'adeguamento dei gate sono obbligatori.

## Regola inderogabile del proprietario: branch ufficiale unico

L'unico branch di lavoro, integrazione, pubblicazione e consegna per RpSystemAg/RpSuite e RpConnectorSystem. Vale per ChatGPT, Codex, Copilot, qualsiasi agente AI e collaboratore. Ogni modifica, sorgente, pacchetto, documentazione e prova QA deve confluire nel branch ufficiale. Vietato creare nuovi branch locali o remoti, tag anche tecnici o temporanei, release parallele, cartelle di distribuzione provvisoria o build di collaudo separate. Vietato usare PR da branch alternativi come consegna. Non lasciare risultati in worktree, commit distaccati, artifact CI o archivi alternativi come unica copia. I test possono usare ambienti isolati ma non costituiscono una distribuzione alternativa.

Aggiornare tutti i componenti nelle posizioni canoniche della distribuzione, con sorgenti esatti, tracciabilita e SHA-256 coerenti. Conservare solo una distribuzione corrente; le versioni passate sono nella storia Git. Le prove QA vanno registrate nel ramo ufficiale senza duplicare i pacchetti. I controlli CI devono essere eseguiti sul ramo ufficiale; usare push fast-forward e verificare lo SHA remoto. Non usare tag per attivare CI. Adeguare i generatori e i workflow sorgente al ramo ufficiale prima della prossima generazione, preservando la provenienza delle build gia prodotte.

Pubblicazione sul ramo ufficiale non significa certificazione o autorizzazione a installare in produzione. Non falsificare, disabilitare o eludere i controlli; riportare esattamente eventuali esiti mancanti o falliti, correggerli nel ramo ufficiale. Non modificare la produzione senza autorizzazione. Non cancellare storia, non fare force-push. Eventuali vecchi riferimenti si rimuovono soltanto dopo aver verificato che il loro contenuto e la tracciabilita siano preservati nel ramo ufficiale. Nessuna eccezione autonoma a questa regola.


### Cadenza e applicazione obbligatorie - NESSUNA ECCEZIONE

Il punto di partenza corrente e rebuilt.60; tutte le modifiche successive devono proseguire esclusivamente sul branch RpConnectorSystem. NESSUNA ECCEZIONE, neppure per test, collaudo, CI, sicurezza, debug, emergenza, agenti o distribuzione. Non creare tag o branch alternativi per alcuna ragione. Durante il lavoro attivo effettuare e verificare un aggiornamento visibile sul remoto almeno ogni tre minuti (180 secondi): commit e push incrementali coerenti, oppure aggiornamento reale del registro di lavoro con stato, test, blocchi e prossima operazione se non ci sono modifiche di codice da consolidare. Vietati commit vuoti, stato inventato e pubblicazioni duplicate. Alla fine di ogni operazione verificare SHA remoto, file e risultati CI; se il push fallisce, risolvere immediatamente la causa e dichiarare il blocco, senza cambiare destinazione. Eseguire i controlli CI direttamente sul branch ufficiale dopo ogni push, mantenendo visibili esiti reali, senza certificare come funzionante cio che non e verificato.
