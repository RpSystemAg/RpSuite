// One observation is permitted only after an explicitly requested resident action.
// Never infer success from a screenshot, a page read, or input transport.
export function postActionObservationRequest(args = {}) {
  if (args.observe_after !== true) return null;
  const maxBytes = Number(args.observation_max_bytes ?? 12000);
  const maxChars = Number(args.observation_max_chars ?? 5000);
  const maxItems = Number(args.observation_max_items ?? 20);
  const bounded = (x, d, low, high) => Number.isFinite(x) ? Math.min(high, Math.max(low, Math.trunc(x))) : d;
  return Object.freeze({
    type: "dom_snapshot",
    maxBytes: bounded(maxBytes, 12000, 4096, 16000),
    maxChars: bounded(maxChars, 5000, 256, 8000),
    maxItems: bounded(maxItems, 20, 1, 30),
    includeInteractive: true,
  });
}

export function createAgentTurnReceipt(args = {}, state = {}, actionResult = {}, observed = null) {
  const effect = actionResult?.modelFeedback?.action ?? {};
  const tabNumber = Number(actionResult?.tabId ?? actionResult?.modelFeedback?.session?.tab_id ?? state?.tabId ?? 0);
  const tabId = Number.isSafeInteger(tabNumber) && tabNumber > 0 ? tabNumber : null;
  // A successful read is evidence of the read. It is never proof of a prior
  // mutation, even when the last step in a flow was read-only.
  const hasMutation = state?.hasMutation === true;
  const mv = state?.mutationVerification || {};
  const planned = Number.isSafeInteger(mv.planned_count) ? mv.planned_count : 0;
  const confirmed = Array.isArray(mv.verified_indices) ? mv.verified_indices.length : 0;
  const completedMutationEvidence = hasMutation && planned > 0 && confirmed === planned;
  const verified = hasMutation ? completedMutationEvidence : (
    effect.verified === true || (effect.dispatched !== false && actionResult?.verified === true)
  );
  const request = postActionObservationRequest(args);
  return {
    version: "rpsuite.agent-turn.v1",
    task_id: String(state?.taskId || "").slice(0, 128) || null,
    lane_id: String(args._prstudio_lane_id || args.lane_id || "").slice(0, 128) || null,
    tab_id: tabId,
    action: String(state?.action || "").slice(0, 80),
    action_status: String(hasMutation
      ? (completedMutationEvidence ? "verified" : "mutation_unverified")
      : (effect.status || (verified ? "verified" : "unverified"))).slice(0, 45),
    effect_verified: hasMutation
      ? (completedMutationEvidence ? true : null)
      : (effect.effect_verified === true ? true : effect.effect_verified === false ? false : null),
    verified,
    mutation_step_count: hasMutation ? planned : 0,
    mutation_step_verified_count: hasMutation ? confirmed : 0,
    last_step_verified: effect.verified === true || actionResult?.verified === true,
    observation_requested: Boolean(request),
    observation_status: request ? String(observed?.status || "unavailable") : "not_requested",
    observe_again: Boolean(!verified || (request && observed?.status !== "available")),
    do_not_replay_mutation: Boolean((state?.hasMutation === true && !verified) || actionResult?.modelFeedback?.continuation?.readback_required_before_retry),
  };
}

export function initializeMutationVerification(prior = null, steps = [], planDigest = "") {
  const count = Array.isArray(steps)
    ? steps.filter(step => step && step.__rpsuite_mutating_step === true).length : 0;
  const digest = String(planDigest || "");
  if (prior?.plan_digest === digest && prior?.planned_count === count
      && Array.isArray(prior?.verified_indices)) {
    const ids = [...new Set(prior.verified_indices.filter(v =>
      Number.isSafeInteger(v) && v >= 0 && v < steps.length &&
      steps[v]?.__rpsuite_mutating_step === true))].sort((a,b) => a-b);
    return { plan_digest: digest, planned_count: count, verified_indices: ids };
  }
  return { plan_digest: digest, planned_count: count, verified_indices: [] };
}

export function recordMutationVerification(current = {}, index = -1, verified = false) {
  const ids = Array.isArray(current?.verified_indices) ? [...current.verified_indices] : [];
  if (verified === true && Number.isSafeInteger(index) && index >= 0 && !ids.includes(index)
      && ids.length < Number(current?.planned_count || 0)) ids.push(index);
  return {
    plan_digest: String(current?.plan_digest || ""),
    planned_count: Number(current?.planned_count || 0),
    verified_indices: ids.sort((a,b) => a-b),
  };
}
