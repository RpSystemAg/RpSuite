const METRICS = {
  jsUsedBytes: "JSHeapUsedSize",
  jsTotalBytes: "JSHeapTotalSize",
  documents: "Documents",
  nodes: "Nodes",
  jsEventListeners: "JSEventListeners",
};

export function readHeapUsage(metrics = []) {
  const counters = new Map(metrics.map(({ name, value }) => [name, value]));
  return Object.fromEntries(Object.entries(METRICS).map(([field, counter]) => {
    const value = counters.get(counter);
    return [field, Number.isSafeInteger(value) && value >= 0 ? value : null];
  }));
}

export function summarizeHeapUsage(samples) {
  const first = samples[0];
  const last = samples.at(-1);
  return Object.fromEntries(Object.keys(METRICS).map(field => {
    const values = samples.map(sample => sample[field]).filter(Number.isSafeInteger);
    return [field, {
      initial: first[field],
      final: last[field],
      minimum: values.length ? Math.min(...values) : null,
      peak: values.length ? Math.max(...values) : null,
      delta: first[field] !== null && last[field] !== null ? last[field] - first[field] : null,
      readings: values.length,
    }];
  }));
}
