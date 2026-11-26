# Sviluppo e rilascio

## Sorgenti e runtime

- Il gateway è parte dell'albero WordPress perché carica i contratti dallo stesso pacchetto. Il suo deploy remoto segue il canale hosting.
- `apps/chrome` contiene il service worker, i moduli dell'estensione e i relativi test. Gli ZIP includono i file indicati dal manifest del componente.
- In Windows il launcher .NET Framework 4.8 avvia il runtime Python. L'agente esegue Playwright 1.65.0 in un contesto autonomo o usa Native Messaging per operare sul profilo Chrome autorizzato.
- I cataloghi e gli indici compressi sono input del runtime. Ogni modifica al loro formato va verificata insieme ai consumatori WordPress, gateway, Local e Chrome.

## Verifiche

```console
python tools/check.py
python tools/release.py --output dist
```

Su Windows, per provare il browser autonomo e il ritorno delle ricevute, usa Python con Playwright installato e Chrome o Edge disponibili. Il test usa pagine isolate.

```powershell
python tests/integration/test_runtime.py apps/windows/agent > dist/worker-proofs.jsonl
$wp = 'apps/wordpress/rpsuite-unified-control'
php -n tests/integration/test_job_engine.php $wp $wp dist/worker-proofs.jsonl
```

Il test completo dell'estensione richiede un browser Chromium compatibile con il caricamento di estensioni in un profilo temporaneo. Imposta `RPSUITE_TEST_BROWSER_EXE` al percorso di Chrome for Testing e `RPSUITE_TEST_WORK` a una cartella temporanea dedicata, poi esegui `node apps/chrome/tests/cdp-only-e2e.cjs apps/chrome`.

Per collaudare il caricamento tramite CDP, imposta `RPSUITE_TEST_LOAD_EXTENSION_API=1` e lascia attiva la configurazione della modalità sviluppatore nel profilo temporaneo. Con Chrome for Testing 158.0.8127.88 questo percorso ha superato anche il reload del worker e la navigazione successiva. Con `RPSUITE_TEST_SKIP_DEVMODE_UI=1` il collaudo ha perso il worker al reload.

### Continuità della sessione Playwright autonoma

Per la sequenza `launch`, `navigate`, `observe`, `close`, mantieni lo stesso agente Local e la stessa connessione OAuth. Se WordPress vede più agenti associati, specifica `args.local_agent_device_id` con l'ID verificato del PC. Quando il risultato di `launch` è verificato, usa il valore di `result.local_browser_ref` come `args.session_id` per continuare. Lo stesso controllo di proprietà vale per ogni operazione successiva. Una prova di osservazione autonoma può indicare uno screenshot sul PC. La consegna di un'immagine a ChatGPT richiede la prova del relativo trasporto.

## Windows e firma

I sorgenti del launcher sono in `apps/windows/launcher`. Il progetto richiede Windows, .NET SDK, le reference assemblies .NET Framework 4.8 e il ripristino del pacchetto NuGet indicato nel progetto. La ricetta Inno Setup è in `apps/windows/install/RpSuite-Setup.iss`.

Il Native Host R76 disponibile per questa base è un binario verificato nella distribuzione Windows. La sorgente del Native Host deve ancora essere recuperata per una build interamente da sorgente. Per produrre la distribuzione Windows a partire dalla base verificabile:

```console
python tools/release.py --output dist --windows-base artefatto-windows.zip
```

Questo usa il runtime, il launcher e il Native Host della base, verifica gli hash prima dell'uso, integra i sorgenti Windows e i pacchetti WordPress e Chrome e rigenera il manifest del payload. Per una modifica al launcher, compila il progetto, sostituisci il binario nel payload con provenienza verificata e rigenera il manifest prima della compilazione dell'installer. La firma e la verifica preventiva dell'installer restano passaggi di rilascio.

## Rilascio coordinato

Prima di distribuire, identifica i componenti attivi, riscontra code e log, prova il ripristino mirato con accesso indipendente all'hosting e approva gli artefatti di rollback. Applica gli aggiornamenti in-place e verifica sito, gateway, Local, worker Chrome, pairing e collegamenti ChatGPT. Pubblica le build e le relative ricevute con versioni effettive. Conserva i backup di produzione nei percorsi autorizzati.
