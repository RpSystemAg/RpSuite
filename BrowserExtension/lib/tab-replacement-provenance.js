// M11: a browser tab-replaced event may migrate a consented personal tab
// only when Chrome reports the exact origin/window authorized by the user.
// Agent-created tabs are handled independently by the existing registry policy.
export function authorizeAdoptedTabReplacement(record = {}, tab = {}) {
  if (!record || record.adoptedExternal !== true) return {ok:true,scope:'agent_created'};
  const grant=record.manualConsent;
  if (!grant || grant.source !== 'chrome_native_context_menu')
    return {ok:false,code:'browser_tab_replacement_consent_missing'};
  if (!Number.isSafeInteger(Number(tab.id)) || Number(tab.id)<=0
      || !Number.isSafeInteger(Number(tab.windowId)) || Number(tab.windowId)<=0
      || Number(grant.windowId)!==Number(tab.windowId))
    return {ok:false,code:'browser_tab_replacement_window_mismatch'};
  let origin='';
  try {
    const u=new URL(String(tab.url || ''));
    if ((u.protocol==='http:'||u.protocol==='https:') && !u.username && !u.password)
      origin=u.origin;
  } catch {}
  if (!origin || grant.origin!==origin)
    return {ok:false,code:'browser_tab_replacement_origin_mismatch'};
  // tabs.onReplaced changes tab identity. An authorization for the old tab
  // never transfers to another tab, even if window and origin still match.
  // A new native context-menu click on the replacement tab is mandatory.
  return {ok:false,code:'browser_tab_replacement_new_tab_consent_required'};
}
