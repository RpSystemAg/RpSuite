const fs = require('node:fs');
const { createHash } = require('node:crypto');

// Quote a value in JavaScript source, including characters significant in HTML.
function serializeScriptValue(value) {
  const serialized = JSON.stringify(value);
  return typeof serialized === 'string'
    ? serialized.replace(/[<>&/\u2028\u2029]/g, character =>
        '\\u' + character.charCodeAt(0).toString(16).padStart(4, '0'))
    : serialized;
}

function replaceOnce(source, before, after) {
  const index = source.indexOf(before);
  if (index === -1 || source.indexOf(before, index + before.length) !== -1) {
    throw new Error('Review the upstream driver before rebuilding: ' + before.split('\n')[0]);
  }
  return source.slice(0, index) + after + source.slice(index + before.length);
}

function hardenCore(source) {
  const originalHash = createHash('sha256').update(source).digest('hex');
  if (originalHash !== '874451b4e7acf90cda4330be42db2259c9e5036c22150f18016f04768434234c') {
    throw new Error('Review the security patches against the new upstream Playwright Core');
  }
  // Serialize the regular expression as a Python string literal.
  const locatorLine = source.split('\n').find(line => line.includes('return `re.compile(r"'));
  if (!locatorLine) throw new Error('Python locator generator was not found');
  source = replaceOnce(source, locatorLine,
    '        return `re.compile(${JSON.stringify(body.source)}${suffix})`;');

  // Trace snapshots retain ordinary URLs and inline raster images.
  source = replaceOnce(source, [
    '    _sanitizeUrl(url3) {',
    '      if (url3.startsWith("javascript:") || url3.startsWith("vbscript:"))',
    '        return "";',
    '      return url3;',
    '    }',
  ].join('\n'), [
    '    _sanitizeUrl(url3) {',
    String.raw`      if (/^data:image\/(?:png|jpe?g|gif|webp|avif|bmp|x-icon)(?:;[^,]*)?,/i.test(url3))`,
    '        return url3;',
    '      try {',
    '        const protocol = new URL(url3, document.baseURI).protocol;',
    '        return ["http:", "https:", "blob:"].includes(protocol) ? url3 : "";',
    '      } catch {',
    '        return "";',
    '      }',
    '    }',
  ].join('\n'));

  source = replaceOnce(source,
    'function iniEntriesToConfig(entries) {\n  const config = {};',
    'function iniEntriesToConfig(entries) {\n  let config = {};');
  source = replaceOnce(source, '    setNestedValue(config, targetPath, value2);',
    '    config = withIniValue(config, targetPath, value2);');
  source = replaceOnce(source, [
    'function setNestedValue(obj, dotPath, value2) {',
    '  const parts = dotPath.split(".");',
    '  let current = obj;',
    '  for (let i = 0; i < parts.length - 1; i++) {',
    '    const part = parts[i];',
    '    if (!(part in current) || typeof current[part] !== "object" || current[part] === null)',
    '      current[part] = {};',
    '    current = current[part];',
    '  }',
    '  current[parts[parts.length - 1]] = value2;',
    '}',
  ].join('\n'), [
    'function withIniValue(obj, dotPath, value2) {',
    '  const parts = dotPath.split(".");',
    '  if (parts.some(part => part === "__proto__" || part === "prototype" || part === "constructor"))',
    '    return obj;',
    '  const parents = [];',
    '  let current = obj;',
    '  for (const part of parts) {',
    '    const descriptor = Object.getOwnPropertyDescriptor(current, part);',
    '    if (descriptor && !Object.hasOwn(descriptor, "value"))',
    '      throw new TypeError("INI entries must be data properties");',
    '    const copy = Object.defineProperties(Array.isArray(current) ? [] : {}, Object.getOwnPropertyDescriptors(current));',
    '    parents.push({ copy, part, descriptor });',
    '    const child = descriptor?.value;',
    '    current = child !== null && typeof child === "object" ? child : {};',
    '  }',
    '  let result = value2;',
    '  for (const { copy, part, descriptor } of parents.reverse()) {',
    '    const attributes = descriptor ?? { writable: true, enumerable: true, configurable: true };',
    '    Object.defineProperty(copy, part, { ...attributes, value: result });',
    '    result = copy;',
    '  }',
    '  return result;',
    '}',
  ].join('\n'));

  // Keep data literals safe in the generated initialization and WebView scripts.
  const scriptArguments = [
    'JSON.stringify(this._browserContext._browser.options.name)',
    'JSON.stringify(this._context.guid)',
    'JSON.stringify(kCoverageTakeName)}, ${this._sessionId()}',
    '.addBinding(${JSON.stringify(name)}, ${!!noGlobal})',
    '.removeBinding(${JSON.stringify(name)})',
    'document.write(${JSON.stringify(content)})',
  ];
  for (const argument of scriptArguments) {
    source = replaceOnce(source, argument, argument.replace('JSON.stringify(', 'serializeScriptValue('));
  }

  // Launch the real Electron executable with structured arguments on Windows.
  source = replaceOnce(source, [
    '        let shell = false;',
    '        if (process.platform === "win32") {',
    '          shell = true;',
    '          command = [command, ...electronArguments].map((arg2) => `"${escapeDoubleQuotes(arg2)}"`).join(" ");',
    '          electronArguments = [];',
    '        }',
  ].join('\n'), '        const shell = false;');
  return replaceOnce(source, [
    'function escapeDoubleQuotes(str) {',
    String.raw`  return str.replace(/"/g, '\\"');`,
    '}',
    '',
  ].join('\n'), serializeScriptValue.toString() + '\n');
}

function hardenUtils(source) {
  source = replaceOnce(source,
    'function esc(str) {\n  return JSON.stringify(str);\n}',
    serializeScriptValue.toString() + '\nfunction esc(str) {\n  return serializeScriptValue(str);\n}');
  source = replaceOnce(source,
    'functionName.indexOf("." + methodName) != functionName.length - methodName.length - 1',
    '!functionName.endsWith("." + methodName)');
  // Keep the original alphabets, with punctuation enumerated explicitly.
  source = replaceOnce(source,
    String.raw`/^\/[!#$&-;=?-\[\]_a-z~]*$/`,
    String.raw`/^\/[A-Za-z0-9!#$&'()*+,./:;=?@\[\]_~-]*$/`);
  return replaceOnce(source,
    String.raw`/^https?:\/\/[!#-;=?-[\]_a-z~A-Z]+$/`,
    String.raw`/^https?:\/\/[A-Za-z0-9!#$%&'()*+,./:;=?@\[\]_~-]+$/`);
}

if (require.main === module) {
  const path = process.argv[2];
  fs.writeFileSync(path, hardenCore(fs.readFileSync(path, 'utf8')));
}

module.exports = { hardenCore, hardenUtils };
