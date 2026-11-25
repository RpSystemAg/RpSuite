# RpSuite

RpSuite coordina WordPress e WooCommerce, un agente Windows e un'estensione Chrome attraverso un gateway MCP. Questo repository contiene i sorgenti di sviluppo. La copia sul Desktop tiene gli archivi di rilascio in `artifacts/`.

## Da dove partire

| Se vuoi lavorare su | Apri |
|---|---|
| Plugin WordPress, WooCommerce e contratti MCP | [Plugin WordPress](apps/wordpress/rpsuite-unified-control/) |
| Gateway remoto | [Gateway](apps/wordpress/rpsuite-unified-control/standalone-gateway/) |
| Agente Windows e Playwright autonomo | [Agente Windows](apps/windows/agent/) |
| Launcher, installer e Native Messaging | [Launcher](apps/windows/launcher/) · [Installazione](apps/windows/install/) · [Native Host](apps/windows/native-host/) |
| Estensione Chrome | [Estensione](apps/chrome/) |
| Plugin privati in ChatGPT | [Integrazioni ChatGPT](integrations/chatgpt/) |
| Verifiche comuni e rilascio | [Sviluppo e rilascio](docs/sviluppo-e-rilascio.md) |

## Verifica locale

Prerequisiti per il collaudo di base: Python 3.12+, Node.js 24 e PHP 8.3+.

```console
python tools/check.py
python tools/release.py --output dist
```

Il primo comando controlla sorgenti e contratti. Il secondo genera gli ZIP WordPress e Chrome con inventari di integrità. I test Playwright su Windows e la costruzione del payload completo sono descritti nella guida di rilascio.

## Stato del rilascio

La base importata proviene dal candidato coordinato del 25 novembre 2026. La pubblicazione GitHub versiona il progetto. Il rilascio sul negozio e l'attivazione delle integrazioni conservano il loro collaudo separato.
