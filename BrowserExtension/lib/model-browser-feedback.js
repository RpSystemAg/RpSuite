// Compact readback for the model; transport dispatch alone is not a verified effect.
export function buildModelBrowserFeedback(state = {}, step = {}, result = {}, options = {}) {
  const numericTab = Number(result?.tabId ?? step?.tabId ?? state?.tabId ?? 0);
  const tabId = Number.isSafeInteger(numericTab) && numericTab > 0 ? numericTab : null;
  const mutating = options.mutating === true;
  const effectVerified = result?.effectVerified === true ? true : result?.effectVerified === false ? false : null;
  const dispatched = result?.executed !== false;
  const verified = dispatched && result?.verified === true && (!mutating || effectVerified === true);
  const status = !dispatched ? "not_dispatched" : verified ? "verified"
    : effectVerified === false ? "effect_not_confirmed" : "unverified";
  return {
    version: "rpsuite.model-browser-feedback.v1",
    session: {
      task_id: String(state?.taskId || "").slice(0, 128) || null,
      lane_id: String(state?.arguments?._prstudio_lane_id || state?.arguments?.lane_id || "").slice(0, 128) || null,
      tab_id: tabId,
      document_fingerprint: String(options.documentFingerprint || "").slice(0, 192) || null,
    },
    action: {
      type: String(step?.type || result?.stepType || "unknown").slice(0, 80),
      dispatched, status, verified, effect_verified: effectVerified,
      verification_strength: String(result?.verificationStrength || "").slice(0, 80) || null,
    },
    continuation: {
      preserve_tab_id: tabId !== null,
      readback_required_before_retry: mutating && dispatched && !verified,
      observe_again: mutating && !verified,
    },
  };
}
