# RpSuite rebuilt.60 per collaudo isolato

Pacchetti prodotti dalla build GitHub del commit sorgente [5d51333](https://github.com/RpSystemAg/RpSuite/commit/5d5133387eeaadcb35cd81befe1cdd5b27eee452). Scaricare o estrarre l'intera cartella **pacchetti** per le prove Local e Setup.

| Componente | Versione e file |
|---|---|
| RpConnector | [1.0.10](pacchetti/RpConnector-ChatGPT.zip) e [configuratore della stessa build](pacchetti/Dipendenze/Configura-RpConnector-ChatGPT.cmd) |
| Chrome | [2.0.31](pacchetti/Dipendenze/RpSuite-Chrome-2.0.31.zip), [cartella da caricare](pacchetti/BrowserExtension) e [ZIP Web Store](pacchetti/Dipendenze/RpSuite-Chrome-WebStore-2.0.31.zip) |
| WordPress e gateway | [2.0.66](pacchetti/RpSuite-WordPress.zip) |
| Local e Setup | [Launcher](pacchetti/RpSuite-Local.exe), [Setup](pacchetti/Setup.exe) e [updater Program Files](pacchetti/Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe) della build 3.1.0.83-rebuilt.60 |

Il [rapporto dell'audit](Rapporto-RpSuite.md) fotografa lo stato delle prove prima di questa pubblicazione. Le quattro pipeline del candidato sono riuscite, inclusi installazione, upgrade e test dei pacchetti. La copertura operativa completa rimane **BLOCKED**. Usare questi pacchetti per collaudo isolato. I file in radice al repository identificano la distribuzione sperimentale .58.

- [Inventario RpConnector](RpConnector-sorgenti.csv) e [confronto dei membri ZIP](RpConnector-ZIP.csv)
- [Inventario Chrome](Chrome-file.csv)
- [Sorgenti e test esatti](pacchetti/Dipendenze/RpSuite-sorgenti-rebuilt.60.zip)
- [SHA-256 dei pacchetti](SHA256-pacchetti.csv) e [manifest della build](pacchetti/Dipendenze/SHA256SUMS.txt)
- [Evidenze QA](Evidenze-QA.zip) e [build GitHub](https://github.com/RpSystemAg/RpSuite/actions/runs/48957262140)
