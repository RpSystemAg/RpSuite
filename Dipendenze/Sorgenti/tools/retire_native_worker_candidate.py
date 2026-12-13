"""One-shot reviewed migration. Prepare Git objects only; never update a ref."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp

REPO = Path(__file__).resolve().parents[3]
BASE = Path('Dipendenze/Sorgenti')
EXT = BASE / 'apps/chrome'
WORKER = EXT / 'service-worker.js'
SCRIPT = BASE / 'tools/retire_native_worker_candidate.py'
WORKFLOW = Path('.github/workflows/retire-native-worker-candidate.yml')
LOG = Path('Dipendenze/REGISTRO-LAVORO.md')
SUM = Path('Dipendenze/SHA256SUMS.txt')
CHANGED = set()
DELETED = set()


def sha(data):
    return hashlib.sha256(data).hexdigest()


def read(path):
    return (REPO / path).read_bytes()


def write(path, data):
    if isinstance(data, str):
        data = data.encode('utf-8')
    (REPO / path).write_bytes(data)
    CHANGED.add(path)


def remove(path):
    (REPO / path).unlink()
    DELETED.add(path)


def rep(s, old, new):
    if s.count(old) != 1:
        raise ValueError(f'Anchor count {s.count(old)}: {old[:120]}')
    return s.replace(old, new)


def cut(s, start, end, replacement=''):
    a = s.index(start)
    b = s.index(end, a + len(start))
    return s[:a] + replacement + s[b:]


def edit(path, transform):
    data = read(path)
    text = data.decode('utf-8')
    crlf = '\r\n' in text
    new = transform(text.replace('\r\n', '\n'))
    write(path, new.replace('\n', '\r\n') if crlf else new)


def worker(s):
    s = rep(s, 'import { evaluateOfficialMutationReadback } from "./lib/official-mutation-verification.js";\n', '')
    s, count = re.subn(r'^import \{ executeOfficialCandidate[^\n]+\n', '', s, flags=re.M)
    assert count == 1
    s = rep(s, 'import { ensureRpBrowserBridge, rpBrowserBridgeStatus, hasBrowserWindows, disconnectRpBrowserBridge, consumeRpBrowserExistingTabConsent, rpBridgeCreatedTabScope, rpBrowserExistingTabScopeActive } from "./lib/resident-tab-consent.js";', 'import { hasBrowserWindows, clearResidentTabConsents, consumeRpBrowserExistingTabConsent, rpBrowserExistingTabScopeActive } from "./lib/resident-tab-consent.js";')
    s = rep(s, 'const OFFICIAL_PLAYWRIGHT_COMPAT_ENGINE = "official_playwright_compat";\n', '')
    s = rep(s, '  LOCAL_CORE_CONFIG: "prstudioLocalCoreConfig",\n  REMOTE_HOST_PREFERENCE: "prstudioRemoteHostPreference",\n', '')
    s = cut(s, '// Evidence capture and normal browser interaction remain on the resident', '// The WordPress artifact store accepts')
    s = rep(s, 'const NATIVE_BRIDGE_HOST = "com.rpsuite.browser_bridge";\nlet officialPlaywrightStatusCache = { at: 0, configured: false, available: false, running: false, error: "" };\nlet officialPlaywrightStatusPeer = \'\';\n', '')
    s = rep(s, 'const OFFICIAL_PLAYWRIGHT_STATUS_TTL_MS = 30_000;\n', '')
    s = s.replace('disconnectRpBrowserBridge()', 'clearResidentTabConsents()')
    s = rep(s, 'STORAGE_KEYS.CONFIG, STORAGE_KEYS.LOCAL_CORE_CONFIG, STORAGE_KEYS.REMOTE_HOST_PREFERENCE, STORAGE_KEYS.LOCAL_WORKFLOWS', 'STORAGE_KEYS.CONFIG, STORAGE_KEYS.LOCAL_WORKFLOWS')
    s = rep(s, '    await chrome.storage.local.setAccessLevel?.({ accessLevel: "TRUSTED_CONTEXTS" }).catch(logError);', '    await chrome.storage.local.setAccessLevel?.({ accessLevel: "TRUSTED_CONTEXTS" }).catch(logError);\n    // Remove obsolete credentials without contacting the previous issuer.\n    await chrome.storage.local.remove(["prstudioLocalCoreConfig", "prstudioRemoteHostPreference"]).catch(logError);')
    s = cut(s, 'async function ensureNativeBridge(', 'async function forgetPairing()')
    s = re.sub(r'^    officialPlaywright(?:ExtensionAttempts|RetryOwner|Automatic|CompatibilityOnly|OffloadPolicy):[^\n]*\n', '', s, flags=re.M)
    s = re.sub(r'^    nativeLocalCoreWake:[^\n]*\n', '', s, flags=re.M)
    s = rep(s, 'const key = config.hostType === "local_core" ? STORAGE_KEYS.LOCAL_CORE_CONFIG : STORAGE_KEYS.CONFIG;', 'const key = STORAGE_KEYS.CONFIG;')
    s = rep(s, 'if (config.hostType !== "local_core" && heartbeat?.web_push)', 'if (heartbeat?.web_push)')
    s = rep(s, 'if (config.hostType !== "local_core" && !options.skipPushEnsure && heartbeat?.web_push)', 'if (!options.skipPushEnsure && heartbeat?.web_push)')
    s = rep(s, 'if (saved.remoteHostType === "local_core") return { ok: false, resumed: false, blocked: true, reason: "legacy_local_task_requires_reconciliation" };', 'if (saved.remoteHostType && saved.remoteHostType !== "wordpress") return { ok: false, resumed: false, blocked: true, reason: "previous_task_issuer_requires_reconciliation" };')
    s = rep(s, 'const hostType = config.hostType === "local_core" ? "local_core" : "wordpress";', 'const hostType = "wordpress";')
    s = rep(s, 'if (hostType === "wordpress") await ensureWordPressPushSubscription({ config, skipHeartbeat: true }).catch(() => {});', 'await ensureWordPressPushSubscription({ config, skipHeartbeat: true }).catch(() => {});')
    s = rep(s, '  if (!saved?.taskId) return { action: "none" };\n  const disposition = recoveryDisposition(saved);', '  if (!saved?.taskId) return { action: "none" };\n  if (saved.remoteHostType && saved.remoteHostType !== "wordpress") return { action: "preserve_cancel", reason: "previous_task_issuer_requires_reconciliation" };\n  const disposition = recoveryDisposition(saved);')
    s = cut(s, '    const officialRecovery = saved?.inFlight?.officialRecovery || null;', '    const leaseToken = saved.leaseToken;')
    s = rep(s, 'A durable non-Playwright mutation was interrupted by a process crash; it will not be replayed blindly.', 'A durable browser mutation was interrupted by a process crash; it will not be replayed blindly.')
    s = cut(s, '      const plannedOfficialAction = officialActionForStep(', '        tabId = await resolveTabId(state, step);', '      assertResidentExecutionEngine(state, step);\n      if (stepRequiresOwnedTab(step)) {\n')
    s = cut(s, '      if (durableMutation && explicitOfficialCompatibility) {', '      await saveActiveTask(state);')
    s = rep(s, '      const officialResult = await maybeExecuteOfficialPlaywrightStep(state, step, tabId);\n      const result = officialResult || await executeStepWithRetry(state, step);', '      const result = await executeStepWithRetry(state, step);')
    s = cut(s, 'let residentBridgeActionTail = Promise.resolve();', 'function requestedBrowserExecutionEngine(')
    s = cut(s, 'function officialPlaywrightCompatibilityEnabled(', 'async function executeStepWithRetry(', '''function assertResidentExecutionEngine(state = {}, step = {}) {
  const engine = requestedBrowserExecutionEngine(state, step);
  if (![BROWSER_ENGINE_ID, PAGE_RUNTIME_COMPAT_ENGINE].includes(engine)) {
    throw codedError("browser_execution_engine_unsupported", "Use the resident browser executor.", { preDispatch: true, executed: false, mutated: false });
  }
}

''')
    s = rep(s, '  const supervisorOwned = officialPlaywrightCompatibilityEnabled(state, step);\n  const attempts = (!mutatingStep && !supervisorOwned && sameOperationReadRetry.has(step.type))', '  assertResidentExecutionEngine(state, step);\n  const attempts = (!mutatingStep && sameOperationReadRetry.has(step.type))')
    s = rep(s, 'if (!supervisorOwned && canFreshRestart(state, step, lastError, attemptsUsed))', 'if (canFreshRestart(state, step, lastError, attemptsUsed))')
    s = cut(s, '/**\n * Explicit compatibility lane only.', 'async function verifyPostcondition(')
    s = cut(s, 'async function readOfficialMutationTargetState(', 'async function runNativeElementAction(')
    s = rep(s, 'if (config.hostType === "local_core") throw codedError("native_executor_retired", "Local Core transport is disabled.");', 'if (config.hostType && config.hostType !== "wordpress") throw codedError("task_issuer_unsupported", "Only the paired WordPress control plane is supported.");')
    s = rep(s, 'const [wordpress, localCore, preference, active, logs, agentWindowId, tabs, pollRecoveryRow] = await Promise.all([\n    getConfig(), getLocalCoreConfig(), getRemoteHostPreference(), getActiveTask(), getLogs(), getAgentWindowId(), listOwnedTabs(), chrome.storage.local.get(STORAGE_KEYS.POLL_RECOVERY).catch(() => ({}))', 'const [wordpress, active, logs, agentWindowId, tabs, pollRecoveryRow] = await Promise.all([\n    getConfig(), getActiveTask(), getLogs(), getAgentWindowId(), listOwnedTabs(), chrome.storage.local.get(STORAGE_KEYS.POLL_RECOVERY).catch(() => ({}))')
    s = rep(s, '  const officialPlaywrightStatus = { configured: false, available: false, running: false };\n', '')
    s = rep(s, '  const nativeBridge = rpBrowserBridgeStatus();\n', '')
    s = cut(s, '    localCorePaired: false,', '    activeRemoteHost:')
    s = rep(s, '    localCorePort: null,\n    localCoreDeviceId: null,\n', '')
    s = cut(s, '      officialPlaywright: {', '      resident_cdp: {')
    s = rep(s, 'const key = next.hostType === "local_core" ? STORAGE_KEYS.LOCAL_CORE_CONFIG : STORAGE_KEYS.CONFIG;', 'const key = STORAGE_KEYS.CONFIG;')
    s = cut(s, 'async function getLocalCoreConfig()', 'async function getControlPlaneConfig()')
    s = cut(s, 'async function getActiveRemoteConfig()', 'async function getOrderedRemoteConfigs()', '''async function getActiveRemoteConfig() {
  const stored = await chrome.storage.local.get([STORAGE_KEYS.CONFIG, STORAGE_KEYS.ACTIVE]);
  const wordpress = stored[STORAGE_KEYS.CONFIG] || null;
  const active = stored[STORAGE_KEYS.ACTIVE] || null;
  // Do not reassign the lease of an interrupted task from a different issuer.
  if (active?.remoteHostType && active.remoteHostType !== "wordpress") return null;
  return wordpress?.deviceKey && (!wordpress.hostType || wordpress.hostType === "wordpress") ? wordpress : null;
}

''')
    s = rep(s, '  const stored = await chrome.storage.local.get([STORAGE_KEYS.CONFIG, STORAGE_KEYS.LOCAL_CORE_CONFIG]);\n  if (hostType === "local_core") return null; // Preserve historical receipts; never send to a retired issuer.\n  return stored[STORAGE_KEYS.CONFIG] || null;', '  if (hostType && hostType !== "wordpress") return null;\n  return getConfig();')
    s = rep(s, '      if (!onlyDeliveryId && onlyTaskId && String(entry?.taskId || "") !== String(onlyTaskId)) { retained.push(entry); continue; }\n      try {', '      if (!onlyDeliveryId && onlyTaskId && String(entry?.taskId || "") !== String(onlyTaskId)) { retained.push(entry); continue; }\n      if (entry?.remoteHostType && entry.remoteHostType !== "wordpress") { retained.push(entry); continue; }\n      try {')
    forbidden = r'/playwright/(?:status|execute|verify)|getLocalCoreConfig|maybeExecuteOfficialPlaywrightStep|executeOfficialCandidate|nativeLocalCoreWake|NATIVE_BRIDGE_HOST|rpBrowserBridgeStatus|ensureNativeBridge|LOCAL_CORE_CONFIG|__RPSUITE_EXECUTE_ACTION__|explicitOfficialCompatibility|officialRecovery|officialStatusPeerKey|supervisorOwned'
    assert not re.search(forbidden, s), 'Remaining retired executable identifier'
    return s


def apply():
    assert sp.check_output(['git', 'hash-object', str(WORKER)], cwd=REPO, text=True).strip() == 'c315ccf04bc5c2ade9853dc0fbf84ba0ae3e7c74', 'Worker changed; do not overwrite concurrent edits'
    edit(WORKER, worker)
    cons = EXT / 'lib/resident-tab-consent.js'
    edit(cons, lambda s: re.sub(r'^export (?:async )?function (?:ensureRpBrowserBridge|rpBrowserBridgeStatus|rpBridgeCreatedTabScope)\([^\n]*\n', '', s.replace('export function disconnectRpBrowserBridge()', 'export function clearResidentTabConsents()').replace('Resident adoption and Playwright bind must share an ephemeral scope,', 'Resident adoption must use an ephemeral scope,'), flags=re.M))
    store = EXT / 'lib/storage-cleanup.js'
    edit(store, lambda s: rep(s, '  "prstudioLocalCoreConfig",\n  "prstudioRemoteHostPreference",\n', ''))
    for rel in ('lib/playwright-official-lane.js','tests/m11-playwright-mirror-ownership.test.mjs','tests/target-ref-official-binding.test.mjs'):
        remove(EXT / rel)
    e2e = EXT / 'tests/cdp-only-e2e.cjs'
    def update_e2e(s):
        s = rep(s, 'readDomElementValue, executeJavascriptSource, captureScreenshot, cdp, pageDimensions, ensureWorkerRuntimeReady, locateSelectorInCdpSession };', 'readDomElementValue, executeJavascriptSource, captureScreenshot, cdp, pageDimensions, ensureWorkerRuntimeReady, locateSelectorInCdpSession, actionToSteps };')
        return rep(s, "globalThis.__RPSUITE_EXECUTE_ACTION__({action:'prstudio_command',arguments:{domain:'browser',operation:family,facet:operation,args}})", "{const arguments_={domain:'browser',operation:family,facet:operation,args};const [step]=testEngine.actionToSteps('prstudio_command',arguments_);return testEngine.executeStepWithRetry({action:'prstudio_command',arguments:arguments_,taskId:'profile-fixture',stepIndex:0},step)}")
    edit(e2e, update_e2e)
    reconnect = EXT / 'tests/session05-bridge-reconnect.test.mjs'
    edit(reconnect, lambda s: s.replace(" assert.equal((await resident.ensureRpBrowserBridge()).connected,false);\n","").replace(" assert.equal(resident.rpBridgeCreatedTabScope(tab.id),false);\n","").replace(" assert.equal(nativeAttempts,0);\n console.log"," resident.clearResidentTabConsents();\n assert.equal(nativeAttempts,0);\n console.log"))
    edit(EXT / 'tests/session06-background-gates.test.mjs', lambda s: s.replace('disconnectRpBrowserBridge', 'clearResidentTabConsents'))
    edit(EXT / 'tests/deterministic-engine-alignment.test.mjs', lambda s: cut(s, "test('service worker gates", '\n});', '''test('service worker uses resident execution only and rejects unsupported engines', () => {
  assert.match(sw, /function assertResidentExecutionEngine\\(/);
  assert.match(sw, /assertResidentExecutionEngine\\(state, step\\)/);
  assert.doesNotMatch(sw, /maybeExecuteOfficialPlaywrightStep|executeOfficialCandidate|\\/playwright\\/(?:execute|verify|status)/);
  assert.match(sw, /const result = await executeStepWithRetry\\(state, step\\)/);'''))
    # Add a new exact-source regression, without deleting resident security tests.
    newtest = EXT / 'tests/retired-executor-absence.test.mjs'
    write(newtest, """import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const worker=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
test('retired or unknown executor is rejected before resolving a target',()=>{
  const start=worker.indexOf('function requestedBrowserExecutionEngine('),end=worker.indexOf('async function executeStepWithRetry(',start);
  assert.ok(start>=0&&end>start);
  const sandbox={BROWSER_ENGINE_ID:'cdp_first_v4_deterministic',PAGE_RUNTIME_COMPAT_ENGINE:'page_runtime_compat',codedError:(code,message,data)=>Object.assign(Error(message),{code,data})};
  vm.createContext(sandbox);vm.runInContext(worker.slice(start,end),sandbox);
  for(const engine of ['official_playwright_compat','retired','unknown']) assert.throws(()=>sandbox.assertResidentExecutionEngine({}, {execution_engine:engine}),e=>e.code==='browser_execution_engine_unsupported'&&e.data.executed===false&&e.data.mutated===false);
  sandbox.assertResidentExecutionEngine({},{});sandbox.assertResidentExecutionEngine({}, {execution_engine:'page_runtime_compat'});
  assert.equal(fs.existsSync(new URL('../lib/playwright-official-lane.js',import.meta.url)),false);
});
test('old issuer receipts cannot be replayed or reassigned to the WordPress device',async()=>{
  const start=worker.indexOf('async function terminalDeliveryConfig('),end=worker.indexOf('async function deliverTerminalEntry(',start);
  assert.ok(start>=0&&end>start);let calls=0;
  const sandbox={getConfig:async()=>{calls++;return {deviceKey:'fixture'}}};vm.createContext(sandbox);vm.runInContext(worker.slice(start,end),sandbox);
  assert.equal(await sandbox.terminalDeliveryConfig('retired'),null);assert.equal(calls,0);
  assert.equal((await sandbox.terminalDeliveryConfig('wordpress')).deviceKey,'fixture');assert.equal(calls,1);
});
""")
    # Only update the canonical Chrome manifests; tests are excluded from packaging.
    mf = EXT / 'COMPONENT-MANIFEST.json'
    fi = EXT / 'FILE-INTEGRITY.json'
    manifest = json.loads(read(mf))
    rows = []
    for path in sorted((REPO / EXT).rglob('*')):
        if not path.is_file():
            continue
        rel = path.relative_to(REPO / EXT).as_posix()
        if rel.startswith('tests/') or rel in manifest['integrity_exclusions']:
            continue
        data = path.read_bytes()
        rows.append({'path':rel,'bytes':len(data),'sha256':sha(data)})
    manifest.update(files=rows,file_count=len(rows),tree_digest=sha(''.join(f"{r['path']}\0{r['bytes']}\0{r['sha256']}\n" for r in rows).encode()))
    write(mf,json.dumps(manifest,ensure_ascii=False,indent=2)+'\n')
    integrity=json.loads(read(fi))
    integrity['files']={r['path']:{'size':r['bytes'],'sha256':r['sha256']} for r in rows}
    data=read(mf)
    integrity['files']['COMPONENT-MANIFEST.json']={'size':len(data),'sha256':sha(data)}
    integrity['files']=dict(sorted(integrity['files'].items()))
    write(fi,json.dumps(integrity,ensure_ascii=False,indent=2)+'\n')
    for p in sorted(CHANGED):
        if p.suffix in ('.js','.mjs','.cjs'):
            sp.run(['node','--check',str(p)],cwd=REPO,check=True)
    for name in ['retired-executor-absence.test.mjs','retired-native-transport.test.mjs','session05-bridge-reconnect.test.mjs','session06-background-gates.test.mjs','cdp-first-engine.test.mjs','m08-bridge-cdp-security.test.mjs','deterministic-engine-alignment.test.mjs']:
        sp.run(['node','--test',str(EXT/'tests'/name)],cwd=REPO,check=True)
    write(LOG,read(LOG)+b'\n2026-12-13: rimozione fisica corsia esterna dal service worker, modulo Playwright e codice di riconnessione; conservazione ricevute precedenti senza tentativi di rete. Sette test mirati Node eseguiti con esito positivo sul candidato; inventari aggiornati. Non costituisce collaudo operativo completo. I cataloghi generati e le altre dipendenze devono ancora essere ripuliti.\n')
    remove(WORKFLOW)
    remove(SCRIPT)
    rows={line[66:]:line[:64] for line in read(SUM).decode().splitlines() if line}
    for path in DELETED:
        rows.pop(path.as_posix(),None)
    for path in CHANGED:
        rows[path.as_posix()]=sha(read(path))
    write(SUM,''.join(f'{digest}  {name}\n' for name,digest in sorted(rows.items())))
    expected={p.as_posix() for p in CHANGED|DELETED}
    diff=set(sp.check_output(['git','diff','--name-only','-z'],cwd=REPO).decode().strip('\0').split('\0'))
    untracked=set(sp.check_output(['git','ls-files','--others','--exclude-standard','-z'],cwd=REPO).decode().strip('\0').split('\0'))-{''}
    assert diff|untracked==expected, (diff|untracked)^expected
    print('MIGRATION_SCOPE',json.dumps(sorted(expected)),flush=True)


def api(path, body=None):
    cmd=['gh','api','--method','GET' if body is None else 'POST',path]
    raw=None
    if body is not None:
        cmd+=['--input','-']
        raw=json.dumps(body).encode()
    return json.loads(sp.check_output(cmd,input=raw,cwd=REPO))


def candidate():
    repo=os.environ['GITHUB_REPOSITORY']
    parent=os.environ['GITHUB_SHA']
    assert os.environ['GITHUB_REF']=='refs/heads/RpConnectorSystem'
    assert sp.check_output(['git','rev-parse','HEAD'],cwd=REPO,text=True).strip()==parent
    remote=api(f'repos/{repo}/git/ref/heads/RpConnectorSystem')['object']['sha']
    assert remote==parent,'Concurrent official branch change; no candidate published'
    base_tree=api(f'repos/{repo}/git/commits/{parent}')['tree']['sha']
    entries=[{'path':p.as_posix(),'mode':'100644','type':'blob','sha':None} for p in sorted(DELETED)]
    for p in sorted(CHANGED):
        entries.append({'path':p.as_posix(),'mode':'100644','type':'blob','content':read(p).decode('utf-8')})
    tree=api(f'repos/{repo}/git/trees',{'base_tree':base_tree,'tree':entries})['sha']
    commit=api(f'repos/{repo}/git/commits',{'message':'Remove retired execution lane from browser worker and reconcile issuer ownership','tree':tree,'parents':[parent]})['sha']
    print('REVIEWABLE_CANDIDATE_COMMIT='+commit,flush=True)
    print('EXPECTED_PARENT='+parent,flush=True)
    # No update to any Git reference. The caller must review and publish explicitly.


if __name__=='__main__':
    apply()
    candidate()
