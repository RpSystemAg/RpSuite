# RpSuite — installazione browser e WordPress

> Migrazione in corso: viene rimosso esclusivamente il runtime nativo PC. I componenti obbligatori sono stati ripristinati nelle posizioni canoniche: RpConnector-ChatGPT.zip, RpSuite-WordPress.zip, BrowserExtension, ZIP Chrome portatile e ZIP Chrome Web Store. Gli archivi WordPress e Chrome sono ricostruiti dai sorgenti correnti e verificati byte per byte, ma NON sono una release certificata: l'audit ha ancora rilevato rispettivamente 2226 e 306 occorrenze del runtime ritirato. Stato del sistema completo: BLOCKED. Non installare o aggiornare con queste build finché audit, sicurezza e QA non risultano superati.

## Architettura prevista

ChatGPT si collega al gateway HTTPS WordPress mediante OAuth. L'estensione Chrome si associa direttamente allo stesso WordPress mediante URL e codice di pairing. Le operazioni browser sono eseguite nelle schede autorizzate dell'estensione; quelle WordPress dal plugin. Non è previsto alcun programma, servizio o runtime nativo sul PC.

## Procedura dopo il collaudo della nuova build

1. Scarica i pacchetti dal ramo ufficiale `RpConnectorSystem` e verifica gli SHA-256 e le ricevute QA del commit.
2. Esegui backup e verifica dei job attivi prima di aggiornare WordPress. Installa `RpSuite-WordPress.zip` da Plugin → Aggiungi plugin → Carica plugin.
3. Nel profilo Chrome autorizzato apri `chrome://extensions`, abilita la modalità sviluppatore e carica la cartella `BrowserExtension`, oppure usa il canale Web Store quando pubblicato.
4. In WordPress apri Strumenti → PR STUDIO → Collegamenti. Copia l'indirizzo e genera un codice pairing temporaneo. Inseriscili nell'estensione e verifica il sito associato.
5. In ChatGPT configura il server MCP HTTPS con OAuth oppure usa lo ZIP RpConnector configurato per il sito. Il generatore Python è facoltativo e usa un interprete Python 3 già disponibile, non incluso nella suite.
6. Verifica `prstudio_health`, apertura di una scheda di prova autorizzata, lettura DOM, screenshot, ricevuta del task e assenza di richieste native. Non ripetere scritture incerte: riconcilia l'effetto con l'ID originale.

Per le installazioni esistenti, preservare dati, sessioni e ricevute prima del ritiro del precedente componente. La cancellazione dal repository non disinstalla programmi già presenti sui PC.

## Stato e tracciabilità

Sorgenti modificabili: `Dipendenze/Sorgenti`. Le versioni precedenti sono recuperabili dalla cronologia Git, non dalla distribuzione corrente. `Dipendenze/RELEASE-SOURCE.txt` identifica il commit sorgente esatto dei pacchetti ripristinati; non attesta una release approvata. Il completamento della bonifica, il collaudo e l'adeguamento dei gate sono obbligatori.

## Regola inderogabile del proprietario: branch ufficiale unico

L'unico branch di lavoro, integrazione, pubblicazione e consegna per RpSystemAg/RpSuite e RpConnectorSystem. Vale per ChatGPT, Codex, Copilot, qualsiasi agente AI e collaboratore. Ogni modifica, sorgente, pacchetto, documentazione e prova QA deve confluire nel branch ufficiale. Vietato creare nuovi branch locali o remoti, tag anche tecnici o temporanei, release parallele, cartelle di distribuzione provvisoria o build di collaudo separate. Vietato usare PR da branch alternativi come consegna. Non lasciare risultati in worktree, commit distaccati, artifact CI o archivi alternativi come unica copia. I test possono usare ambienti isolati ma non costituiscono una distribuzione alternativa.

Aggiornare tutti i componenti nelle posizioni canoniche della distribuzione, con sorgenti esatti, tracciabilita e SHA-256 coerenti. Conservare solo una distribuzione corrente; le versioni passate sono nella storia Git. Le prove QA vanno registrate nel ramo ufficiale senza duplicare i pacchetti. I controlli CI devono essere eseguiti sul ramo ufficiale; usare push fast-forward e verificare lo SHA remoto. Non usare tag per attivare CI. Adeguare i generatori e i workflow sorgente al ramo ufficiale prima della prossima generazione, preservando la provenienza delle build gia prodotte.

Pubblicazione sul ramo ufficiale non significa certificazione o autorizzazione a installare in produzione. Non falsificare, disabilitare o eludere i controlli; riportare esattamente eventuali esiti mancanti o falliti, correggerli nel ramo ufficiale. Non modificare la produzione senza autorizzazione. Non cancellare storia, non fare force-push. Eventuali vecchi riferimenti si rimuovono soltanto dopo aver verificato che il loro contenuto e la tracciabilita siano preservati nel ramo ufficiale. Nessuna eccezione autonoma a questa regola.


### Cadenza e applicazione obbligatorie - NESSUNA ECCEZIONE

Il punto di partenza corrente e rebuilt.60; tutte le modifiche successive devono proseguire esclusivamente sul branch RpConnectorSystem. NESSUNA ECCEZIONE, neppure per test, collaudo, CI, sicurezza, debug, emergenza, agenti o distribuzione. Non creare tag o branch alternativi per alcuna ragione. Durante il lavoro attivo effettuare e verificare un aggiornamento visibile sul remoto almeno ogni tre minuti (180 secondi): commit e push incrementali coerenti, oppure aggiornamento reale del registro di lavoro con stato, test, blocchi e prossima operazione se non ci sono modifiche di codice da consolidare. Vietati commit vuoti, stato inventato e pubblicazioni duplicate. Alla fine di ogni operazione verificare SHA remoto, file e risultati CI; se il push fallisce, risolvere immediatamente la causa e dichiarare il blocco, senza cambiare destinazione. Eseguire i controlli CI direttamente sul branch ufficiale dopo ogni push, mantenendo visibili esiti reali, senza certificare come funzionante cio che non e verificato.
