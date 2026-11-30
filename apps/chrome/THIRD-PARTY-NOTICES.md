# Third-party notices — RpSuite Browser Extension 2.0.0 / Browser Bridge 3.1.0

This extension includes RpSuite integration code and a compatibility transport derived from Microsoft Playwright's Playwright Extension / Playwright Core implementation at tag `v1.63.0`.

## Microsoft Playwright

- Repository: `microsoft/playwright`
- Playwright Core: `1.63.0`
- Playwright Extension package: `0.4.0`
- License: Apache-2.0
- Incorporated/derived concepts and code paths: extension protocol v2 command/event allowlist, debugger/tab relay lifecycle, deterministic tab-to-CDP-session model, and reconnect/tab ownership behavior.
- RpSuite modifications: Native Messaging bootstrap (`com.rpsuite.browser_bridge`), WordPress-rooted delegated browser identity, authenticated loopback data plane, deterministic RP profile/session/tab identity, and fail-closed policy for explicit real-browser requests.

The full Apache-2.0 license and Playwright NOTICE are included under `THIRD-PARTY-LICENSES/`.

Relevant upstream source blobs at `v1.63.0`:

- `relayConnection.ts`: `928820ef973a834b2d9aa3e4cb95d83d3ad01e65`
- `cdpRelayV2.ts`: `013e4eea888acfe494dd61599904fca037c275e0`
- `browserModel.ts`: `13269c8884a54358f5335ffc52f9f95f8014d23b`
- `protocol.ts`: `a54b02d257407a455fd558666b20ab7c5bbc395a`

This build does not require the Microsoft Playwright Extension to be installed separately; RpSuite implements the compatible execution bridge inside its own extension and Local Agent.

## Sitemap XML parser

The extension bundles sax 1.6.1 in `lib/sax.js`. The npm release's original `lib/sax.js` has SHA-256 `1cdc1270d987cb0f6ee66dd8efb01c50511aa14d17b6163bbbffb21df8cf1c06`. The extension adds an ES module wrapper around those bytes. The distribution includes the Blue Oak Model License 1.0.0 in `THIRD-PARTY-LICENSES/SAX-LICENSE.md`. [Upstream package](https://www.npmjs.com/package/sax/v/1.6.1)
