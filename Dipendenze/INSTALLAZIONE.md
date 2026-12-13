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
