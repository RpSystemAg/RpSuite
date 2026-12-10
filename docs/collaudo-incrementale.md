# Collaudo incrementale di RpSuite

Il runner esegue fixture già presenti per WordPress, Local, Chrome e distribuzione ChatGPT in processi separati. I risultati riguardano il checkout e l'ambiente di test. Il collaudo operativo si esegue tramite la connessione RpConnector autorizzata.

## Esecuzione sul PC di collaudo

Usa un worktree isolato del commit da verificare. Predisponi Python 3.11 o successivo, PHP e Node disponibili nel PATH. Usa lo stesso ambiente e la stessa directory di stato in tutte le riprese. Per coprire lettura documenti e archivi, installa le dipendenze vincolate in un ambiente virtuale e imposta `RPSUITE_7ZIP` sul binario già verificato per il collaudo. `RPSUITE_PHP` seleziona un interprete equivalente a quello del pacchetto da verificare.

```powershell
python -m pip --isolated install --only-binary=:all: --require-hashes -r apps/windows/install/requirements-document-readers.txt
python -B tools/qa_runner.py --state $qaState --workers 4 --limit 12
python -B tools/qa_runner.py --state $qaState --workers 4
python -B -m unittest discover -s tests/qa
```

`$qaState` è il percorso assoluto di una directory dedicata fuori dal checkout. Conserva il report JSON della singola invocazione insieme a `receipts.sqlite3` e ai log SHA-256. Controlla le asserzioni e gli eventuali skip nei log delle fixture. Il risultato automatico esprime l'uscita della fixture. La prova del singolo effetto resta nella ricevuta corrispondente.

| Uscita | Significato |
|---|---|
| 0 | Le fixture selezionate hanno superato le verifiche di processo o hanno una ricevuta valida con gli stessi input. |
| 1 | Una verifica ha dato errore, è scaduta, è bloccata o il suo input è cambiato durante il collaudo. |
| 3 | Restano fixture da eseguire o un worker possiede ancora il lock. |
| 75 | Un coordinatore sta usando la directory di stato. |

`--scope` limita la superficie e si può ripetere. Il runner riprende le fixture mancanti e le interruzioni con lock libero. Per rieseguire in modo esplicito un errore terminale si usa `--retry-failed`; i tentativi precedenti restano nel database. I risultati vengono invalidati al variare dei file rilevanti, dei parametri di esecuzione o dell'identità degli eseguibili. Evita modifiche al worktree mentre gira un'ondata.

## Riconciliazione e accettazione

```powershell
python -B tools/qa_ledger.py --checkpoint $qaCheckpoint --expected-checkpoint-sha256 $qaCheckpointSha
```

Il report del ledger conserva la copertura originaria e i denominatori dichiarati. Registra le prove di scenario con il relativo livello e SHA-256, senza promuovere voci d'inventario sulla base del solo esito di una suite.

Nell'automazione esistente, prima di aprire un nuovo job RpConnector, leggi checkpoint e ricevute correnti. Per un job già emesso conserva gli identificatori di job, task e correlazione e segui la continuazione originale. Registra la versione del gateway e dell'executor, lo stato terminale, la verifica indipendente e il riferimento all'evidenza. Per l'evidenza visiva verifica la consegna e ispeziona l'immagine.

Per una distribuzione, conserva il riferimento al commit sorgente, le verifiche sul pacchetto esatto e i controlli richiesti dal branch pubblico. Le prove con mock, il collaudo HTTP isolato, i controlli del pacchetto e l'accettazione sull'installazione esistente attestano ambienti distinti.

## Supervisione e copertura del runner

Il catalogo include le fixture isolate di `tools/check.py`, tutti i file
`tests/windows/test_*.py` e `apps/chrome/tests/*.test.mjs`. `--list` restituisce
anche gli entry point rinviati con il requisito di ambiente separato. Gli installer
e le fixture che richiedono un WordPress o un PostgreSQL reale non vengono eseguiti
sul PC operativo dal runner di sorgente. `--case` seleziona un caso esatto;
`--report` scrive un nuovo report senza sovrascrivere quello precedente.

Windows: ogni fixture sincrona viene avviata sospesa, associata a un Job Object,
quindi ripresa; al timeout si termina il job e si attende il rilascio degli handle.
Il Local Agent applica lo stesso principio ai processi interattivi in memoria,
senza KILL_ON_JOB_CLOSE per non alterare la sopravvivenza dopo riavvio dell'agent.
La riadozione di un PID dopo riavvio conserva le verifiche di identita esistenti;
il nuovo contenimento in memoria non certifica ancora la riadozione dell'intero albero.

Le ricevute includono exit code, hash del log, worker PID, skip e todo. Una fixture
con skip/todo e classificata PASS_WITH_SKIPS; la cache la distingue da un PASS
completo. Un tentativo interrotto viene marcato INTERRUPTED solo dopo acquisizione
del lock del caso, conservando il log parziale. Le variabili non necessarie,
incluse le credenziali, non sono ereditate dai processi di fixture. Le fingerprint
includono i byte dei binari e dei pacchetti Python installati, l'ambiente di fixture
e i file sorgente pertinenti. `tools/check.py` riutilizza questo runner in CI con
stato temporaneo o `RPSUITE_QA_STATE` esplicito. Le mutazioni esterne e la
copertura operativa non si deducono dai PASS delle fixture.
