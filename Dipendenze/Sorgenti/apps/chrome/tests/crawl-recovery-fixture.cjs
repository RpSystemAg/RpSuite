const assert = require('node:assert/strict');
const hits = new Map();
const productPaths = Array.from({ length: 378 }, (_, index) =>
  '/products/' + String(index + 1).padStart(3, '0') + '-' + 'catalogue-product-'.repeat(10));

function respond(req, res) {
  if (!req.url.startsWith('/rp-recovery-')) return false;
  if (req.url === '/rp-recovery-slow-navigation') {
    const timer=setTimeout(()=>res.end('<title>Slow navigation fixture</title>'),5000);
    res.on('close',()=>clearTimeout(timer));
    return true;
  }
  hits.set(req.url, (hits.get(req.url) || 0) + 1);
  const base = 'http://' + req.headers.host;
  const document = (type, items) => {
    const tag = type === 'sitemapindex' ? 'sitemap' : 'url';
    return `<${type}>${items.map(item => `<${tag}><loc>${base}${item}</loc></${tag}>`).join('')}</${type}>`;
  };
  const xml = {
    '/rp-recovery-product-sitemap.xml': document('urlset', productPaths),
    '/rp-recovery-list.xml': document('urlset', ['/rp-recovery-first', '/rp-recovery-next']),
    '/rp-recovery-index.xml': document('sitemapindex', ['/rp-recovery-list.xml', '/rp-recovery-list.xml', '/rp-recovery-extra.xml']),
    '/rp-recovery-extra.xml': document('urlset', ['/rp-recovery-last']),
    '/rp-recovery-error.xml': document('urlset', ['/rp-recovery-forged']),
    '/rp-recovery-invalid.xml': '<html><loc>/rp-recovery-forged</loc></html>',
    '/rp-recovery-unbalanced.xml': '<urlset><url><loc>/rp-recovery-wrong</loc></urlset>',
    '/rp-recovery-doctype.xml': '<!DOCTYPE urlset><urlset/>',
    '/rp-recovery-names.xml': '<s:urlset xmlns:s="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:i="urn:example:image"><s:url><s:loc>/rp-recovery-&#97;?a=1&amp;b=2</s:loc><i:image><i:loc>/rp-recovery-thumbnail</i:loc></i:image></s:url><s:url><s:loc><![CDATA[/rp-recovery-b?c=1&d=2]]></s:loc></s:url></s:urlset>',
    '/rp-recovery-missing.xml': '<urlset><url><lastmod>2026-11-27</lastmod></url><url><loc>https://example.invalid/</loc></url></urlset>',
  };
  if (Object.hasOwn(xml, req.url)) {
    res.writeHead(req.url === '/rp-recovery-error.xml' ? 503 : 200, { 'Content-Type': 'application/xml' });
    res.end(xml[req.url]);
  } else {
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end(req.url === '/rp-recovery-first'
      ? '<title>First</title><a href="/rp-recovery-next">Second</a>'
      : '<title>Second</title><p>Final page</p>');
  }
  return true;
}

async function checkRecovery({ check, worker, url, target, send, wait, detachWorker, setSession }) {
  const seed = new URL('/rp-recovery-first', url).href;
  const sitemap = (name, args = {}) => worker.evaluate(({ href, args }) =>
    testEngine.runAutonomousSitemapCrawler(href, args), { href: new URL(name, url).href, args });
  await check('sitemap handles exact limits, overflow, repeated children and invalid HTTP/XML', async () => {
    assert.equal((await sitemap('/rp-recovery-list.xml', { max_urls: 2 })).complete, true);
    const clipped = await sitemap('/rp-recovery-list.xml', { max_urls: 1 });
    assert.deepEqual([clipped.count, clipped.urls_truncated, clipped.complete], [1, true, false]);
    const nested = await sitemap('/rp-recovery-index.xml', { max_sitemaps: 2 });
    assert.deepEqual([nested.sitemap_count, nested.count, nested.sitemaps_truncated, nested.partial], [2, 2, true, true]);
    const full = await sitemap('/rp-recovery-index.xml', { max_sitemaps: 3 });
    assert.deepEqual([full.sitemap_count, full.count, full.complete], [3, 3, true]);
    const names = await sitemap('/rp-recovery-names.xml');
    assert.deepEqual(names.urls, ['/rp-recovery-a?a=1&b=2', '/rp-recovery-b?c=1&d=2'].map(path => new URL(path, url).href));
    const missing = await sitemap('/rp-recovery-missing.xml');
    assert.deepEqual([missing.invalid_locations, missing.out_of_scope_locations, missing.complete], [1, 1, false]);
    for (const [name, code] of [['error', 'sitemap_http_status'], ['invalid', 'sitemap_invalid_document'], ['unbalanced', 'sitemap_invalid_document'], ['doctype', 'sitemap_invalid_document']]) {
      const failed = await sitemap('/rp-recovery-' + name + '.xml');
      assert.deepEqual([failed.count, failed.complete, failed.errors[0].error.code], [0, false, code]);
    }
    const probe = await worker.evaluate(({ seed, sitemap }) => testEngine.runAutonomousLinkCrawler({}, seed, {
      inventory_from_sitemap: true, sitemap_url: sitemap, max_pages: 1,
    }), { seed, sitemap: new URL('/rp-recovery-list.xml', url).href });
    assert.deepEqual([probe.successful_count, probe.inventory_complete, probe.partial], [1, false, true]);
  });

  await check('a fresh MV3 worker resumes a cleaned crawl batch once under the same lease', async () => {
    hits.delete('/rp-recovery-first');
    hits.delete('/rp-recovery-next');
    const config = { hostType: 'rpconnector', apiBase: new URL(url).origin,
      siteUrl: new URL(url).origin, deviceId: 'fixture-crawl-device', deviceKey: 'fixture-crawl-key' };
    const state = { phase: 'in_flight', taskId: 'isolated-crawl', leaseToken: 'fixture-only', stepIndex: 0,
      jobUuid: 'fixture-job', objectiveId: 'fixture-objective', remoteHostType: 'rpconnector',
      remoteIssuer: JSON.stringify([config.hostType, config.apiBase, config.deviceId]),
      inFlight: { type: 'contract_action', action: 'playwright_link_crawl', digest: 'fixture-digest',
        attemptId: 'initial', startedAt: Date.now(), stepIndex: 0, mutating: true } };
    const args = { max_pages: 2, max_depth: 1, delay_ms: 10000 };
    await worker.evaluate(async ({ state, seed, args, config }) => {
      await chrome.storage.local.set({ prstudioConfig: config });
      await testEngine.saveActiveTask(state);
      void testEngine.runAutonomousLinkCrawler(state, seed, args).catch(() => {});
      return true;
    }, { state, seed, args, config });
    let boundary;
    for (let i = 0; i < 100; i++) {
      boundary = await worker.evaluate(async state => (await testEngine.readCrawlBoundary(state))?.pages.length, state);
      if (boundary === 1) break;
      await wait(50);
    }
    assert.equal(boundary, 1);
    assert.equal(await worker.evaluate(async state => !!await testEngine.readCrawlBoundary(state), { ...state, leaseToken: 'different-fixture' }), false);
    const current = (await send('Target.getTargets')).targetInfos.find(t => t.type === 'service_worker' && t.url === target.url);
    assert.ok(current);
    const previousWorker = await worker.evaluate(() => globalThis.fixtureWorkerMarker = crypto.randomUUID());
    const extensionPage = await send('Target.createTarget', { url: new URL('worker-lifecycle-fixture.html', target.url).href });
    const pageSession = (await send('Target.attachToTarget', { targetId: extensionPage.targetId, flatten: true })).sessionId;
    try {
      // Stop the running worker, preserving the extension and its in-memory
      // chrome.storage.session. Reloading the extension clears this storage.
      await send('ServiceWorker.enable', {}, pageSession);
      await detachWorker();
      await send('ServiceWorker.stopAllWorkers', {}, pageSession);
      await send('ServiceWorker.startWorker', { scopeURL: new URL('./', current.url).href }, pageSession);
      let next;
      for (let i = 0; i < 80; i++) {
        next = (await send('Target.getTargets')).targetInfos.find(t => t.type === 'service_worker' && t.url === current.url);
        if (next) break;
        await wait(100);
      }
      assert.ok(next, 'the original extension worker must be replaced');
      const session = (await send('Target.attachToTarget', { targetId: next.targetId, flatten: true })).sessionId;
      setSession(session);
      await send('Runtime.enable', {}, session);
      for (let i = 0; i < 60 && !await worker.evaluate(() => !!globalThis.testEngine); i++) await wait(50);
      assert.notEqual(await worker.evaluate(() => globalThis.fixtureWorkerMarker), previousWorker,
        'an entirely new worker execution context must handle the continuation');
      const denied = await worker.evaluate(async ({ state, config }) => {
        const original = (await chrome.storage.local.get('prstudioConfig')).prstudioConfig;
        if (JSON.stringify(original) !== JSON.stringify(config)) {
          // Object key order is not authority; compare all binding fields.
          for (const k of Object.keys(config)) if (original?.[k] !== config[k]) throw Error('original pairing missing');
        }
        try {
          await chrome.storage.local.remove('prstudioConfig');
          const missing = await testEngine.recoverSavedTask();
          await chrome.storage.local.set({ prstudioConfig: { ...config, deviceId: 'replacement-device' } });
          const replaced = await testEngine.recoverSavedTask();
          const saved = (await chrome.storage.local.get('prstudioActiveTask')).prstudioActiveTask;
          const boundary = await testEngine.readCrawlBoundary(state);
          return { missing, replaced, taskId: saved?.taskId, leaseToken: saved?.leaseToken,
            remoteIssuer: saved?.remoteIssuer, pages: boundary?.pages.length };
        } finally { await chrome.storage.local.set({ prstudioConfig: config }); }
      }, { state, config });
      assert.deepEqual(denied.missing, { action: 'preserve_cancel', reason: 'previous_task_issuer_requires_reconciliation' });
      assert.deepEqual(denied.replaced, denied.missing);
      assert.deepEqual([denied.taskId, denied.leaseToken, denied.remoteIssuer, denied.pages],
        [state.taskId, state.leaseToken, state.remoteIssuer, 1]);
      const result = await worker.evaluate(async ({ state, seed, args }) => {
        const recovery = await testEngine.recoverSavedTask();
        if (recovery.action !== 'resume_crawl_boundary') throw Error(JSON.stringify(recovery));
        const resumed = { ...state, crawlResumeAttempt: state.inFlight.attemptId,
          inFlight: { ...state.inFlight, attemptId: 'fresh-worker-attempt' } };
        try { return await testEngine.runAutonomousLinkCrawler(resumed, seed, args); }
        finally { await testEngine.clearActiveTask(); await chrome.storage.local.remove('prstudioConfig'); }
      }, { state, seed, args });
      assert.deepEqual([result.page_count, result.successful_count, result.resumed_from_page_count, result.partial], [2, 2, 1, false]);
      assert.equal(hits.get('/rp-recovery-first'), 1);
      assert.equal(hits.get('/rp-recovery-next'), 1);
    } finally {
      await send('Target.closeTarget', { targetId: extensionPage.targetId }).catch(() => {});
    }
  });
}

module.exports = { respond, checkRecovery, productPaths };
