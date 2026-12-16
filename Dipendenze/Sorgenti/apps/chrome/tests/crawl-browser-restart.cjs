// Drives only the extension worker through CDP so the extension owns its page debuggers.
const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const fs = require('node:fs/promises');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { setTimeout: delay } = require('node:timers/promises');

async function waitFor(read, description, timeout = 25_000) {
  const deadline = Date.now() + timeout;
  do {
    const result = await read();
    if (result) return result;
    await delay(100);
  } while (Date.now() < deadline);
  throw new Error('Timed out waiting for ' + description);
}

async function launch(executable, extension, profile) {
  await fs.mkdir(path.join(profile,'Default'), {recursive:true});
  const preferences = path.join(profile,'Default','Preferences');
  try { await fs.writeFile(preferences, JSON.stringify({extensions:{ui:{developer_mode:true}}}), {flag:'wx'}); }
  catch (error) { if (error.code !== 'EEXIST') throw error; }
  const portFile = path.join(profile, 'DevToolsActivePort');
  await fs.rm(portFile, { force: true });
  const browser = spawn(executable, ['--headless=new', '--enable-unsafe-extension-debugging',
    '--no-first-run', '--no-sandbox', '--site-per-process', '--disable-background-networking', '--disable-component-update',
    '--remote-debugging-port=0', '--user-data-dir=' + profile,
    '--disable-extensions-except=' + extension, '--load-extension=' + extension, 'about:blank'],
  { stdio: ['ignore','ignore','pipe'], windowsHide: true });
  let diagnostics = '';
  browser.stderr.on('data', chunk => { diagnostics = (diagnostics + chunk.toString()).slice(-4000); });
  const exited = once(browser, 'exit');
  exited.catch(() => {});
  let socket;
  let send;
  let workerSession;
  let actualBrowserPid;
  const isAlive = pid => { try { process.kill(pid,0); return true; } catch (error) { if(error.code === 'ESRCH') return false; throw error; } };
  const close = async () => {
    try {
      if (socket?.readyState === WebSocket.OPEN) {
        if (workerSession) {
          await send('Target.detachFromTarget', { sessionId: workerSession }).catch(() => {});
        }
        await Promise.race([send('Browser.close').catch(() => {}), exited, delay(5000, null, { ref: false })]);
      }
      if (actualBrowserPid) {
        const deadline=Date.now()+15000;
        while (isAlive(actualBrowserPid) && Date.now()<deadline) await delay(100);
        if (isAlive(actualBrowserPid)) throw new Error('Isolated Chromium PID still alive after Browser.close: '+actualBrowserPid);
      }
      if (!await Promise.race([exited.then(() => true), delay(12_000, false, { ref: false })])) {
        browser.kill();
        await Promise.race([exited, delay(12_000, null, { ref: false }).then(() => {
          throw new Error('Isolated browser did not exit: pid ' + browser.pid);
        })]);
      }
    } finally {
      socket?.close();
    }
  };
  try {
    const port = await waitFor(async () => {
      // Windows Chromium can relaunch its main process. The exact disposable
      // profile DevTools port, not the initial launcher PID, proves readiness.
      const contents = await fs.readFile(portFile, 'utf8').catch(() => '');
      return /^\d+$/u.test(contents.split('\n')[0].trim()) && contents.split('\n')[0].trim();
    }, 'DevTools port');
    const url = 'http://127.0.0.1:' + port + '/json/version';
    const version = await waitFor(() => fetch(url).then(response => response.json()).catch(() => null), 'DevTools');
    socket = new WebSocket(version.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {
      socket.addEventListener('open', resolve, { once: true });
      socket.addEventListener('error', reject, { once: true });
    });
    let nextId = 0;
    const pending = new Map();
    socket.addEventListener('message', event => {
      const message = JSON.parse(event.data);
      if (!Number.isSafeInteger(message.id)) return;
      const receive = pending.get(message.id);
      if (typeof receive === 'function') receive(message);
    });
    send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
      const id = ++nextId;
      const timer = setTimeout(() => {
        pending.delete(id);
        reject(new Error('CDP timeout: ' + method));
      }, 12_000);
      timer.unref();
      pending.set(id, message => {
        clearTimeout(timer);
        pending.delete(id);
        if (message.error) reject(new Error(message.error.message));
        else resolve(message.result);
      });
      socket.send(JSON.stringify({ id, method, params, sessionId }));
    });
    const processInfo = await send('SystemInfo.getProcessInfo');
    actualBrowserPid = processInfo.processInfo.find(p=>p.type==='browser')?.id;
    assert.ok(Number.isSafeInteger(actualBrowserPid) && actualBrowserPid>0, 'Actual browser process identity missing');
    const worker = await waitFor(async () => (await send('Target.getTargets')).targetInfos
      .find(target => target.type === 'service_worker' && target.url.endsWith('/service-worker-bootstrap.js')),
    'extension service worker');
    const { sessionId } = await send('Target.attachToTarget', { targetId: worker.targetId, flatten: true });
    workerSession = sessionId;
    const evaluate = async (source, value) => {
      const result = await send('Runtime.evaluate', {
        expression: '(' + source.toString() + ')(' + JSON.stringify(value) + ')',
        awaitPromise: true, returnByValue: true,
      }, sessionId);
      if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description);
      return result.result.value;
    };
    await waitFor(() => evaluate(() => Boolean(globalThis.rpCrawlTest)), 'worker initialization');
    return { evaluate, close };
  } catch (error) {
    console.error('Isolated Chromium startup failed:', error.message, 'launcher exit:',browser.exitCode, 'diagnostics:', diagnostics);
    await close();
    throw error;
  }
}

function utcExpiry(seconds) {
  return new Date(Date.now() + seconds * 1000).toISOString().slice(0, 19).replace('T', ' ');
}

async function scenario(executable, extension, profile, mode) {
  const hits = {};
  const events = [];
  const terminal = [];
  let ready = false;
  let claimed = false;
  let restarted = false;
  const task = {
    task_uuid: 'crawl-fixture', job_uuid: 'job-fixture', objective_id: 'objective-fixture',
    idempotency_key: 'crawl-restart-fixture', lease_token: 'fixture-lease', step_index: 0,
    action: 'playwright_link_crawl', status: 'leased', lease_expires_gmt: utcExpiry(150),
  };
  const issuer = http.createServer(async (request, response) => {
    const route = new URL(request.url, 'http://127.0.0.1').pathname;
    if (route.startsWith('/wp-admin/') || route === '/wp-login.php' || route === '/danger') {
      hits[route] = (hits[route] || 0) + 1;
      events.push(route);
      response.end('Unsafe fixture route must never be reached');
      return;
    }
    if (mode === 'bulk' && route === '/bulk-sitemap.xml') {
      events.push('bulk_sitemap');
      response.setHeader('Content-Type', 'application/xml');
      const base = 'http://' + request.headers.host;
      response.end('<urlset>' + Array.from({length:85}, (_,i) =>
        '<url><loc>' + base + '/bulk-' + i + '</loc></url>').join('') + '</urlset>');
      return;
    }
    if (mode === 'bulk' && /^\/bulk-\d+$/.test(route)) {
      hits[route] = (hits[route] || 0) + 1;
      response.setHeader('Content-Type', 'text/html');
      if (route === '/bulk-37') {
        // Leave the actual network document in loading, then observe the
        // crawler close its owned tab after the bounded navigation timeout.
        response.write('<!doctype html><title>Slow bulk fixture</title><p>Incomplete');
        const timer = setTimeout(() => response.end('</p>'), 90_000);
        response.on('close', () => { clearTimeout(timer); events.push('slow_closed'); });
      } else {
        response.end('<!doctype html><title>Bulk fixture</title><p>' + route + '</p>');
      }
      return;
    }
    if (mode === 'long' && /^\/long-\d+$/.test(route)) {
      const n = Number(route.slice(6));
      hits[route] = (hits[route] || 0) + 1;
      response.setHeader('Content-Type', 'text/html');
      response.end('<!doctype html><title>Long fixture</title>' + (n < 5 ? '<a href="/long-' + (n+1) + '">Next</a>' + (n === 4 ? '<a href="/long-6">Last</a>' : '') : '<p>End</p>'));
      return;
    }
    if (route === '/crawl-first' || route === '/crawl-next') {
      hits[route] = (hits[route] || 0) + 1;
      events.push(route);
      response.setHeader('Content-Type', 'text/html');
      response.end('<!doctype html><title>Fixture</title>' +
        (route === '/crawl-first' ?
          '<a href="/wp-admin/plugins.php">Admin</a><a href="/wp-login.php?action=logout&amp;_wpnonce=fixture">Logout</a>' +
          '<a href="/danger?add-to-cart=123">Mutation</a><a href="/crawl-next">Next</a>' : '<p>Final page</p>'));
      return;
    }
    if (route === '/robots.txt') {
      response.setHeader('Content-Type', 'text/plain');
      response.end('User-agent: *\nAllow: /\n');
      return;
    }
    let result = { ok: true };
    if (route.endsWith('/tasks/next') && ready && !claimed) {
      claimed = true;
      result = { task };
    } else if (route.endsWith('/tasks/crawl-fixture')) {
      result = { ...task };
      if (restarted) {
        if (mode === 'expired') result.lease_expires_gmt = utcExpiry(-20);
        if (mode === 'replaced') result.lease_token = 'different-lease';
      }
    } else if (route.endsWith('/running')) {
      task.status = 'running';
    } else if (request.method === 'POST') {
      const chunks = [];
      for await (const chunk of request) chunks.push(chunk);
      const body = JSON.parse(Buffer.concat(chunks).toString() || '{}');
      if (route.endsWith('/tasks/crawl-fixture/heartbeat') && body.require_unexpired) {
        events.push('strict_heartbeat');
        result = { ok: ['valid','long','bulk'].includes(mode) && body.lease_token === 'fixture-lease', checked_unexpired: true };
        if (mode === 'bulk' && result.ok) task.lease_expires_gmt = utcExpiry(150);
      } else if (route.endsWith('/complete') || route.endsWith('/fail')) {
        const kind = route.split('/').at(-1);
        terminal.push({ kind, body });
        task.status = kind === 'complete' ? 'completed' : 'failed';
        result = { task_uuid: task.task_uuid, status: task.status };
      }
    }
    response.setHeader('Content-Type', 'application/json');
    response.end(JSON.stringify(result));
  });
  issuer.listen(0, '127.0.0.1');
  await once(issuer, 'listening');
  const origin = 'http://127.0.0.1:' + issuer.address().port;
  task.arguments = mode === 'bulk'
    ? { url: origin + '/bulk-0', inventory_from_sitemap: true, sitemap_url: origin + '/bulk-sitemap.xml',
        max_pages: 85, max_depth: 0, concurrency: 4, delay_ms: 100 }
    : mode === 'long'
      ? { url: origin + '/long-0', max_pages: 7, max_depth: 5, delay_ms: 10_000 }
      : { url: origin + '/crawl-first', max_pages: 2, max_depth: 1, delay_ms: 10_000 };
  let browser;
  try {
    browser = await launch(executable, extension, profile);
    await browser.evaluate(async siteUrl => {
      await rpCrawlTest.startRuntime('fixture_ready');
      await chrome.storage.local.set({ prstudioConfig: { siteUrl, apiBase: siteUrl, deviceKey: 'fixture-device' } });
    }, origin);
    ready = true;
    const started = Date.now();
    await browser.evaluate(() => { void rpCrawlTest.startRuntime('fixture_new_task'); });
    if (mode === 'bulk') {
      await waitFor(() => terminal.length === 1, '85-URL crawl with a clean intermediate timeout', 240_000);
      assert.equal(terminal[0].kind, 'complete');
      const report = terminal[0].body.result.observation.data;
      assert.equal(report.inventory_count, 85);
      assert.equal(report.page_count, 85);
      assert.equal(report.visited_count, 85);
      assert.equal(report.successful_count, 84);
      assert.equal(report.error_count ?? report.errors?.length, 1);
      assert.equal(report.partial, true);
      assert.equal(report.inventory_complete, false);
      assert.deepEqual(hits, Object.fromEntries(Array.from({length:85},(_,i)=>['/bulk-'+i,1])));
      assert.equal(events.filter(e=>e==='bulk_sitemap').length, 1);
      assert.equal(events.filter(e=>e==='slow_closed').length, 1);
      assert.ok(events.filter(e=>e==='strict_heartbeat').length >= 2);
      console.log('PASS browser process restart / bulk: ' + JSON.stringify(hits));
      return;
    }
    await waitFor(() => browser.evaluate(async () => {
      const row = (await chrome.storage.local.get('rpsuite_crawl_boundary_v1')).rpsuite_crawl_boundary_v1;
      return row?.pages.length === 1;
    }), 'first persisted crawl boundary');
    if (mode === 'long') {
      await waitFor(() => terminal.length === 1, 'crawl beyond ordinary step deadline', 150_000);
      assert.ok(Date.now() - started > 60_000);
      assert.equal(terminal[0].kind, 'complete');
      const report = terminal[0].body.result.observation.data;
      assert.equal(report.successful_count, 7);
      assert.equal(report.partial, false);
      assert.equal(report.resumed_from_page_count, 0);
      assert.deepEqual(hits, Object.fromEntries(Array.from({length:7},(_,i)=>['/long-'+i,1])));
      assert.equal(events.filter(e=>e==='strict_heartbeat').length, 6);
      console.log('PASS browser process restart / long: ' + JSON.stringify(hits));
      return;
    }
    assert.deepEqual(hits, { '/crawl-first': 1 });
    assert.equal(terminal.length, 0);
    await browser.close();
    browser = null;
    restarted = true;
    browser = await launch(executable, extension, profile);
    await waitFor(() => browser.evaluate(async () => {
      const stored = await chrome.storage.local.get(['prstudioActiveTask', 'rpsuite_crawl_boundary_v1']);
      return !stored.prstudioActiveTask && !stored.rpsuite_crawl_boundary_v1;
    }), 'startup to reconcile active crawl', 45_000);
    if (mode === 'valid') {
      assert.deepEqual(events, ['/crawl-first', 'strict_heartbeat', '/crawl-next']);
      assert.equal(terminal.length, 1);
      assert.equal(terminal[0].kind, 'complete');
      assert.equal(terminal[0].body.lease_token, 'fixture-lease');
      const report = terminal[0].body.result.observation.data;
      assert.equal(report.resumed_from_page_count, 1);
      assert.equal(report.successful_count, 2);
      assert.equal(report.scope_excluded_link_count, 3);
      assert.equal(report.crawl_scope_policy, 'public-link-safety-v1');
      assert.ok(report.discovered_links.every(url => !/wp-admin|wp-login|add-to-cart/.test(url)));
      assert.deepEqual(hits, { '/crawl-first': 1, '/crawl-next': 1 });
    } else {
      assert.deepEqual(events, mode === 'revoked_during_resume'
        ? ['/crawl-first', 'strict_heartbeat'] : ['/crawl-first']);
      assert.equal(terminal.length, 0);
    }
    console.log('PASS browser process restart / ' + mode + ': ' + JSON.stringify(hits));
  } catch (error) {
    const logs = await browser?.evaluate(async () => {
      const stored = await chrome.storage.local.get('prstudioLogs');
      return stored.prstudioLogs?.slice(-10).map(entry => entry.type);
    }).catch(() => []);
    console.error({ mode, hits, events, terminal: terminal.map(value => value.kind), logs });
    throw error;
  } finally {
    try { await browser?.close(); }
    finally { issuer.close(); }
  }
}

async function main() {
  const [executable, source = path.resolve(__dirname, '..'), only] = process.argv.slice(2);
  assert.ok(executable, 'Pass a Chromium executable as the first argument');
  const modes = ['valid', 'expired', 'replaced', 'revoked_during_resume', 'long', 'bulk'];
  assert.ok(!only || modes.includes(only), 'Unknown scenario');
  const folder = await fs.mkdtemp(path.join(os.tmpdir(), 'rpsuite-crawl-restart-'));
  try {
    const extension = path.join(folder, 'extension');
    await fs.cp(source, extension, { recursive: true });
    await fs.appendFile(path.join(extension, 'service-worker.js'), '\nexport { startRuntime };\n');
    await fs.appendFile(path.join(extension, 'service-worker-bootstrap.js'),
      '\nimport { startRuntime } from "./service-worker.js"; globalThis.rpCrawlTest = { startRuntime };\n');
    for (const mode of only ? [only] : modes) {
      await scenario(path.resolve(executable), extension, path.join(folder, mode), mode);
    }
  } finally {
    await fs.rm(folder, { recursive: true, force: true, maxRetries: 8, retryDelay: 250 });
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
