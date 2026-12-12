# Registro lavoro ufficiale

2026-12-12: baseline rebuilt.60; pacchetti canonici allineati; QA operativo BLOCKED. Riconciliazione storica dei 67 tag mediante conservazione dei commit, senza importare distribuzioni obsolete. Cadenza obbligatoria di aggiornamento remoto durante il lavoro attivo: 180 secondi. Nessuna eccezione.

2026-12-12: remoto baf3fce8 verificato; 67 tag eliminati, zero tag e un solo branch remoto. Attivo ruleset 29358132: divieto di creare tag, senza bypass. Protezione cronologia e blocco branch secondari invariati; la regola di controllo pre-push e stata sostituita da CI sul ramo ufficiale. Run 48962515433: QA operativo BLOCKED (17.805 PASS, 26.260 MISSING, 41.064 PARTIAL). Separati layout/checksum, installazione Windows e gate operativo per eseguire le prove indipendenti senza deroghe e senza alterare la valutazione del QA. Nessun aggiornamento dei binari rispetto a rebuilt.60.
