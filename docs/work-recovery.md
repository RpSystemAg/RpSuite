# Verified recovery of interrupted persistent work

## Scope and trust boundary

A timeout, missing response, or new OAuth authorization does not prove that the prior mutation did not run. An unfinished effect is never automatically replayed or rolled back. Ordinary ownership checks remain in force. Installation administrators can review stale work from Tools > PR STUDIO, with an explicit confirmation, a work-specific nonce and a revalidated state fingerprint.

This is not a universal effect verifier. Only exact, single native operations with a complete registered evidence adapter can use non-file administrative finalization. A previous-version session without evidence is not retroactively certified.

## Supported recovery adapters

| Adapter | Scope | Independent evidence |
| --- | --- | --- |
| File write | Existing file-only recovery contract | Exact captured path, expected file SHA-256, full readback, preserved visual/plan restrictions |
| `legacy.direct.update-object-meta` | One literal string set or deletion on one post or term; public keys rank_math_title, rank_math_description, rank_math_focus_keyword, _yoast_wpseo_title, _yoast_wpseo_metadesc, _wp_attachment_image_alt (attachments only) | Existing object identity, one exact metadata row or verified absence, no duplicates, normalized target digest |
| `legacy.direct.update-product` | Existing simple product; name, description, short_description only; no mixed field updates | Exact persisted post fields, unchanged product critical metadata, taxonomy relationships and price/stock lookup row |

Unsupported representations (including serialized metadata), untracked compound/workflow effects, unknown external adapters, orders, stock and pricing mutations, product creation/deletion, variations, plugin/theme/configuration changes, and third-party effects are NOT certified by these adapters. Their ordinary execution path is unchanged where no adapter is selected. Ambiguous or unreadable evidence for a selected adapter fails closed.

## Lifecycle

1. Under the existing work-lifecycle lock, validate the original owner, exact native capability, supported inputs and current preconditions.
2. Persist a bounded server-derived target descriptor and before/expected SHA-256 digests in the active work option. Confirm the option bytes in the database before invoking the original executor once.
3. Independently re-read the database after normal execution. The ordinary verified checkpoint can close the work only when the observed state matches.
4. An interrupted response leaves evidence behind. Stale non-file intents are marked recovery-required even without a file rollback container. No new mutation may use the pending work.
5. The administrator reviews current evidence. Only a distinct expected target, a matching repeated readback, an idle execution queue and an unchanged fingerprint permit finalization. The original owner receives a bounded receipt recording the verified postcondition, not an assertion that the original process caused it.
6. If the target is unchanged, differs from the expected state, or has ambiguous rows/collateral changes, retain the work for reconciliation. Never certify the intended mutation solely from a completion flag.
7. Active work capacity is an admission limit, not a reason to evict older unresolved evidence.

The shared installation lock serializes tested work transitions, but does not stop unrelated WordPress plugins or human administrators from writing to the database. A readback is a bounded observation, not a global transaction or proof of arbitrary external side effects. A public/cache consistency check remains distinct from persistence verification.

## Tests

- `php -n tests/integration/test-admin-work-recovery.php apps/wordpress/rpsuite-unified-control`
- `python -B -m unittest discover -s tests/qa -v`
- `python -B tools/release.py --output <isolated-output>`
- Windows disposable integration: `python -B tools/system_acceptance/admin_recovery.py --wordpress <core-directory> --woocommerce <woo-directory> --php <php.exe> --mariadb <bin-directory> --output <isolated-output> --plugin-archive <exact-wordpress-zip>`

The last fixture installs isolated WordPress/WooCommerce/MariaDB, validates the exact package inventory and hashes, runs previous file-recovery and concurrency tests, exercises ordinary native writes, and deliberately exits PHP inside actual metadata/product hooks before and after the database effect. A separate process verifies persistence, owner isolation, nonce checks, duplicate/mismatched data, unchanged prices/inventory, and the ability to admit a subsequent authorized work. The exact-package hosted acceptance invokes the same suite. The source QA resilience matrix includes the unit test and the fixture inventory identifies real-environment prerequisites.

No test operates on production data. Deployment still requires the source-linked distribution gate and authorized production verification.
