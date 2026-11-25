---
name: rpsuite-distribution-lifecycle
description: Validate RpSuite installer, Chrome profile, ChatGPT plugin, WordPress pairing and multi-user rollout without hard-coded identities, duplicate windows or blind reinstall loops.
---
# RpSuite generic multi-user release and recovery

Profiles, names, account identifiers, workstation paths, domain names and WordPress URLs in a screenshot are installation-specific observations, NEVER defaults or fixed selections. Treat UI screenshots as references for *where* to inspect, not *which* user to select. The currently connected user's authenticated profile, site and browser session must be discovered from their actual authorized pairing and session metadata.

## Chrome and Edge
- Inspect existing connected Browser Bridge sessions, Chrome profile state, native host registrations and current tabs before launching a browser. If the correct session exists, reuse it.
- If Chrome displays its profile picker, visually verify the current customer's selected Chrome profile. Do not automatically click a profile by display name, image, index or screen coordinate. When multiple extension-enabled profiles exist and ownership cannot be established, require explicit user selection and fail closed.
- Never repeatedly launch Chrome in a recovery loop. Do not force `--new-window`, open extension internal URLs as a connectivity workaround or reinstall merely because the profile picker appeared. Use a bounded launch attempt, a cooldown and a readback of extension worker + Native Messaging identity. If not connected, report the exact blocker.
- For Chrome builds that report `worker_instance_id`, record it before and after maintenance. A different `connection_epoch` with the same worker ID demonstrates transport reconnection. A changed worker ID after reloading the intended extension demonstrates a new worker instance. If either worker ID is absent, the older worker can remain compatible, but reload is unverified. Pair this evidence with the installed module hash and a successful owned-tab readback.
- Protect existing tabs, cookies, sessions and customer data. Explicit tab adoption consent, scope and origin fencing remain enforced even if the UI panel is simplified.
- Exercise isolated fixtures containing at least three arbitrary profile names, zero/one/multiple valid installations and multiple distinct WordPress domains before marking multi-tenant support verified.

## Three independent installation surfaces
1. Chrome/Edge MV3 extension is installed in a particular browser profile and pairs with that profile's native host. A ZIP or extension directory on disk does not prove live loading.
2. WordPress plugin is installed on each authorized WordPress site; discover the site from the pairing and verify plugin version/hash and live REST MCP readback. Never hard-code a particular shop URL or mutate another paired site.
3. ChatGPT's Plugin sidebar manages the plugin/app attached to the user's ChatGPT account or workspace, not the WordPress plugin nor the Chrome extension. Read the owned plugin ID and current release, preserve its App/MCP bindings, update via an expected release ID, and verify current release. Do not assume an account-level plugin update grants browser profile permissions.

## Release proof and recovery
- Before any install, update, uninstall or repair, record version, hashes, current processes, active jobs and backup/restore readiness. Do not interrupt WooCommerce media recovery or other production writes without a safe handoff.
- Reproduce bug -> patch source and stage -> automated unit/security/contract QA -> isolated E2E -> installer upgrade test -> real profile visual/Native Messaging readback -> verify WordPress and ChatGPT plugin versions independently.
- Use signed installer and signed binaries for trusted enterprise distribution; missing signing credentials is an explicit release blocker, not a reason to create an untrusted self-signed substitute.
- Avoid blind retries, repeated UI openings and recursive reinstall loops; stop at a real identity/permissions/profile blocker. Keep explicit evidence matrices per environment and user/profile/site. Never equate 100% static contract validation with 100% runtime production verification.
