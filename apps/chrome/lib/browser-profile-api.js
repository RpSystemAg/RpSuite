// Native profile APIs are separate from the owned-tab DOM executor.
// Calls require exact operations; destructive bulk history/tree deletion is not implicit.
const fail = code => { const error = new Error(code); error.code = code; throw error; };
const text = (value, max = 8192) => {
  if (typeof value !== 'string' || !value.trim() || value.length > max) fail('profile_argument_invalid');
  return value;
};
const id = value => { const v = text(String(value ?? ''), 128); if (!/^\d+$/.test(v)) fail('profile_id_invalid'); return v; };
const url = value => {
  const parsed = new URL(text(value));
  if (!['https:', 'http:'].includes(parsed.protocol)) fail('profile_url_scheme_invalid');
  return parsed.href;
};
const limit = value => Math.max(1, Math.min(100, Number.isFinite(Number(value)) ? Math.floor(Number(value)) : 50));
// These Chrome APIs return the complete list. Bound each reply without dropping the tail.
const page = (rows, key, args, defaultSize) => {
  const offset = args.offset ?? 0;
  if (!Number.isSafeInteger(offset) || offset < 0) fail('profile_offset_invalid');
  const end = offset + limit(args.limit ?? defaultSize);
  return { [key]: rows.slice(offset, end), truncated: end < rows.length, next_offset: end < rows.length ? end : null };
};
const receipt = (operation, result, mutation = false, verified = true) => ({
  ok: true, operation, result, executed: true, verified,
  application_effect_verified: verified ? true : null, verificationStrength: 'native_api_readback',
  mutated: mutation, do_not_repeat_mutation: mutation && !verified,
  continuation_required: mutation && !verified,
});

export async function executeBrowserProfileStep(step, api = globalThis.chrome) {
  const operation = String(step.operation || '');
  const args = step.args && typeof step.args === 'object' ? step.args : {};
  const family = String(step.type || '').replace('profile_', '');
  if (!api?.[family]) fail('profile_api_unavailable');
  if (family === 'history') {
    if (operation === 'search') {
      const query = { text: String(args.text || '').slice(0, 1000), startTime: 0, maxResults: limit(args.limit) };
      for (const key of ['startTime', 'endTime']) {
        if (args[key] !== undefined) {
          if (!Number.isFinite(Number(args[key])) || Number(args[key]) < 0) fail('profile_time_invalid');
          query[key] = Number(args[key]);
        }
      }
      return receipt(operation, { items: await api.history.search(query), limit: query.maxResults });
    }
    const target = url(args.url);
    if (operation === 'visits') return receipt(operation, page(await api.history.getVisits({ url: target }), 'visits', args, 100));
    if (operation === 'add') {
      const prior = new Set((await api.history.getVisits({ url: target })).map(visit => visit.visitId));
      await api.history.addUrl({ url: target });
      const visits = await api.history.getVisits({ url: target }).catch(() => null);
      return receipt(operation, { url: target }, true, Boolean(visits?.some(visit => visit.visitId && !prior.has(visit.visitId))));
    }
    if (operation === 'delete_url') {
      await api.history.deleteUrl({ url: target });
      const visits = await api.history.getVisits({ url: target }).catch(() => null);
      return receipt(operation, { url: target }, true, Boolean(visits && visits.length === 0));
    }
  } else if (family === 'bookmarks') {
    const bounded = rows => page(rows, 'nodes', args, 50);
    if (operation === 'search') return receipt(operation, bounded(await api.bookmarks.search(text(args.query, 1000))));
    if (operation === 'children') return receipt(operation, bounded(await api.bookmarks.getChildren(id(args.parentId))));
    if (operation === 'get') return receipt(operation, bounded(await api.bookmarks.get(id(args.id))));
    if (operation === 'create') {
      const details = { parentId: id(args.parentId), title: text(args.title, 1000) };
      if (args.url !== undefined) details.url = url(args.url);
      const created = await api.bookmarks.create(details);
      const after = (await api.bookmarks.get(created.id).catch(() => []))[0];
      return receipt(operation, { node: after || created }, true, Boolean(after && after.id === created.id && after.parentId === details.parentId && after.title === details.title && (!details.url || after.url === details.url)));
    }
    const target = id(args.id);
    const beforeTarget = (await api.bookmarks.get(target))[0]; // Validate before mutation.
    if (operation === 'update') {
      const changes = {};
      if (args.title !== undefined) changes.title = text(args.title, 1000);
      if (args.url !== undefined) changes.url = url(args.url);
      if (!Object.keys(changes).length) fail('profile_changes_required');
      const changed = await api.bookmarks.update(target, changes);
      const after = (await api.bookmarks.get(target).catch(() => []))[0];
      return receipt(operation, { node: after || changed }, true, Boolean(after && Object.entries(changes).every(([key, value]) => after[key] === value)));
    }
    if (operation === 'move') {
      const destination = { parentId: id(args.parentId) };
      if (args.index !== undefined) {
        if (!Number.isInteger(args.index) || args.index < 0) fail('profile_index_invalid');
        destination.index = args.index;
      }
      const moved = await api.bookmarks.move(target, destination);
      const after = (await api.bookmarks.get(target).catch(() => []))[0];
      return receipt(operation, { node: after || moved }, true, Boolean(after && after.parentId === destination.parentId && (destination.index === undefined || after.index === destination.index)));
    }
    if (operation === 'remove') {
      await api.bookmarks.remove(target); // Chrome rejects nonempty folder removal.
      const remaining = await api.bookmarks.getChildren(beforeTarget.parentId).catch(() => null);
      return receipt(operation, { id: target, removed: true }, true, Boolean(remaining && !remaining.some(node => node.id === target)));
    }
  } else if (family === 'downloads') {
    if (operation === 'search') return receipt(operation, { items: await api.downloads.search({ query: args.query ? [String(args.query).slice(0, 1000)] : [], limit: limit(args.limit), orderBy: ['-startTime'] }) });
    if (operation === 'start') {
      const options = { url: url(args.url), saveAs: false, conflictAction: 'uniquify' };
      if (args.filename !== undefined) {
        const name = text(args.filename, 240);
        if (/[\\/:]|\.{2}|^\./.test(name)) fail('profile_filename_invalid');
        options.filename = name;
      }
      const downloadId = await api.downloads.download(options);
      const item = (await api.downloads.search({ id: downloadId }).catch(() => []))[0];
      return receipt(operation, { download_id: downloadId, item, terminal: item?.state === 'complete' }, true, Boolean(item && item.id === downloadId && item.url === options.url && ['in_progress', 'complete'].includes(item.state)));
    }
    const target = Number(id(args.id));
    if (!Number.isSafeInteger(target)) fail('profile_id_invalid');
    const before = (await api.downloads.search({ id: target }))[0];
    if (!before) fail('profile_download_missing');
    if (operation === 'status') return receipt(operation, { item: before });
    if (!['cancel', 'pause', 'resume'].includes(operation)) fail('profile_operation_unsupported');
    await api.downloads[operation](target);
    const after = (await api.downloads.search({ id: target }).catch(() => []))[0];
    const verified = Boolean(after && (operation === 'pause' ? after.paused : operation === 'resume' ? !after.paused && ['in_progress', 'complete'].includes(after.state) : after.state === 'interrupted'));
    return receipt(operation, { item: after || before }, true, verified);
  }
  fail('profile_operation_unsupported');
}
