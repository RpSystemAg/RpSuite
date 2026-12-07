const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');

async function main() {
  const { tools } = require(path.resolve(process.argv[2]));
  const folder = await fs.mkdtemp(path.join(os.tmpdir(), 'rpsuite-ini-'));
  try {
    const configPath = path.join(folder, 'browser.ini');
    await fs.writeFile(configPath, [
      'browser.browserName=chromium',
      'browser.launchOptions.headless=true',
      'browser.launchOptions.args[]=--first',
      'browser.launchOptions.args[]=--second',
      'browser.launchOptions.args.1=--updated',
      'constructor=ignored',
    ].join('\n'));
    const config = await tools.resolveCLIConfigForMCP({ config: configPath }, {});
    assert.equal(config.browser.browserName, 'chromium');
    assert.equal(config.browser.launchOptions.headless, true);
    assert.ok(Array.isArray(config.browser.launchOptions.args));
    assert.deepEqual(config.browser.launchOptions.args.slice(0, 2), ['--first', '--updated']);
    assert.equal(Object.hasOwn(config, 'constructor'), false);
    console.log('Playwright MCP INI preserves nested options and arrays');
  } finally {
    await fs.rm(folder, { recursive: true, force: true });
  }
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
