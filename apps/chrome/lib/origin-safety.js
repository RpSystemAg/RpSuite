function safeOrigin(value) {
  try {
    return new URL(String(value || "")).origin;
  } catch {
    return "";
  }
}

export function originBindingDecision({ currentUrl = "", requiredUrl = "", owned = false } = {}) {
  if (!owned) return { action: "create_new_owned_tab", reason: "tab_not_owned" };
  const currentOrigin = safeOrigin(currentUrl);
  const requiredOrigin = safeOrigin(requiredUrl);
  if (!currentOrigin || !requiredOrigin) return { action: "create_new_owned_tab", reason: "origin_unknown" };
  if (currentOrigin !== requiredOrigin) return { action: "create_new_owned_tab", reason: "origin_mismatch" };
  return { action: "reuse_owned_tab", reason: "origin_match" };
}
