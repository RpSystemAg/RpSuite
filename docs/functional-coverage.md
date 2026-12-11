# Copertura funzionale della distribuzione

Il controllo usa il registro di `tools/qa_inventory.py`, gli script di integrazione esistenti e la verifica dell'integrità della distribuzione. L'esecuzione predefinita produce un report di avanzamento. L'opzione di accettazione esige la conclusione positiva di ogni obbligo.

## Riproduzione

Richiede Python 3.11 o successivo, Git, PHP CLI con OpenSSL e cURL e due checkout puliti della stessa coppia distribuzione e sorgente. Il sorgente è quello identificato da `Dipendenze/RELEASE-SOURCE.txt`.

```powershell
python -B source/tools/functional_coverage.py --distribution delivery --output coverage
python -B source/tools/functional_coverage.py --distribution delivery --output acceptance --require-complete
```

Per l'esecuzione locale usa una directory di report nuova fuori dai checkout. I codici di uscita sono `0` per l'esecuzione riuscita, `1` per errori o prove automatiche fallite e `2` per l'accettazione incompleta in modalità rigorosa. La prova d'installazione richiede il runner Windows usato da Distribution checks.

## Artefatti

- `files.jsonl` censisce i file tracciati nei due checkout e le voci dei pacchetti WordPress e ChatGPT.
- `requirements.jsonl` contiene una riga per record di registro, alias, fase o requisito di collaudo. Le righe di una prova eseguibile indicano i relativi ID test.
- `tests.json` collega ciascun test agli obblighi verificati e conserva esito, ambiente descritto nella matrice e riscontro. Il test di installazione Windows è un unico job che sostiene più obblighi.
- `summary.json` e `summary.md` riportano le lacune e gli SHA della coppia esaminata. Le categorie del registro comprendono operazioni, descrittori e altre voci dichiarative. I conteggi sommano obblighi di natura diversa e vanno letti insieme al tipo della riga.

## Criterio di verifica

Per aggiungere una prova, usa un ID stabile, un comportamento osservabile, una fixture isolata e almeno un'asserzione sul risultato o sull'effetto pertinente. Il registro serve come base per la tracciabilità delle operazioni, degli alias e delle fasi. La revisione del perimetro deve confrontarlo con gli ingressi runtime e le integrazioni supportate. I file eseguibili, la documentazione e gli artefatti richiedono criteri appropriati al loro ruolo. Le prove esterne su ambienti dedicati restano nella matrice fino a evidenza riproducibile associata allo stesso rilascio.

Il modello di tracciabilità segue [NASA SWE-052](https://swehb.nasa.gov/spaces/SWEHBVD/pages/102695427/SWE-052%2B-%2BBidirectional%2BTraceability). L'esecuzione conserva i risultati con [GitHub Actions](https://docs.github.com/en/actions/concepts/workflows-and-actions/workflow-artifacts). Per la misurazione del codice sono stati valutati [coverage.py 7.18.0](https://coverage.readthedocs.io/en/7.18.0/changes.html), [PHPUnit con Xdebug](https://docs.phpunit.de/en/13.4/code-coverage.html) e [Playwright Coverage per Chromium](https://playwright.dev/docs/api/class-coverage). Per la tracciabilità documentale è stato valutato il lettore JUnit di [StrictDoc 0.33.0](https://github.com/strictdoc-project/strictdoc/blob/0.33.0/strictdoc/formats/sdoc_source_code/test_reports/junit_xml_reader.py).

## Collaudo operativo con WordPress e Local

Il comando in `tools/system_acceptance/run.py` verifica gli hash, avvia MariaDB e WordPress su porte loopback libere e attiva lo ZIP WordPress distribuito. Crea un prodotto sintetico e ne legge ID, nome e prezzo dalla Store API. Associa il runtime Local distribuito al sito e conserva gli ID delle operazioni WordPress→Local fino alla ricevuta terminale. Confronta i byte esportati con il file letto da Local e verifica lo stesso prodotto in una nuova sessione Chromium. Al termine chiude i processi che ha avviato.

```powershell
python -B source/tools/system_acceptance/run.py `
  --distribution delivery --wordpress C:/qa/wordpress `
  --woocommerce C:/qa/woocommerce --php C:/qa/php/php.exe `
  --mariadb C:/qa/mariadb/bin --chromium C:/qa/chromium/chrome.exe `
  --expect-local 3.1.0.83-rebuilt.51 --output C:/qa/report-rebuilt51
```

Il percorso `--mariadb` contiene gli eseguibili Windows server, client e install-db. I percorsi WordPress e WooCommerce indicano copie locali dei pacchetti di prova. Il report `result.json` conserva checksum, commit disponibili, versioni, fase ed esito del percorso eseguito. Il collaudo di Windows Setup e Native Messaging usa il runner Windows di Distribution checks. L'accettazione attraverso ChatGPT e OAuth richiede un account di prova collegato all'ambiente candidato.

La lettura prodotto usa la [Store API di WooCommerce](https://developer.woocommerce.com/docs/apis/store-api/resources-endpoints/products/). Il browser usa il provider distribuito con [Playwright Python 1.65.3](https://github.com/microsoft/playwright-python/releases/tag/v1.65.3).
