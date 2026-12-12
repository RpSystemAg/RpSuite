# RpSuite

> **Distribuzione ufficiale unica rebuilt.60 (copertura operativa non completa).** Pacchetti pubblicati per disposizione del proprietario; non costituiscono certificazione di produzione. QA operativo: BLOCKED (17.805 PASS, 26.260 MISSING, 41.064 PARTIAL). Le prove sono in [Dipendenze/QA/rebuilt.60](Dipendenze/QA/rebuilt.60). I controlli restano obbligatori.
> WordPress 2.0.66 include il gateway e i nuovi controlli sul recupero. Chrome 2.0.31 aggiorna la presenza del bridge. Local distingue il pairing salvato dalla raggiungibilità. RpConnector portatile 1.0.10 richiede la configurazione per il proprio sito.

Scarica l'intera cartella da **Code → Download ZIP**. La distribuzione espone sempre queste voci nella cartella principale.

Se parti da zero, segui la [guida di prima installazione con screenshot](https://github.com/RpSystemAg/RpSuite/blob/74cdab1359c0330344c21e3b105d24ae21c8235c/docs/prima-installazione-illustrata.md).

| File o cartella | Uso |
|---|---|
| `Dipendenze/` | Runtime Windows, Native Host, sorgenti della build, checksum e aggiornamento per Program Files. |
| `Setup.exe` | Installa o aggiorna Local nel profilo Windows dell'utente. |
| `RpSuite-WordPress.zip` | Installa il plugin WordPress con il gateway incluso. |
| `BrowserExtension/` | Cartella dell'estensione da caricare nel profilo Chrome. |
| `RpConnector-ChatGPT.zip` | Pacchetto di partenza per il generatore ChatGPT. Configuralo per il tuo sito prima di caricarlo. |
| `RpSuite-Local.exe` | Avvia il launcher dalla cartella estratta. |

`Dipendenze/RELEASE-SOURCE.txt` identifica il commit della distribuzione. `Dipendenze/SHA256SUMS.txt` contiene gli hash dei file. I [sorgenti e i test esatti della distribuzione](https://github.com/RpSystemAg/RpSuite/blob/RpConnectorSystem/Dipendenze/RpSuite-sorgenti-rebuilt.60.zip) sono inclusi nella stessa pagina, dentro Dipendenze.

## Regola inderogabile del proprietario: branch ufficiale unico

L'unico branch di lavoro, integrazione, pubblicazione e consegna per RpSystemAg/RpSuite e RpConnectorSystem. Vale per ChatGPT, Codex, Copilot, qualsiasi agente AI e collaboratore. Ogni modifica, sorgente, pacchetto, documentazione e prova QA deve confluire nel branch ufficiale. Vietato creare nuovi branch locali o remoti, tag anche tecnici o temporanei, release parallele, cartelle di distribuzione provvisoria o build di collaudo separate. Vietato usare PR da branch alternativi come consegna. Non lasciare risultati in worktree, commit distaccati, artifact CI o archivi alternativi come unica copia. I test possono usare ambienti isolati ma non costituiscono una distribuzione alternativa.

Aggiornare tutti i componenti nelle posizioni canoniche della distribuzione, con sorgenti esatti, tracciabilita e SHA-256 coerenti. Conservare solo una distribuzione corrente; le versioni passate sono nella storia Git. Le prove QA vanno registrate nel ramo ufficiale senza duplicare i pacchetti. I controlli CI devono essere eseguiti sul ramo ufficiale; usare push fast-forward e verificare lo SHA remoto. Non usare tag per attivare CI. Adeguare i generatori e i workflow sorgente al ramo ufficiale prima della prossima generazione, preservando la provenienza delle build gia prodotte.

Pubblicazione sul ramo ufficiale non significa certificazione o autorizzazione a installare in produzione. Non falsificare, disabilitare o eludere i controlli; riportare esattamente eventuali esiti mancanti o falliti, correggerli nel ramo ufficiale. Non modificare la produzione senza autorizzazione. Non cancellare storia, non fare force-push. Eventuali vecchi riferimenti si rimuovono soltanto dopo aver verificato che il loro contenuto e la tracciabilita siano preservati nel ramo ufficiale. Nessuna eccezione autonoma a questa regola.


### Cadenza e applicazione obbligatorie - NESSUNA ECCEZIONE

Il punto di partenza corrente e rebuilt.60; tutte le modifiche successive devono proseguire esclusivamente sul branch RpConnectorSystem. NESSUNA ECCEZIONE, neppure per test, collaudo, CI, sicurezza, debug, emergenza, agenti o distribuzione. Non creare tag o branch alternativi per alcuna ragione. Durante il lavoro attivo effettuare e verificare un aggiornamento visibile sul remoto almeno ogni tre minuti (180 secondi): commit e push incrementali coerenti, oppure aggiornamento reale del registro di lavoro con stato, test, blocchi e prossima operazione se non ci sono modifiche di codice da consolidare. Vietati commit vuoti, stato inventato e pubblicazioni duplicate. Alla fine di ogni operazione verificare SHA remoto, file e risultati CI; se il push fallisce, risolvere immediatamente la causa e dichiarare il blocco, senza cambiare destinazione. Eseguire i controlli CI direttamente sul branch ufficiale dopo ogni push, mantenendo visibili esiti reali, senza certificare come funzionante cio che non e verificato.

## Sorgenti e sviluppo ufficiale

I [sorgenti modificabili](Dipendenze/Sorgenti) sono versionati direttamente in questo ramo. Il ZIP sorgente rebuilt.60 resta la copia esatta attestata dei binari correnti; nessuna distribuzione alternativa. La CI verifica il sorgente esatto e i pacchetti canonici; le prove operative non ancora superate restano BLOCKED.

## Windows e Chrome

Se hai già RpSuite in `C:\Program Files\RpSuite`, usa `Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe`. L'aggiornamento può riparare anche un'installazione incompleta se riconosce i binari rimasti e la registrazione Native Messaging. Conserva la configurazione e la registrazione del browser. Prima di aggiornare controlla i job in corso e prepara il rollback.

Per una prima installazione su **Windows x64**, estrai l'intero ZIP ed esegui `Setup.exe`. Verifica gli hash e lo stato Authenticode prima di eseguire il setup. Per verificare la provenienza GitHub del file puoi usare `gh attestation verify .\Setup.exe --repo RpSystemAg/RpSuite`.

Setup arresta prima i processi Local appartenenti all'utente e recupera anche i runtime rimasti dopo una disinstallazione precedente. La nuova disinstallazione arresta Local prima di rimuovere i file, elimina i componenti installati e rimuove soltanto la registrazione Native Messaging appartenente all'installazione. La disinstallazione interattiva offre anche la rimozione della configurazione, dell’associazione WordPress e dello stato locale (incluso quello condiviso con la versione portatile). Per la disinstallazione silenziosa completa dello stato aggiungi /PURGELOCALSTATE. Lo spazio di lavoro personale viene sempre conservato; gli aggiornamenti mantengono configurazione e associazione.

Avvia Local. Nel tuo profilo Chrome apri `chrome://extensions`, abilita **Modalità sviluppatore** e seleziona **Carica estensione non pacchettizzata** sulla cartella `BrowserExtension`. Per un aggiornamento ricarica l'estensione dalla stessa cartella. In [Local](http://127.0.0.1:19487/health) controlla che `browser_bridge.connected_sessions` sia maggiore di zero. Lo ZIP con `WebStore` nel nome, in `Dipendenze`, è il pacchetto da caricare nel portale sviluppatori Chrome.

## WordPress e gateway

Su un negozio attivo servono il backup mirato dei componenti e una prova di ripristino tramite un accesso hosting indipendente. Verifica le code prima della sostituzione in-place e prova il checkout senza creare ordini o effettuare pagamenti. Applica la [guida coordinata](https://github.com/RpSystemAg/RpSuite/blob/74cdab1359c0330344c21e3b105d24ae21c8235c/docs/installazione.md) per collegare e verificare anche ChatGPT.

## ChatGPT web

1. In WordPress apri **Strumenti → PR STUDIO → Collegamenti** e scegli **Copia indirizzo** nella sezione ChatGPT.
2. Apri `Dipendenze/Configura-RpConnector-ChatGPT.cmd`, incolla l'indirizzo e genera `RpConnector-ChatGPT-Collegato.zip`.
3. Carica lo ZIP **Collegato** in [ChatGPT → Plugin → Aggiungi](https://chatgpt.com/plugins), installalo e completa OAuth su WordPress. In una nuova chat seleziona il plugin con `@` e prova `prstudio_health`.

Se i tool non compaiono, collega l'indirizzo da **Aggiungi un server MCP personalizzato**. La [guida ChatGPT web](https://github.com/RpSystemAg/RpSuite/blob/74cdab1359c0330344c21e3b105d24ae21c8235c/integrations/chatgpt/INSTALLAZIONE-WEB.md) mostra anche questo percorso e come riconoscere `not_installed`.

## Licenze

I sorgenti Windows, Chrome e dei connettori sono sotto [licenza MIT](https://github.com/RpSystemAg/RpSuite/blob/74cdab1359c0330344c21e3b105d24ae21c8235c/LICENSE). Il [plugin WordPress e il gateway incluso](https://github.com/RpSystemAg/RpSuite/blob/74cdab1359c0330344c21e3b105d24ae21c8235c/apps/wordpress/rpsuite-unified-control/LICENSE.txt) mantengono GPL-2.0-or-later. Le dipendenze di terze parti mantengono le proprie licenze.
