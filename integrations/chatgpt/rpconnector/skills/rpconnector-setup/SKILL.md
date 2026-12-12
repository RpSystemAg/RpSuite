---
name: rpconnector-setup
description: Collega RpConnector al proprio WordPress e verifica l’accesso agli strumenti da una nuova chat web.
---

# Prima connessione a WordPress

Se `prstudio_health` è disponibile, chiamalo con `detail: compact` e riporta il risultato effettivo. Un'istruzione caricata insieme al plugin non dimostra che il server MCP sia installato o connesso.

Se mancano i tool o compare `not_installed`, apri la [guida al collegamento web](https://github.com/RpSystemAg/RpSuite#chatgpt-web). In WordPress l'indirizzo MCP è in **Strumenti → PR STUDIO → Collegamenti → Copia indirizzo**. Usa solo l'endpoint del WordPress che l'utente amministra.

Se è stato caricato lo ZIP generico, usa `Dipendenze/Configura-RpConnector-ChatGPT.cmd` dalla distribuzione Windows per ottenere lo ZIP con il proprio server. Se l'importazione non collega il server nella chat web, usa **Aggiungi un server MCP personalizzato** in [Plugin](https://chatgpt.com/plugins). Completa il consenso OAuth, installa il plugin se richiesto e ripeti `prstudio_health` in una nuova chat con la connessione selezionata.

Un esito positivo di `prstudio_health` conferma la risposta del server. Per verificare Local identifica il dispositivo associato, controlla il suo heartbeat e richiedi `prstudio_command` con `operation="local.status"` e `read_only=true`. Segui il job originale fino al risultato e confronta l’identità del dispositivo. Per Browser verifica separatamente una lettura delle schede autorizzate. Una risposta dal catalogo di riserva non dimostra l’eseguibilità dei comandi.
