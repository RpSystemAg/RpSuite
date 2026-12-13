function booleanEvidence(value) {
  // A provider observation is not a boolean until its type is proven.
  // Do not turn webpage text ("true"/"1") or numeric flags into effect proof.
  return value === true ? true : value === false ? false : null;
}

function firstBoolean(source, keys) {
  for (const key of keys) {
    if (!Object.prototype.hasOwnProperty.call(source || {}, key) || source[key] == null) continue;
    const value = booleanEvidence(source[key]);
    if (value !== null) return value;
  }
  return null;
}

/**
 * Convert executor receipts into one truthful application-effect verdict.
 * Unknown is deliberately kept as null: a dispatched event is not proof that
 * the page accepted it, while a missing proof must never be rewritten as a
 * technical execution failure by a later layer.
 */
export function classifyStepEvidence(step = {}, result = {}, context = {}) {
  const type = String(step.type || "");
  const strongOpenTabEvidence = type === "open_tab"
    && result.created === true
    && result.ownedBeforeNavigation === true
    && context.urlMatched !== false
    && Boolean(String(context.actualUrl || result.url || ""))
    && result.domEvidence?.hasDocumentElement === true
    && ["interactive", "complete"].includes(String(result.domEvidence?.readyState || ""));

  // A bridge can legitimately return effectVerified=false to mean that the
  // provider itself did not run a postcondition check. For a newly-created
  // page, the resident browser has stronger evidence: an owned tab was created,
  // navigated to the requested surface and produced a live DOM. That concrete
  // observation must win over a legacy/unknown provider false, otherwise the
  // Durable Supervisor blocks a mutation that demonstrably succeeded.
  let applicationAccepted = strongOpenTabEvidence
    ? true
    : firstBoolean(result, ["applicationAccepted", "application_accepted"]);
  let verificationStrength = strongOpenTabEvidence
    ? "observed_ui_state"
    : String(result.verificationStrength || result.verification_strength || "transport_or_ui_dispatch");

  const explicitEffect = firstBoolean(result, [
    "effectVerified", "effect_verified", "applicationEffectVerified", "application_effect_verified",
  ]);
  if (applicationAccepted === null && explicitEffect !== null) {
    applicationAccepted = explicitEffect;
    verificationStrength = verificationStrength === "transport_or_ui_dispatch" ? "application_readback" : verificationStrength;
  }

  if (applicationAccepted === null && ["fill", "type_text"].includes(type)
      && result.after?.valueLength != null && Number.isFinite(Number(result.after.valueLength))) {
    const inserted = String(step.value ?? "").length;
    const beforeLength = Number(result?.element?.valueLength || 0);
    const expectedLength = step.append || type === "type_text" ? beforeLength + inserted : inserted;
    applicationAccepted = Number(result.after.valueLength) === expectedLength;
    verificationStrength = "dom_readback";
  } else if (applicationAccepted === null && type === "check" && result.after?.checked !== undefined) {
    applicationAccepted = Boolean(result.after.checked) === Boolean(step.checked ?? true);
    verificationStrength = "dom_readback";
  } else if (applicationAccepted === null && type === "open_tab") {
    applicationAccepted = Boolean(
      result.created
      && result.ownedBeforeNavigation
      && context.urlMatched !== false
      && result.domEvidence?.hasDocumentElement === true
      && ["interactive", "complete"].includes(String(result.domEvidence?.readyState || "")),
    );
    verificationStrength = "observed_ui_state";
  } else if (applicationAccepted === null && ["navigate", "ensure_page"].includes(type)) {
    applicationAccepted = context.urlMatched !== false && Boolean(context.actualUrl);
    verificationStrength = "observed_ui_state";
  } else if (applicationAccepted === null && ["wait_url", "wait_selector", "wait_load", "reload", "verify_url", "history"].includes(type)) {
    applicationAccepted = type !== "verify_url" || result.matched !== false;
    verificationStrength = "observed_ui_state";
  } else if (applicationAccepted === null && type === "close_tab" && context.targetAbsent === true) {
    applicationAccepted = true;
    verificationStrength = "observed_ui_state";
  } else if (applicationAccepted === null && type === "click" && result.effectEvidence?.observed === true
      && result.targetHitVerified !== false) {
    // Generic UI change is usable evidence only when the input layer proved
    // that the dispatched pointer/keyboard activation belonged to the intended
    // semantic target. This prevents an off-viewport menu geometry from
    // accepting a navigation/mutation caused by the element underneath it.
    applicationAccepted = true;
    verificationStrength = String(result.effectEvidence.strength || "observed_ui_state");
  } else if (applicationAccepted === null && type === "click" && result.targetHitVerified === false) {
    applicationAccepted = false;
    verificationStrength = "target_hit_test_failed";
  } else if (applicationAccepted === null && ["screenshot", "screenshot_element"].includes(type)) {
    applicationAccepted = Boolean(result?.artifact?.sha256);
    verificationStrength = "artifact_integrity";
  }

  return { applicationAccepted, verificationStrength };
}

export const __test = Object.freeze({ booleanEvidence, firstBoolean });
