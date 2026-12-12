# RpSuite

RpSuite collega ChatGPT, WordPress e WooCommerce a un agente Windows e a un'estensione Chrome tramite MCP. Da una chat autorizzata puoi leggere catalogo e metadati, avviare operazioni WordPress, navigare con Playwright, acquisire osservazioni e seguire i task fino al risultato verificato.

## Licenze

Il codice originale di RpSuite Local, dell'estensione Chrome, dei connettori e degli strumenti di build è distribuito con [licenza MIT](LICENSE). Il plugin WordPress RpSuite Unified Control Plane, incluso il gateway distribuito con il plugin, mantiene la propria [licenza GPL-2.0-or-later](apps/wordpress/rpsuite-unified-control/LICENSE.txt). Le dipendenze e gli altri materiali di terze parti mantengono le licenze e le attribuzioni dei rispettivi autori. L'estensione include le [note sulle dipendenze distribuite](apps/chrome/THIRD-PARTY-NOTICES.md).

**Per installare o aggiornare**, parti dalla [guida d'installazione](docs/installazione.md). Per compilare e collaudare i sorgenti, usa la [guida di sviluppo e rilascio](docs/sviluppo-e-rilascio.md).

Per collegare un proprio sito a ChatGPT, segui la [guida ChatGPT web](integrations/chatgpt/INSTALLAZIONE-WEB.md). Il generatore incluso nella distribuzione prepara lo ZIP con l'indirizzo del tuo WordPress.

## Cosa fa ogni componente

| Componente | Funzione |
|---|---|
| WordPress e WooCommerce | Espone le operazioni autorizzate sul sito e sul catalogo, verifica gli effetti e conserva le ricevute dei task. |
| Gateway MCP | Gestisce il collegamento OAuth da ChatGPT, inoltra richieste al componente corretto e permette di seguire i job usando il loro ID. |
| RpSuite Local | Esegue azioni sul PC e sessioni Playwright autonome in un contesto browser dedicato. |
| Estensione Chrome | Esegue azioni sulle schede autorizzate del profilo Chrome e si collega a Local tramite Native Messaging. |
| RpConnector e RpSuite Personal | Forniscono il collegamento e le skill di ChatGPT per scegliere operazioni, raccogliere evidenze e riprendere i job interrotti. |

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

La base importata proviene dal candidato coordinato del 25 novembre 2026. GitHub contiene i sorgenti e i controlli automatici. Gli ZIP sono generati in `dist/`, mentre `artifacts/` conserva le copie locali. L'installazione effettiva è documentata nelle ricevute del rilascio coordinato.
