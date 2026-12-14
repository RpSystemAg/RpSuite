# Regole obbligatorie del proprietario — intero repository

Si applicano a ChatGPT, Codex, Copilot e a ogni altro agente, anche per modifiche alla radice, ai workflow e alla distribuzione. Restano integralmente vincolanti le regole del [README](README.md), di [Dipendenze/AGENTS.md](Dipendenze/AGENTS.md) e di [Dipendenze/Sorgenti/AGENTS.md), incluso l'unico ramo RpConnectorSystem, il fast-forward, la cadenza di aggiornamento di 180 secondi, l'integrità della distribuzione canonica e il divieto di deroghe QA o modifiche in produzione senza autorizzazione.

## Autonomia inderogabile di RpConnector e dell'estensione

RpConnector e l'estensione browser sono i componenti principali. WordPress e il relativo plugin sono un'integrazione opzionale, esclusivamente per le operazioni WordPress/WooCommerce. Il connettore e l'estensione devono poter essere configurati, autenticati, abbinati e utilizzati anche quando WordPress è in crash, il suo database è indisponibile, il plugin è disattivato o non è mai stato installato, oppure non esiste alcuna installazione WordPress.

Il gateway di controllo browser, OAuth, pairing, job, lease, risultati e artefatti non devono dipendere da wp-load.php, dalle REST API, dal database, da sessioni, credenziali o storage WordPress. Non richiedere un servizio nativo sul PC. Nessun fallback obbligatorio verso WordPress per operazioni browser; gli errori dell'integrazione devono restare circoscritti alle sole operazioni WordPress. Per garantire continuità anche al guasto dell'intero hosting WordPress, il gateway deve essere distribuito in un dominio di guasto separato.

## Criterio di accettazione obbligatorio, senza riduzione dei gate esistenti

- Collaudare i pacchetti canonici del connettore/gateway e dell'estensione in ambiente isolato senza WordPress, plugin o database WordPress, dal pairing e OAuth fino a un job browser effettivo e alla lettura indipendente del risultato e dell'artefatto dello stesso job.
- Ripetere con integrazione WordPress configurata ma irraggiungibile; verificare che una richiesta WordPress fallisca in modo circoscritto e che un job browser già in corso e uno nuovo possano completarsi senza duplicazione, con identità e ricevute verificabili.
- Verificare anche la separazione tra client e il recupero dei lease; nessun PASS per soli mock, dichiarazioni, test sintattici o assenza di errori. Distinguere le prove di sorgente dai pacchetti e dall'accettazione reale tramite ChatGPT.
- Questo requisito non sostituisce nessun obbligo precedente, non riduce il denominatore per ottenere una percentuale migliore e non autorizza deploy. Registrare esiti e blocchi nel registro ufficiale.
