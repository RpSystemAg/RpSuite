# Sviluppo e rilascio

Operare solo sul ramo ufficiale `RpConnectorSystem`, nella cartella `Dipendenze/Sorgenti`. Sorgenti: `apps/chrome`, `apps/wordpress/rpsuite-unified-control`, `integrations/chatgpt`.

```console
python tools/check.py
python tools/release.py --output dist
```

Il generatore produce gli ZIP WordPress, Chrome, Web Store e ChatGPT, senza installer o runtime del PC. Gli inventari dei componenti devono essere aggiornati e i pacchetti devono coincidere byte per byte con i sorgenti. Non pubblicare una build certificata finché i gate non sono superati. I test e workflow storici che dipendono da componenti ritirati richiedono sostituzione con verifiche dell'architettura corrente; non segnare PASS o saltarli per mascherare mancanze.

Collaudare in un profilo Chromium isolato con `node apps/chrome/tests/cdp-only-e2e.cjs apps/chrome`, WordPress di prova, pairing diretto, OAuth, sicurezza, recupero, concorrenza, evidenze e assenza di contatti verso servizi nativi. Verificare anche la distribuzione finale, gli hash e la provenienza del commit. Conservare prove e cronologia. Nessuna modifica alla produzione senza autorizzazione.
