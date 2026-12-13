// Deterministic application readback for mutations executed through the
// RP Local Agent / official Playwright lane.
//
// The Durable Supervisor must never treat a transport receipt as proof that a
// page accepted a mutation. This module converts bounded, post-dispatch browser
// readback into an application-level verdict. Unknown remains null.

function bool(value) {
  if (value === true || value === false) return value;
  if (value === 1 || value === "1" || value === "true") return true;
  if (value === 0 || value === "0" || value === "false") return false;
  return null;
}

function list(value) {
  if (Array.isArray(value)) return value.map((item) => String(item));
  if (value === undefined || value === null || value === "") return [];
  return [String(value)];
}

function sameStringSet(a, b) {
  const left = [...new Set(list(a))].sort();
  const right = [...new Set(list(b))].sort();
  return left.length === right.length && left.every((value, index) => value === right[index]);
}

function changed(before, after, key) {
  if (!before || !after) return false;
  if (before[key] === undefined || after[key] === undefined) return false;
  if (Array.isArray(before[key]) || Array.isArray(after[key])) return !sameStringSet(before[key], after[key]);
  return before[key] !== after[key];
}

function targetStateChanged(before = {}, after = {}) {
  return [
    "value", "valueLength", "checked", "ariaExpanded", "ariaPressed", "ariaSelected",
    "selectedValues", "selectedIndex", "text", "disabled",
  ].some((key) => changed(before, after, key));
}

function providerEffect(providerResult = {}) {
  const candidates = [
    providerResult.applicationAccepted,
    providerResult.application_accepted,
    providerResult.effectVerified,
    providerResult.effect_verified,
    providerResult.applicationEffectVerified,
    providerResult.application_effect_verified,
    providerResult.postconditionVerified,
    providerResult.postcondition_verified,
  ];
  // Provider-level true is positive application evidence. A bare false is not
  // necessarily a rejection: older Local Agent builds used false for
  // "verification not performed". Treat false as authoritative only when the
  // provider also says an application effect/postcondition was actually
  // observed/checked; otherwise let the Extension perform resident readback.
  for (const value of candidates) if (bool(value) === true) return true;
  const observed = bool(providerResult.application_effect_observed ?? providerResult.applicationEffectObserved);
  const checked = bool(providerResult.postcondition_checked ?? providerResult.postconditionChecked);
  if (observed === true || checked === true) {
    for (const value of candidates) if (bool(value) === false) return false;
  }
  return null;
}

/**
 * Evaluate browser-side readback for one official Playwright mutation.
 *
 * `before` and `after` contain tab/document state plus an optional `target`
 * descriptor captured by the extension. A true verdict always comes from a
 * concrete application readback, never from `ok:true` transport alone.
 */
export function evaluateOfficialMutationReadback(step = {}, before = {}, after = {}, providerResult = {}) {
  const provider = providerEffect(providerResult);
  if (provider !== null) {
    return {
      applicationAccepted: provider,
      verificationStrength: "provider_application_readback",
      reason: provider ? "provider_effect_verified" : "provider_effect_rejected",
    };
  }

  const type = String(step.type || "");
  const beforeTarget = before?.target || {};
  const afterTarget = after?.target || {};
  const urlChanged = Boolean(before?.url && after?.url && before.url !== after.url);
  const documentChanged = Boolean(before?.documentFingerprint && after?.documentFingerprint && before.documentFingerprint !== after.documentFingerprint);
  const domChanged = Number.isFinite(Number(before?.domVersion))
    && Number.isFinite(Number(after?.domVersion))
    && Number(before.domVersion) !== Number(after.domVersion);

  if (["navigate", "history", "reload", "open_tab", "ensure_page"].includes(type)) {
    if (urlChanged || documentChanged || (after?.url && step.url && String(after.url) === String(step.url))) {
      return { applicationAccepted: true, verificationStrength: "navigation_readback", reason: urlChanged ? "url_changed" : "document_changed" };
    }
    return { applicationAccepted: null, verificationStrength: "navigation_readback_pending", reason: "navigation_not_observed_yet" };
  }

  if (["fill", "type_text"].includes(type)) {
    if (afterTarget.supported !== true) return { applicationAccepted: null, verificationStrength: "dom_value_readback_unavailable", reason: "target_value_unavailable" };
    const text = String(step.value ?? "");
    const expected = type === "fill" && !step.append
      ? text
      : String(beforeTarget.value ?? "") + text;
    const accepted = String(afterTarget.value ?? "") === expected;
    return { applicationAccepted: accepted, verificationStrength: "dom_value_readback", reason: accepted ? "value_matches" : "value_mismatch" };
  }

  if (type === "check") {
    if (afterTarget.checked === undefined || afterTarget.checked === null) return { applicationAccepted: null, verificationStrength: "dom_checked_readback_unavailable", reason: "checked_unavailable" };
    const accepted = Boolean(afterTarget.checked) === Boolean(step.checked ?? true);
    return { applicationAccepted: accepted, verificationStrength: "dom_checked_readback", reason: accepted ? "checked_matches" : "checked_mismatch" };
  }

  if (type === "select") {
    if (!Array.isArray(afterTarget.selectedValues)) return { applicationAccepted: null, verificationStrength: "dom_select_readback_unavailable", reason: "selection_unavailable" };
    const expected = list(step.value);
    const accepted = expected.length > 0 && expected.every((value) => afterTarget.selectedValues.includes(value));
    return { applicationAccepted: accepted, verificationStrength: "dom_select_readback", reason: accepted ? "selection_matches" : "selection_mismatch" };
  }

  if (type === "focus") {
    if (afterTarget.active === undefined) return { applicationAccepted: null, verificationStrength: "focus_readback_unavailable", reason: "active_element_unavailable" };
    return { applicationAccepted: Boolean(afterTarget.active), verificationStrength: "focus_readback", reason: afterTarget.active ? "target_focused" : "target_not_focused" };
  }

  if (type === "blur") {
    if (afterTarget.active === undefined) return { applicationAccepted: null, verificationStrength: "focus_readback_unavailable", reason: "active_element_unavailable" };
    return { applicationAccepted: !Boolean(afterTarget.active), verificationStrength: "focus_readback", reason: !afterTarget.active ? "target_blurred" : "target_still_focused" };
  }

  if (["click", "tap"].includes(type)) {
    if (urlChanged || documentChanged || domChanged || targetStateChanged(beforeTarget, afterTarget)) {
      return {
        applicationAccepted: true,
        verificationStrength: urlChanged || documentChanged ? "navigation_readback" : "observed_ui_state",
        reason: urlChanged ? "url_changed" : documentChanged ? "document_changed" : domChanged ? "dom_changed" : "target_state_changed",
      };
    }
    // Clicking a textbox/select/button may legitimately only establish focus.
    // Exact target focus is concrete browser state and is sufficient to prove
    // that the activation reached the intended semantic control.
    if (afterTarget.active === true && ["input", "textarea", "select", "button", "a", "summary"].includes(String(afterTarget.tag || "").toLowerCase())) {
      return { applicationAccepted: true, verificationStrength: "focus_readback", reason: "target_focused_by_activation" };
    }
    return { applicationAccepted: null, verificationStrength: "application_readback_pending", reason: "click_effect_not_observed_yet" };
  }

  if (type === "press") {
    if (urlChanged || documentChanged || domChanged || targetStateChanged(beforeTarget, afterTarget)) {
      return { applicationAccepted: true, verificationStrength: "observed_ui_state", reason: "keyboard_effect_observed" };
    }
    return { applicationAccepted: null, verificationStrength: "application_readback_pending", reason: "key_effect_not_observed_yet" };
  }

  if (type === "scroll") {
    const moved = Number(before?.scrollX) !== Number(after?.scrollX) || Number(before?.scrollY) !== Number(after?.scrollY);
    return moved
      ? { applicationAccepted: true, verificationStrength: "scroll_readback", reason: "scroll_position_changed" }
      : { applicationAccepted: null, verificationStrength: "scroll_readback_pending", reason: "scroll_position_unchanged" };
  }

  if (urlChanged || documentChanged || domChanged || targetStateChanged(beforeTarget, afterTarget)) {
    return { applicationAccepted: true, verificationStrength: "observed_ui_state", reason: "generic_effect_observed" };
  }

  return { applicationAccepted: null, verificationStrength: "transport_or_ui_dispatch", reason: "no_application_evidence" };
}

export const __test = Object.freeze({ bool, list, sameStringSet, targetStateChanged, providerEffect });
