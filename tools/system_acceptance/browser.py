"""Use the distributed browser provider in a fresh headless context."""
import json
from pathlib import Path
import sys
from urllib.parse import urlsplit


if __name__ == "__main__":
    dependencies, state, url = sys.argv[1:]
    target = urlsplit(url)
    if target.scheme != "http" or target.hostname != "127.0.0.1" or not target.port:
        raise ValueError("A local fixture page is required")
    sys.path.insert(0, dependencies)
    from rp_local_agent.browser_provider import BrowserProvider

    browser = BrowserProvider(Path(state))
    try:
        session = browser.launch(headless=True)
        result = browser.act(session["session_id"], "goto", {"url": url, "wait_until": "domcontentloaded"})
        print(json.dumps(result, ensure_ascii=True))
    finally:
        browser.shutdown()
