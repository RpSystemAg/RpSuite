import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { createResidentCdpFixture } from './resident-cdp-fixture.mjs';

function consentFixture() {
  const source = fs.readFileSync(new URL('../lib/resident-tab-consent.js', import.meta.url), 'utf8')
    .replace(/^export\s+/gm, '');
  const events = {};
  const tab = { id: 11, windowId: 2, url: 'https://personal.example/orders', title: 'Orders' };
  const event = name => ({ addListener(listener) { events[name] = listener; } });
  const chrome = {
    runtime: { onInstalled: event('installed') },
    contextMenus: { create() {}, onClicked: event('clicked') },
    tabs: {
      get: async id => id === tab.id ? { ...tab } : null,
      onUpdated: event('updated'),
      onRemoved: event('removed'),
      onDetached: event('detached'),
    },
  };
  const context = { chrome, URL, Date };
  vm.createContext(context);
  vm.runInContext(`${source}\nglobalThis.consentApi = { manualExistingTabConsents, consumeRpBrowserExistingTabConsent, rpBrowserExistingTabScopeActive };`, context);
  return { api: context.consentApi, events, tab };
}

test('native Chrome consent is one-use and bound to the approved origin and window', async () => {
  const fixture = consentFixture();
  fixture.events.clicked({ menuItemId: 'rpsuite-authorize-existing-tab' }, { ...fixture.tab });
  await new Promise(resolve => setImmediate(resolve));
  const receipt = await fixture.api.consumeRpBrowserExistingTabConsent(fixture.tab);
  assert.equal(receipt.origin, 'https://personal.example');
  assert.equal(receipt.windowId, 2);
  assert.equal(fixture.api.rpBrowserExistingTabScopeActive(11, receipt), true);
  assert.equal(fixture.api.rpBrowserExistingTabScopeActive(11, { ...receipt, windowId: 3 }), false);
  assert.equal(fixture.api.rpBrowserExistingTabScopeActive(11, { ...receipt, origin: 'https://other.example' }), false);
  await assert.rejects(fixture.api.consumeRpBrowserExistingTabConsent(fixture.tab), /browser_existing_tab_consent_required/);
});

test('origin changes revoke resident consent and raw CDP cannot navigate adopted tabs', async () => {
  const fixture = consentFixture();
  fixture.events.clicked({ menuItemId: 'rpsuite-authorize-existing-tab' }, { ...fixture.tab });
  await new Promise(resolve => setImmediate(resolve));
  const receipt = await fixture.api.consumeRpBrowserExistingTabConsent(fixture.tab);
  fixture.events.updated(fixture.tab.id, { url: 'https://other.example/' });
  assert.equal(fixture.api.rpBrowserExistingTabScopeActive(11, receipt), false);

  const cdp = createResidentCdpFixture();
  await assert.rejects(cdp.cdp(7, 'Page.navigate', { url: 'https://other.example/' }, 'raw'));
  assert.deepEqual(cdp.commands, []);
});
