/**
 * Show where the agent is acting.
 *
 * WHY
 * ---
 * The Browser Agent drives pages with CDP Input.dispatchMouseEvent. That is real
 * native input -- the right primitive, and better than a synthetic DOM .click()
 * -- but Chrome does not paint a pointer for it. Nothing moves on screen. From
 * the operator's chair an agent that is working correctly and an agent that is
 * doing nothing at all look identical, which is the single most demoralising
 * property this suite can have and the one a person notices first.
 *
 * It also costs real diagnostic information. "It clicked the wrong thing" and
 * "it never clicked" are different defects with different fixes, and without a
 * visible pointer neither can be told from the other by watching.
 *
 * WHAT THIS IS
 * ------------
 * A pointer drawn into the page, following the same coordinates the CDP event
 * is dispatched at, so what you see is literally where the input went. It is
 * decoration over the truth, not a reconstruction of it: the position comes
 * from the dispatch itself.
 *
 * CONSTRAINTS THAT SHAPED IT
 * --------------------------
 * It must never change the outcome of an action. `pointer-events: none` means
 * it can never intercept a click, and it is appended to documentElement rather
 * than body so a page that rewrites body keeps it. Under LAW 1 nothing here can
 * stop a mutation; it cannot even observe one.
 *
 * It must be removable before a capture. Perception screenshots and visual
 * baselines compare pixels, and an overlay burned into them would be a
 * self-inflicted diff -- so `hide()` exists and the capture path calls it.
 *
 * It carries no page data anywhere. It only draws.
 */

/** Element id, deliberately unlikely to collide with a real page. */
export const CURSOR_ELEMENT_ID = "prstudio-agent-cursor-9f3a";

/**
 * Paint the agent pointer inside the page.
 *
 * Passed to chrome.scripting.executeScript as `func`, so it is serialised and
 * runs in the page with no access to anything in this module. Everything it
 * needs arrives through arguments; that is why the element id is a parameter
 * rather than the exported constant.
 *
 * @param {number} x Viewport x, the same coordinate the CDP event uses.
 * @param {number} y Viewport y.
 * @param {"move"|"click"|"hide"|"remove"} mode What to draw.
 * @param {string} elementId Overlay element id.
 * @returns {boolean}
 */
export function agentCursorPainter(x, y, mode, elementId) {
  const root = document.documentElement;
  if (!root) return false;
  let node = document.getElementById(elementId);

  if (mode === "hide") {
    if (node) node.style.opacity = "0";
    return true;
  }
  if (mode === "remove") {
    if (node && node.parentNode) node.parentNode.removeChild(node);
    return true;
  }

  if (!node) {
    node = document.createElement("div");
    node.id = elementId;
    node.setAttribute("aria-hidden", "true");
    // pointer-events:none is the load-bearing line: the overlay must never be
    // able to receive the click it is drawing.
    // The tip is pinned to the exact CDP x/y coordinate. This is a visual
    // cursor, not a synthetic click or a claim that the Windows OS cursor moved.
    node.style.cssText = [
      "position:fixed",
      "left:0",
      "top:0",
      "width:38px",
      "height:44px",
      "margin:0",
      "padding:0",
      "pointer-events:none",
      "z-index:2147483647",
      "background:transparent",
      "opacity:0",
      "transition:transform 55ms linear,opacity 90ms linear",
      "will-change:transform",
      "contain:layout style paint",
    ].join(";");
    const arrow = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    arrow.setAttribute("viewBox", "0 0 36 42");
    arrow.setAttribute("width", "36");
    arrow.setAttribute("height", "42");
    arrow.style.cssText = "display:block;pointer-events:none;overflow:visible";
    // Standard arrow silhouette, bright fill and dark double outline.
    const black = document.createElementNS("http://www.w3.org/2000/svg", "path");
    black.setAttribute("d", "M 1 1 L 1 31 L 8.6 23 L 15.3 39 L 21.6 36.1 L 14.6 20.5 L 26 20.5 Z");
    black.setAttribute("fill", "#fff");
    black.setAttribute("stroke", "#111827");
    black.setAttribute("stroke-width", "2.8");
    black.setAttribute("stroke-linejoin", "round");
    arrow.appendChild(black);
    const halo = document.createElementNS("http://www.w3.org/2000/svg", "circle");
    halo.setAttribute("cx", "1");
    halo.setAttribute("cy", "1");
    halo.setAttribute("r", "1");
    halo.setAttribute("fill", "none");
    halo.setAttribute("stroke", "#16a34a");
    halo.setAttribute("stroke-width", "3");
    halo.style.cssText = "opacity:0;transition:r 160ms ease-out,opacity 180ms ease-out;pointer-events:none";
    arrow.insertBefore(halo, black);
    node.appendChild(arrow);
    root.appendChild(node);
  }

  node.style.opacity = "1";
  const translate = "translate3d(" + Number(x) + "px," + Number(y) + "px,0)";
  node.style.transform = translate;

  if (mode === "click") {
    const pulse = node.firstChild && node.firstChild.firstChild;
    if (pulse) {
      pulse.setAttribute("r", "4");
      pulse.style.opacity = "0.9";
      setTimeout(function () {
        // Cancel a stale timer when a later pointer action supersedes it.
        if (document.getElementById(elementId) !== node) return;
        pulse.setAttribute("r", "21");
        pulse.style.opacity = "0";
      }, 30);
    }
  }
  return true;
}

/**
 * Whether a point is worth drawing.
 *
 * Guards the overlay against the coordinates that mean "unknown": NaN from a
 * failed box-model resolve, and the (0,0) that a default-initialised pointer
 * state produces. Drawing those would put a cursor in the top-left corner
 * during every action that did not resolve a target, which is worse than
 * drawing nothing because it looks like a real click.
 *
 * @param {unknown} x Horizontal viewport coordinate.
 * @param {unknown} y Vertical viewport coordinate.
 * @returns {boolean}
 */
export function isDrawablePoint(x, y) {
  const px = Number(x);
  const py = Number(y);
  if (!Number.isFinite(px) || !Number.isFinite(py)) return false;
  if (px < 0 || py < 0) return false;
  if (px === 0 && py === 0) return false;
  return true;
}

/**
 * The overlay mode a CDP input event should produce.
 *
 * mousePressed is the moment worth pulsing: mouseReleased at the same point
 * would pulse twice for one click, and mouseMoved is a track, not an action.
 *
 * @param {string} cdpType CDP Input event type.
 * @returns {"move"|"click"|null} null when the event should not draw at all.
 */
export function cursorModeForEvent(cdpType) {
  switch (String(cdpType || "")) {
    case "mousePressed":
      return "click";
    case "mouseMoved":
    case "mouseWheel":
      return "move";
    default:
      return null;
  }
}
