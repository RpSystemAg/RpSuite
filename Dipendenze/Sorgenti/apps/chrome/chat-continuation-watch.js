// Only top-level ChatGPT pages get this observer. It transmits a wake signal,
// never page text or a command to navigate, send or approve anything.
(() => {
  let timer;
  let previous;
  function observe() {
    timer = undefined;
    const path = location.pathname;
    if (!/^\/(?:g\/g-p-[^/]+\/)?c\/[a-f0-9-]{36}\/?$/.test(path)) {
      previous = undefined;
      return;
    }
    const root = document.querySelector("main") || document;
    const user = [...root.querySelectorAll('[data-chatgpt-search-unit-key$=":user"],[data-message-author-role="user"]')].at(-1);
    if (!user || !root.querySelector('a[href="/plugins/plugin_asdk_app_6ab38de1c10081919a7bd5e4bc68d984"]')) return;
    const busy = Boolean(root.querySelector('[data-testid="stop-button"],button[aria-label="Stop"],button[aria-label="Interrompi"],[data-is-streaming="true"]'));
    const stamp = [path, user.getAttribute("data-chatgpt-search-message-ids"), user.getAttribute("data-message-id"), busy].join("|");
    if (stamp === previous) return;
    previous = stamp;
    void chrome.runtime.sendMessage({ type: "rp_chat_continuation_wake" }).catch(() => {});
  }
  function schedule() {
    if (!timer) timer = setTimeout(observe, 750);
  }
  const observer = new MutationObserver(schedule);
  observer.observe(document.documentElement, {
    subtree: true, childList: true, attributes: true,
    attributeFilter: ["aria-label", "data-testid", "data-is-streaming"],
  });
  schedule();
})();
