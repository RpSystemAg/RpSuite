# Verifica del ciclo di orchestrazione MCP

Data: 22 dicembre 2026  
Sorgente: `fe1c3b37bf233023ae4a8772c6e8e57a7afec3eb`  
Distribuzione: ramo `RpConnectorSystem`, Browser Bridge 2.0.31

La segnalazione mostra chiamate di discovery ricevute senza un'operazione finale, una richiesta di ID per un prodotto nominato e un comando browser residente rifiutato dall’ingresso WordPress. Il fix riguarda il ciclo comune di esecuzione. Il caso prodotto è una regressione, insieme ai workflow, alle skill, al browser e ai job generici.

| Prova | Risultato |
| --- | --- |
| Suite Node dell’estensione | 313 test superati. I test dei provider usano risposte simulate. |
| Chromium MV3 su sorgenti e cartella canonica | Saluto senza avviso operativo, 33 modelli selezionabili nel fixture, rifiuto della route residente, passaggio al JSON e una chiamata `tabs` WordPress. Rinnovo con prova, OAuth PKCE e discovery riusciti su gateway HTTPS di prova. |
| Skill e workflow | Test passati per le skill originali, contratto workflow oltre la soglia del troncamento e avvio mediante comando tipizzato con conferma. |
| Continuità del job | Test passati per il lettore legacy, il medesimo identificativo terminale, la ripresa delle letture e delle skill dopo la chiusura del job e l’assenza di replay automatico. |
| Ricerca prodotto e risultato incerto | Test passati per ricerca nel dominio esatto, descrizione diretta e lettura indipendente del titolo quando la ricevuta del gateway è negativa. Lo staging locale precedente aveva osservato il nuovo titolo in MariaDB nonostante la ricevuta negativa. |

Il collaudo con i modelli reali e il gateway dell’utente resta da eseguire. Il [primo staging GitHub](https://github.com/RpSystemAg/RpSuite/actions/runs/50850975316) ha verificato installazione, lettura WooCommerce e Browser Bridge. Il [collaudo esteso precedente](https://github.com/RpSystemAg/RpSuite/actions/runs/50855358043) ha completato la prova dell’estensione. La prova WordPress si è fermata al form di consenso. Il [nuovo run di staging](https://github.com/RpSystemAg/RpSuite/actions/runs/51010351618) ha riprodotto il blocco del consenso nel runner, pur avendo completato la prova dell’estensione.

Prova del pacchetto: il commit di distribuzione `7d8e365f6cf70c8a690202c1504c20f3caa7eedb` è stato verificato anche con lo ZIP installato in Chromium 159.0.8154.6 e il gateway residente PHP reale. Quattordici prove di runtime superate, incluse azioni browser, annullamento di un lavoro attivo, accoppiamento, apertura scheda ed evidenza PNG.

GitHub Actions ha confermato il layout canonico e il manifesto SHA-256 nel [job distribution-layout](https://github.com/RpSystemAg/RpSuite/actions/runs/51011312512/job/157488053722).
