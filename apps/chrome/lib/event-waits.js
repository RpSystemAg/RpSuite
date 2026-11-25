/** Return the newest matching event that was observed after a wait began. */
export function findFreshBufferedEvent(events = [], { method = "", startedAt = 0, match = null } = {}) {
  const items = Array.isArray(events) ? events : [];
  const threshold = Number(startedAt || 0);
  for (let index = items.length - 1; index >= 0; index -= 1) {
    const event = items[index];
    if (!event || Number(event.at || 0) < threshold) continue;
    if (method && String(event.method || "") !== String(method)) continue;
    if (typeof match === "function" && !match(event)) continue;
    return event;
  }
  return null;
}
