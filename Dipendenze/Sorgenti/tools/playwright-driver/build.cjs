const fs = require('node:fs');
const path = require('node:path');
const { build } = require('esbuild');
const { hardenUtils } = require('./harden-bundles.cjs');

async function main() {
  const output = path.resolve(process.argv[2]);
  const original = require(output);
  const result = await build({
    absWorkingDir: __dirname,
    entryPoints: ['utilsBundle.ts'],
    bundle: true,
    platform: 'node',
    format: 'cjs',
    target: 'node20',
    external: ['express', '@anthropic-ai/sdk'],
    alias: { 'raw-body': path.join(__dirname, 'raw-body.ts') },
    metafile: true,
    write: false,
    outfile: output,
  });

  const packages = new Map();
  for (const source of Object.keys(result.metafile.inputs)) {
    const base = source.lastIndexOf('node_modules/');
    if (base === -1) continue;
    const match = source.slice(base).match(/^node_modules\/(?:@[^/]+\/)?[^/]+(?=\/)/);
    if (!match) throw new Error('Cannot identify npm dependency: ' + source);
    const directory = path.join(__dirname, source.slice(0, base) + match[0]);
    const { name, version } = JSON.parse(fs.readFileSync(path.join(directory, 'package.json'), 'utf8'));
    packages.set(name + '@' + version, directory);
  }
  const originalNotice = fs.readFileSync(output + '.LICENSE', 'utf8');
  const notices = [...packages.keys()].sort().map(id => {
    const start = originalNotice.indexOf('%% ' + id + ' NOTICES AND INFORMATION BEGIN HERE');
    if (start !== -1) {
      const end = originalNotice.indexOf('%% ' + id + ' NOTICES AND INFORMATION END HERE', start);
      if (end !== -1) return originalNotice.slice(start, originalNotice.indexOf('\n', end));
    }
    const folder = packages.get(id);
    const files = fs.readdirSync(folder).filter(name => /^(?:licen[cs]e|copying|notice)(?:$|[-.])/i.test(name));
    const supplied = path.join(__dirname, 'notices', id.replaceAll('/', '__') + '.txt');
    const disclosures = files.map(name => path.join(folder, name));
    if (!disclosures.length && fs.existsSync(supplied)) disclosures.push(supplied);
    if (!disclosures.length) throw new Error('Missing license for ' + id);
    return '%% ' + id + ' NOTICES AND INFORMATION BEGIN HERE\n' +
      disclosures.sort().map(name => fs.readFileSync(name, 'utf8')).join('\n\n') +
      '\n%% ' + id + ' NOTICES AND INFORMATION END HERE';
  });
  const notice = 'RpSuite rebuild of Microsoft Playwright Core utilsBundle.js\n\n' +
    [...packages.keys()].sort().map(id => '- ' + id).join('\n') + '\n\n' + notices.join('\n\n') + '\n';
  const staged = output + '.rpsuite.cjs';
  try {
    fs.writeFileSync(staged, hardenUtils(result.outputFiles[0].text), { flag: 'wx' });
    const replacement = require(staged);
    if (Object.keys(original).sort().join('\n') !== Object.keys(replacement).sort().join('\n')) {
      throw new Error('The rebuilt Playwright driver changed its exported interface');
    }
    fs.renameSync(staged, output);
    fs.writeFileSync(output + '.LICENSE', notice);
  } finally {
    fs.rmSync(staged, { force: true });
  }
  console.log('Rebuilt Playwright utilsBundle with ' + packages.size + ' npm package versions');
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
