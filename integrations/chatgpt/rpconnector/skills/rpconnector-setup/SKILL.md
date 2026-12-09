---
name: rpconnector-setup
description: Collega RpConnector al proprio WordPress e verifica l’accesso agli strumenti da una nuova chat web.
---

# Prima connessione a WordPress

Se `prstudio_health` è disponibile, chiamalo con `detail: compact` e riporta il risultato effettivo. Un'istruzione caricata insieme al plugin non dimostra che il server MCP sia installato o connesso.

Se mancano i tool o compare `not_installed`, apri la [guida al collegamento web](https://github.com/RpSystemAg/RpSuite/blob/main/integrations/chatgpt/INSTALLAZIONE-WEB.md). In WordPress l'indirizzo MCP è in **Strumenti → PR STUDIO → Collegamenti → Copia indirizzo**. Usa solo l'endpoint del WordPress che l'utente amministra.

Se è stato caricato lo ZIP generico, usa `Dipendenze/Configura-RpConnector-ChatGPT.cmd` dalla distribuzione Windows per ottenere lo ZIP con il proprio server. Se l'importazione non collega il server nella chat web, usa **Aggiungi un server MCP personalizzato** in [Plugin](https://chatgpt.com/plugins). Completa il consenso OAuth, installa il plugin se richiesto e ripeti `prstudio_health` in una nuova chat con la connessione selezionata.
