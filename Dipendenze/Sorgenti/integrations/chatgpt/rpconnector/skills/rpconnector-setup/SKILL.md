---
name: rpconnector-setup
description: Collega ChatGPT e l’estensione al gateway autonomo di RpConnector oppure a una precedente installazione WordPress.
---

# Prima connessione a RpConnector

Per una nuova installazione, connetti ChatGPT al gateway HTTPS autonomo di RpConnector e completa il consenso OAuth con il codice temporaneo dell’amministratore del gateway. In ChatGPT chiama `prstudio_command` con `operation="browser.pairing.create"`. Inserisci nell’estensione l’endpoint HTTPS e il codice restituiti. Genera un codice per il browser che userai con questa identità OAuth.

Chiama `prstudio_command(operation="browser.devices",read_only=true)` per ottenere il dispositivo associato e le operazioni disponibili. Usa `browser_open` con `args.device_id`, `args.url` e una `idempotency_key` stabile. Segui il `job_id` con `prstudio_job`. Conserva `device_id` e `tab_id` per catture e azioni successive. Per `browser_screenshot` verifica il blocco immagine nel risultato del job originale.

## Verifica della catena autonoma e continuità
- Il gateway HTTPS autonomo è il percorso principale per il browser. Usa lo stesso endpoint e la stessa identità OAuth in ChatGPT e nel pairing dell'estensione; non richiedere un sito WordPress, un plugin WordPress o un servizio nativo sul PC.
- Prima di iniziare, leggi la salute autenticata e il catalogo effettivo, poi individua il dispositivo con `browser.devices`. Una presenza online non prova che una scheda sia controllata: verifica `browser_tabs` e una osservazione reale sullo stesso dispositivo.
- Dopo una disconnessione o un aggiornamento, conserva il job_id, il device_id, la scheda e la chiave di idempotenza originali. Rileggi il job con `prstudio_job`; non ricreare una mutazione per ottenere la risposta perduta.
- `browser_lease_expired_before_dispatch` con executed=false e mutated=false distingue un'assegnazione mai avviata da `browser_lease_lost`, che può avere effetti incerti. Per quest'ultimo riconcilia gli effetti prima di ogni nuova azione. Non tentare di recuperare o esporre token interni del lease.
- Per aggiornare il connettore mantieni lo stesso App binding quando supportato. Verifica la versione installata di ciascun componente e l'identità di build esposta; la versione del plugin ChatGPT non è quella del gateway o dell'estensione. Un campo assente resta non verificato.

Prima di aggiornare controlla SHA-256, RELEASE-SOURCE.txt e il gate della distribuzione canonica del branch RpConnectorSystem. Identifica l'App/plugin privato e la release corrente nel workspace autorizzato; conserva stessa identità, server MCP e OAuth, con aggiornamento della release esistente quando supportato. Non sovrascrivere il manifest privato con quello portatile, non eliminare/ricreare il collegamento per cambiare versione e non dichiarare una release privata aggiornata senza readback. Riconcilia i job in corso prima della manutenzione.

## Connessioni WordPress esistenti (solo compatibilità legacy)

Se `prstudio_health` è disponibile, chiamalo con `detail: compact` e riporta il risultato effettivo. Un'istruzione caricata insieme al plugin non dimostra che il server MCP sia installato o connesso.

Se mancano i tool o compare `not_installed`, apri la [guida al collegamento web](https://github.com/RpSystemAg/RpSuite#chatgpt-web). In WordPress l'indirizzo MCP è in **Strumenti → PR STUDIO → Collegamenti → Copia indirizzo**. Usa solo l'endpoint del WordPress che l'utente amministra.

Se è stato caricato lo ZIP generico, usa `Dipendenze/Configura-RpConnector-ChatGPT.cmd` con Python 3 già disponibile per ottenere lo ZIP con il proprio server. Se l'importazione non collega il server nella chat web, usa **Aggiungi un server MCP personalizzato** in [Plugin](https://chatgpt.com/plugins). Completa il consenso OAuth, installa il plugin se richiesto e ripeti `prstudio_health` in una nuova chat con la connessione selezionata.

Solo per una connessione legacy esplicitamente selezionata, il pairing dell’estensione si esegue nell’interfaccia RpSuite Browser con il WordPress scelto. L’OAuth di RpConnector autentica ChatGPT verso lo stesso sito. Il gateway WordPress accoda i comandi e l’estensione associata li esegue sulla scheda autorizzata. Il risultato torna al connettore passando dallo stesso gateway.

Esegui prima una lettura con `prstudio_command`, `operation="browser_tabs"` e `read_only=true`. Segui il `job_id` originale con `prstudio_job` fino allo stato terminale. Con la stessa scheda, prova `operation="browser_screenshot"` con `args.tab_id` e verifica il blocco immagine nella risposta. Una risposta da `prstudio_health` o dal catalogo di riserva non dimostra l’esecuzione nella scheda.
