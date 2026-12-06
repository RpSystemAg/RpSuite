# Prima di installare RpSuite

`RELEASE-SOURCE.txt` identifica il commit usato per costruire la distribuzione. `SHA256SUMS.txt` contiene gli hash dei file, incluso `Setup.exe`. Consulta il risultato dei [controlli GitHub](https://github.com/RpSystemAg/RpSuite/actions) relativo a quel commit prima di usare il pacchetto.

## Windows e Chrome

Il setup corrente installa Local nel profilo Windows. La sua procedura di aggiornamento gestisce una precedente installazione nello stesso percorso. Una registrazione Native Messaging attiva che punta a `C:\Program Files\RpSuite` richiede una procedura di upgrade dedicata. Mantieni l'installazione in uso finché quella procedura ha superato un collaudo con pairing, stato, profilo Chrome e rollback.

Per un PC nuovo, usa un installer con firma Authenticode valida e verifica gli hash prima di avviarlo. Estrai tutti i file nello stesso percorso. Carica o ricarica l'estensione nel profilo Chrome previsto e verifica versione e connessione tramite l'API di salute di Local.

## WordPress e gateway

Su un negozio attivo servono il backup mirato dei componenti e una prova di ripristino tramite un accesso hosting indipendente. Verifica le code prima della sostituzione in-place e prova il checkout senza creare ordini o effettuare pagamenti. Applica la [guida coordinata](https://github.com/RpSystemAg/RpSuite/blob/main/docs/installazione.md) per collegare e verificare anche ChatGPT.
