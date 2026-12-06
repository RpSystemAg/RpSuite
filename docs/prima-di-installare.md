# Prima di installare RpSuite

`RELEASE-SOURCE.txt` identifica il commit usato per costruire la distribuzione. `SHA256SUMS.txt` contiene gli hash dei file, incluso `Setup.exe`. Consulta il risultato dei [controlli GitHub](https://github.com/RpSystemAg/RpSuite/actions) relativo a quel commit prima di usare il pacchetto.

## Windows e Chrome

`Setup.exe` installa e aggiorna Local nel profilo Windows. Se hai già RpSuite in `C:\Program Files\RpSuite`, usa `Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe` dalla distribuzione approvata. Il setup di aggiornamento cerca l'installazione registrata in quel percorso e conserva il file di configurazione e la registrazione Native Messaging esistente. Prima di procedere controlla i job, prepara il rollback e verifica la firma Authenticode dell'eseguibile.

Per un PC nuovo, usa un installer con firma Authenticode valida e verifica gli hash prima di avviarlo. Estrai tutti i file nello stesso percorso. Carica o ricarica l'estensione nel profilo Chrome previsto e verifica versione e connessione tramite l'API di salute di Local.

## WordPress e gateway

Su un negozio attivo servono il backup mirato dei componenti e una prova di ripristino tramite un accesso hosting indipendente. Verifica le code prima della sostituzione in-place e prova il checkout senza creare ordini o effettuare pagamenti. Applica la [guida coordinata](https://github.com/RpSystemAg/RpSuite/blob/main/docs/installazione.md) per collegare e verificare anche ChatGPT.
