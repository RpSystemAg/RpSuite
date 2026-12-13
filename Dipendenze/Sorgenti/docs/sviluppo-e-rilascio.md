# Sviluppo e rilascio

Operare solo sul ramo ufficiale `RpConnectorSystem`, nella cartella `Dipendenze/Sorgenti`. Sorgenti: `apps/chrome`, `apps/wordpress/rpsuite-unified-control`, `integrations/chatgpt`.

```console
python tools/check.py
python tools/release.py --canonical --output ../..
```

Eseguire il secondo comando soltanto dopo aver committato e verificato le sorgenti sul branch ufficiale e con il checkout pulito. Il generatore aggiorna esclusivamente la distribuzione canonica corrente, `RELEASE-SOURCE.txt` e `SHA256SUMS.txt`; non creare ZIP candidati o cartelle `dist`. Gli inventari dei componenti devono essere aggiornati e i pacchetti devono coincidere byte per byte con i sorgenti. Non pubblicare una build certificata finché i gate non sono superati. I test e workflow storici che dipendono da componenti ritirati richiedono sostituzione con verifiche dell'architettura corrente; non segnare PASS o saltarli per mascherare mancanze.

Collaudare in un profilo Chromium isolato con `node apps/chrome/tests/cdp-only-e2e.cjs apps/chrome`, WordPress di prova, pairing diretto, OAuth, sicurezza, recupero, concorrenza, evidenze e assenza di contatti verso servizi nativi. Verificare anche la distribuzione finale, gli hash e la provenienza del commit. Conservare prove e cronologia. Nessuna modifica alla produzione senza autorizzazione.
