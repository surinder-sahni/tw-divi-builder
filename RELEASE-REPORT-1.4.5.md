# Release report: Tech Webers MCP Builder for Divi 5, version 1.4.5

Date: 2026-11-13. Base: 1.4.4 (`8c17a04`). Package `tw-divi-builder-1.4.5.zip`, 87 entries,
SHA-256 `8eb66128c5bb3d28aa3c5db803f6b63e3987679a314f15f38f41330792ec422f`. The 1.4.4 zip is unchanged.

## Issues fixed

| Severity | File(s) | Problem | Correction |
|----------|---------|---------|------------|
| Low | `class-twdb-keys.php`, `class-twdb-audit-log.php` (5 calls), `class-twdb-backups.php`, `oauth/class-twdb-oauth-clients.php`, `tools/class-twdb-tools-modules.php`, `class-twdb-diagnostics.php` | 10 direct `mb_substr()` calls. Without mbstring they ran only because WordPress core defines a fallback `mb_substr()` in `wp-includes/compat.php`, and they failed outside WordPress. | They now use `TWDB_Text::substr()`, a character-based helper that needs no extension. The limits are unchanged: 60, 120, 300, 80, 60, 600, 180, 80, 80 and 500 characters. |
| Low | `class-twdb-text.php`, `tools/class-twdb-tools-reference.php` | When the byte budget was smaller than the next character, `range()` returned an empty range. A pager trusting it could loop forever. The reference tool was safe only because of its 1000-byte minimum. | New `next_offset()` returns null instead of a non-advancing offset, and the reference tool uses it. `MIN_PAGE_BYTES = 4` documents the smallest budget that always makes progress. The 1000-byte minimum is kept. |

No other mbstring, iconv or intl calls exist in plugin code. A static test (M0) checks this on every run.

`TWDB_Text::substr()` matches `mb_substr( …, 'UTF-8' )` on valid UTF-8, including negative offsets and lengths:

- 918,000 random cases with 0 mismatches during development;
- 22,800 cases in the permanent unit test.

Each invalid byte counts as one character and is left out of the output, so the output is always valid UTF-8.

## Tests

How each environment was run:

- **"No mbstring":** the extension was not loaded at all. PHP ran with every other extension, through `PHP_INI_SCAN_DIR`.
- **Docker runs** used the official `php:<v>-cli` images. mbstring is compiled into those images, so it can't be removed there.

| Environment | Unit tests | WordPress suite |
|-------------|------------|-----------------|
| WordPress 7.1.4 + PHP 7.4 / 8.0 / 8.1 / 8.2 / 8.4 (Docker) | 63/63 | 80/80 |
| WordPress 7.1.4 + PHP 8.3, with and without mbstring | 63/63 and 62/62 (the comparison with `mb_substr()` can't run without it) | 80/80 and 80/80 |
| WordPress 6.8.12 + PHP 8.3, with and without mbstring | same as above | 80/80 and 80/80 |
| WordPress 6.0.11 + PHP 8.3, with and without mbstring | same as above | 80/80 and 80/80 |

The WordPress suite includes M0–M7: no `mb_*` calls; key creation and revocation; activity log; restore point; OAuth client registration; module tree labels; diagnostics; end-to-end tool calls with multibyte text.

Other checks:

- **Multisite:** 13/13.
- **DNS rebinding:** cURL and streams pass, and the proxy refusal passes.
- **Old no-mbstring test** (`disable_functions`): pass.
- **Admin screens without mbstring:** all 5 settings tabs render, including the self-test results, with no warnings.
- **Zip upgrade 1.4.4 → 1.4.5 via WP-CLI without mbstring:** keys kept, the old key authenticates, and an MCP `site_info` call over HTTP succeeds.
- **`php -l`:** 49 files on PHP 7.4, 8.0, 8.1, 8.2 and 8.4.
- **PHPCompatibilityWP** (testVersion 7.4 to 8.4): clean.
- **PHPCS:** 0 errors, 9 warnings (the same as 1.4.4).
- **Plugin Check 2.2.0** on the release build: no errors in default, experimental, low-severity and runtime modes.
- **Debug log:** no lines from plugin code. The PHP 8.3 deprecations come from WordPress 6.0 core.
- **PHPStan:** informational only, 22 findings as in 1.4.4, no real defects. The one new finding is `false === substr()`, which is intentional for PHP 7.4.
- **Not executed:** PHPUnit (standalone scripts are used instead), and tests with Divi 5 installed.

An environment note: the first run of the full test runner reported the Docker matrix as FAIL because the Docker daemon wasn't running after a container restart. After the daemon was started, the matrix was rerun and passed. Those FAIL lines were not code failures.

## Remaining risks

- The activity log's "(N chars)" suffix still reports bytes, as before. It is unchanged to keep the existing behaviour.
- The activity log's 600-character limit can cut its JSON summary mid-structure, as before. The summary is display-only.
- With mbstring present, results equal `mb_substr()` on valid UTF-8. On invalid UTF-8 they intentionally differ: invalid bytes are dropped, not kept or replaced.
- Divi 5 itself was not installed in the test sites. The manual checks on EA Care from the 1.4.4 report still apply.
