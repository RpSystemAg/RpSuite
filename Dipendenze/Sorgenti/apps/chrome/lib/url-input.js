/**
 * Accept the URL a human actually types.
 *
 * WHY
 * ---
 * Every URL entry point in this extension went straight to `new URL(value)`.
 * That constructor throws a bare TypeError on anything without a scheme, so
 * "google.com" and "miosito.it" - which is how people and models write a site -
 * failed with "Invalid URL" before any of the real logic ran.
 *
 * Two separate user-visible failures came from this one omission:
 *
 *   browser_open   validateNavigationUrl("google.com") threw url_invalid, which
 *                  the plugin reported as a bare technical_error with no code.
 *   pairing        normalizeSiteUrl("miosito.it") threw a raw TypeError, so the
 *                  side panel showed "Errore: Invalid URL" for what was simply a
 *                  missing "https://".
 *
 * Browser-automation tooling that people find usable does not do this. The
 * reference behaviour is a navigation input that documents itself as accepting a
 * URL "with or without protocol, defaults to https://", and that is what this
 * implements. Defaulting to https rather than http matters: silently downgrading
 * a typed host to cleartext would be a worse bug than the one being fixed.
 *
 * WHAT IT DELIBERATELY DOES NOT DO
 * --------------------------------
 * It does not turn arbitrary text into a URL. A value that already carries a
 * scheme is never rewritten - "javascript:alert(1)" stays a javascript: URL and
 * is rejected by the protocol check rather than being laundered into
 * "https://javascript:alert(1)". A value with whitespace, or with no dot and no
 * port, is not a host and is refused. The coercion applies to exactly one
 * shape: a bare authority that a person would recognise as a website.
 */

const MAX_USER_URL_INPUT_LENGTH = 8192;

function isAsciiLetter(code) {
  return (code >= 65 && code <= 90) || (code >= 97 && code <= 122);
}

function isAsciiDigit(code) {
  return code >= 48 && code <= 57;
}

function schemeColonIndex(value) {
  if (!value || !isAsciiLetter(value.charCodeAt(0))) return -1;
  for (let index = 1; index < value.length; index += 1) {
    const code = value.charCodeAt(index);
    if (code === 58) return index;
    if (!isAsciiLetter(code) && !isAsciiDigit(code) && code !== 43 && code !== 45 && code !== 46) return -1;
  }
  return -1;
}

/**
 * "localhost:8080" matches HAS_SCHEME - "localhost" is a scheme-shaped token
 * followed by a colon - and new URL() duly reads it as the scheme "localhost:"
 * with path "8080". A host and port is not a scheme, and this is the shape a
 * person types most often for a local site, so it has to be excluded before the
 * scheme branch. A scheme whose remainder is nothing but digits is a port.
 *
 * Found by the test below, not by inspection: the first version of this file
 * turned "localhost:8080" into "localhost://8080".
 */
function isSchemeShapedHostAndPort(value, colonIndex) {
  if (colonIndex < 1) return false;
  let digits = 0;
  for (let index = colonIndex + 1; index < value.length; index += 1) {
    const code = value.charCodeAt(index);
    if (code === 47 || code === 63 || code === 35) break;
    if (!isAsciiDigit(code) || digits === 5) return false;
    digits += 1;
  }
  return digits > 0;
}

function colonPrefixLooksLikeHumanHost(value, colonIndex) {
  if (colonIndex < 1) return false;
  const prefix = value.slice(0, colonIndex).toLowerCase();
  return prefix === "localhost" || prefix.includes(".");
}

/**
 * A bare authority: host[:port][/path][?query][#fragment], no spaces.
 * Requires either a dot in the host or an explicit port, so "localhost:8080"
 * and "example.com" both qualify while "open the site" does not.
 */
function hasAsciiLabelData(value) {
  for (let index = 0; index < value.length; index += 1) {
    const code = value.charCodeAt(index);
    if (isAsciiLetter(code) || isAsciiDigit(code)) return true;
  }
  return false;
}

/**
 * Validate only the authority-shaped prefix before delegating canonical URL
 * parsing to the platform. This deliberately uses a single linear scan instead
 * of a repeated-label regular expression: URL input is untrusted and a long
 * near-match must never turn navigation or pairing into a ReDoS boundary.
 */
function isBareAuthorityCandidate(value) {
  if (!value || value.length > MAX_USER_URL_INPUT_LENGTH) return false;

  let authorityEnd = value.length;
  for (let index = 0; index < value.length; index += 1) {
    const code = value.charCodeAt(index);
    if (code <= 32 || code === 127 || code === 92) return false;
    if (code === 47 || code === 63 || code === 35) {
      authorityEnd = index;
      break;
    }
  }

  const authority = value.slice(0, authorityEnd);
  if (!authority || authority.includes("@") || authority.includes("[") || authority.includes("]")) return false;

  const firstColon = authority.indexOf(":");
  let host = authority;
  let explicitPort = false;
  if (firstColon >= 0) {
    if (firstColon === 0 || firstColon !== authority.lastIndexOf(":")) return false;
    host = authority.slice(0, firstColon);
    const port = authority.slice(firstColon + 1);
    if (!port || port.length > 5) return false;
    for (let index = 0; index < port.length; index += 1) {
      if (!isAsciiDigit(port.charCodeAt(index))) return false;
    }
    explicitPort = true;
  }

  if (!host || !hasAsciiLabelData(host)) return false;
  return host.toLowerCase() === "localhost" || host.includes(".") || explicitPort;
}

/**
 * Turn user input into a parsed URL, supplying https:// when the scheme is the
 * only thing missing.
 *
 * @param {string} value Raw input from a person, a model, or a stored config.
 * @returns {{url: URL, coerced: boolean} | null} Parsed URL and whether a scheme
 *   was added, or null when the value cannot be read as a URL at all.
 */
export function parseUserUrl(value) {
  const raw = String(value == null ? "" : value).trim();
  if (!raw || raw.length > MAX_USER_URL_INPUT_LENGTH) return null;

  const colonIndex = schemeColonIndex(raw);
  if (
    colonIndex >= 0
    && !isSchemeShapedHostAndPort(raw, colonIndex)
    && !colonPrefixLooksLikeHumanHost(raw, colonIndex)
  ) {
    try {
      return { url: new URL(raw), coerced: false };
    } catch {
      return null;
    }
  }

  // Protocol-relative ("//example.com") is a scheme-less absolute URL and is
  // the same missing-https case.
  const candidate = raw.startsWith("//") ? raw.slice(2) : raw;
  if (!isBareAuthorityCandidate(candidate)) return null;

  try {
    const url = new URL(`https://${candidate}`);
    // A host that survives the regex but produces an empty or punctuation-only
    // hostname is not a host. This closes values such as "..." which WHAT IT
    // DELIBERATELY DOES NOT DO promises not to guess into a website.
    return url.hostname && hasAsciiLabelData(url.hostname) && !url.username && !url.password
      ? { url, coerced: true }
      : null;
  } catch {
    return null;
  }
}

/**
 * Describe what was accepted, for logs and error messages.
 *
 * @param {string} original Raw input.
 * @param {{url: URL, coerced: boolean}} parsed Result of parseUserUrl.
 * @returns {string}
 */

/**
 * Resolve the WordPress REST pairing endpoint without changing the public MCP
 * identity the operator configured. If the operator supplied the canonical MCP
 * URL, replace only its final /mcp segment. If they supplied the site root, use
 * the historical WordPress REST route. The returned endpoint always stays on
 * the same origin.
 *
 * @param {URL} parsedInput Parsed URL returned by parseUserUrl().
 * @returns {string} Same-origin pairing endpoint.
 */
export function resolveWordPressPairingEndpoint(parsedInput) {
  if (!(parsedInput instanceof URL)) throw new TypeError("parsedInput must be a URL");
  const pairingUrl = new URL(parsedInput.href);
  if ([...pairingUrl.searchParams].length===1 &&
      pairingUrl.searchParams.get("rest_route")==="/prstudio-unified/v1/mcp") {
    pairingUrl.searchParams.set("rest_route","/prstudio-unified/v1/pair");
    pairingUrl.hash = "";
    return pairingUrl.href;
  }
  pairingUrl.search = "";
  pairingUrl.hash = "";
  const inputPath = String(pairingUrl.pathname || "").replace(/\/+$/, "");
  if (/\/wp-json\/prstudio-unified\/v1\/mcp$/i.test(inputPath)) {
    pairingUrl.pathname = inputPath.replace(/\/mcp$/i, "/pair");
  } else if (/\/wp-json\/prstudio-unified\/v1\/pair$/i.test(inputPath)) {
    pairingUrl.pathname = inputPath;
  } else {
    pairingUrl.pathname = "/wp-json/prstudio-unified/v1/pair";
  }
  return pairingUrl.toString();
}

export function describeUrlInput(original, parsed) {
  if (!parsed) return `"${String(original).slice(0, 120)}"`;
  return parsed.coerced
    ? `"${String(original).slice(0, 80)}" read as ${parsed.url.href}`
    : parsed.url.href;
}
