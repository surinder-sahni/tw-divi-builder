# Release Report — Tech Webers MCP Builder for Divi 5, version 1.4.3

| | |
|---|---|
| Previous version | 1.4.2 (commit `accc20e`, PR #5) |
| This version | 1.4.3 |
| Date | 2026-11-12 |
| Release zip | `tw-divi-builder-1.4.3.zip` (80 files; tests, dev config and reports excluded). `tw-divi-builder-1.4.2.zip` is unchanged. |

Every result below was produced by a command that actually ran in this session. Anything not run is in section 6.

**Release decision: READY AFTER MANUAL TESTING** (section 7).

---

## 1. Changes in 1.4.3

### Priority 1 — WordPress.org compliance
| Item | Before | After |
|---|---|---|
| Plugin header Description | 230 characters | 129 characters |
| readme.txt size | 17,337 bytes | 7,720 bytes |
| Changelog | all history in readme.txt | current release in readme.txt; full history in `CHANGELOG.md` (allowed by Plugin Check) |
| Readme short description | 104 characters | unchanged (≤ 150) |
| Version / Stable tag | 1.4.2 / 1.4.2 | 1.4.3 / 1.4.3 (header, `TWDB_VERSION`, Stable tag) |
| Upgrade Notice | none | added for 1.4.3 (explains both behaviour changes) |
| Licensing notices | `NOTICE.txt` carried an outdated v1.2.0 change list | `NOTICE.txt` rewritten (copyright, GPL-2.0-or-later, pointers); `THIRD-PARTY-NOTICES.txt` + `reference/LICENSE-reference-docs.txt` reviewed and accurate (MIT notice kept as the licence requires) |

### Priority 2 — No AI-inserted executable code (enforced on the server)
New `includes/class-twdb-code-policy.php`, called from every save path:

| Save path | Enforcement |
|---|---|
| `create_page`, `update_page` (replace / append / prepend / find-replace) | `TWDB_Code_Policy::clean_markup()` in `prepare_content()` |
| `edit_page_modules` | `clean_markup()` on the edited page before validation |
| `save_library_layout` (create and update) | `clean_markup()` |
| `create_or_update_template` (header / body / footer layouts) | `clean_markup()` |
| `upsert_preset` (attrs, styleAttrs) | `clean_value()` |
| `set_global_variables` (gradient strings) | `clean_string()`; links/images already `esc_url_raw()`, other strings `sanitize_text_field()` |
| `set_custom_css`, `set_page_custom_css` | `assert_css()` refuses `expression()`, `behavior:url()`, `-moz-binding`, `javascript:`/`vbscript:` URLs |
| `upload_media_from_url` | unchanged: only image/audio/video/document types (no HTML, JS, SVG, XML) |
| Menus, SEO | unchanged: `esc_url_raw()` / `sanitize_text_field()` |

What is removed from new or changed values: `<script>`, `<iframe>`, `<object>`, `<embed>`, `<applet>`, `<frame>`, `<base>`, `<meta>`, `<link>`, `foreignObject`, every `on*` event-handler attribute, `javascript:`/`vbscript:`/`livescript:` URLs and non-raster `data:` URLs (including entity- and whitespace-obfuscated forms), Divi custom attributes named `on*`/`srcdoc`/`formaction`, and script-like CSS. Uses WordPress's `post` allow-list plus static SVG shapes and `<style>`.

What is preserved:
- **Compliant design work:** layouts, native modules, text and HTML formatting, images, design settings, global colours and variables, presets, responsive settings, CSS, static SVG graphics, and Theme Builder layouts without scripts.
- **Existing human-made content**, including Code modules with scripts. Any value already stored for that page or layout and sent back byte-for-byte unchanged is kept. The AI can still edit other parts of such pages, and reading them is unaffected. A *changed* value is fully sanitised, so the AI cannot extend existing code.

The 1.4.2 opt-in setting ("Allow the AI to add scripts and embeds") is **removed**: no setting, UI or filter can switch the policy off, and the upgrade routine deletes the stored value. The AI is told about the policy in the MCP `initialize` instructions and `site_info`, and every tool result lists what was removed (`warnings`). The plugin has no `eval`, dynamic `include` or other way to execute client-supplied PHP.

### Priority 3 — API keys
- "Keys inside the connector address" defaults to **off** on new installations. Existing sites keep their stored value; the upgrade routine sets it on only where it was implicitly on before.
- Red warnings on the Access settings screen and on the connection screen explain that URL credentials can appear in web-server, CDN and proxy logs, browser history and config files, and recommend OAuth or the Authorization header. Every guide that uses a key in the address now says the option must be turned on.
- Individual revocation is unchanged. Revoked keys are refused in the address and in the header (test K1).

### Priority 4 — SSRF transport security (`TWDB_Security::safe_get()`)
- **cURL:** pinned with `CURLOPT_RESOLVE`; environment proxies disabled for these requests (`CURLOPT_PROXY ''`).
- **Streams (fsockopen), plain HTTP:** socket address rewritten to the validated IP via `requests-fsockopen.remote_socket`.
- **Streams, HTTPS:** cannot be pinned without breaking TLS name checks, so it is **refused** (`twdb_unpinnable`).
- **HTTP proxy configured in wp-config.php:** refused by default (the proxy resolves names itself); site owners whose proxy blocks internal destinations can opt in with the `twdb_allow_proxied_fetch` filter.
- **Transport that ran without applying the pin** (e.g. a custom transport): the response is discarded (`twdb_unpinned`). Short-circuited requests (`pre_http_request`) are not affected.

### Priority 5 — Development test suite
`tests/run-dev-tests.sh` runs everything below and reports PASS / FAIL / SKIPPED. Suites: `tests/security/run-security-tests.php` (63 tests), `tests/dev/ssrf-transport-test.php` (real DNS-rebinding test, needs root), `tests/dev/multisite-test.php`, `tests/dev/no-mbstring-test.php`. Excluded from the release zip.

## 2. Files modified (1.4.2 → 1.4.3)

New: `includes/class-twdb-code-policy.php`, `CHANGELOG.md`, `SECURITY.md`, `tests/run-dev-tests.sh`, `tests/dev/ssrf-transport-test.php`, `tests/dev/multisite-test.php`, `tests/dev/no-mbstring-test.php`, `RELEASE-REPORT-1.4.3.md`.

Modified: `tw-divi-builder.php`, `readme.txt`, `README.md`, `NOTICE.txt`, `.distignore`, `admin/settings-page.php`, `includes/class-twdb-{auth,mcp-server,plugin,security,settings,tools}.php`, `includes/tools/class-twdb-tools-{css,design,library,modules,pages,site,theme-builder}.php`, `reference/TW-TOOLS-GUIDE.md`, `tests/security/run-security-tests.php`.

## 3. Compliance report

| Check | Result |
|---|---|
| Plugin Check 2.2.0 on the release files (default) | **No errors found** |
| Plugin Check, `--include-experimental` | **No errors found** |
| Plugin Check with runtime checks (performance, general, plugin_repo, security) | **No errors found** |
| PHPCS (WordPress-Extra + PHPCompatibilityWP 7.4+) | **0 errors**, 9 warnings (reserved-keyword parameter names; one unused parameter required by a filter signature) |
| Header Description < 140 | 129 |
| readme.txt < 10 KB | 7,720 bytes |
| Short description ≤ 150 | 104 |
| Version consistency | 1.4.3 everywhere |
| Root Markdown files | README.md, CHANGELOG.md, SECURITY.md: all on Plugin Check's allowed list |
| Arbitrary code insertion | Not offered: enforced in every save path (section 1) |
| External requests / telemetry | None on the plugin's own initiative; documented in the readme FAQ |

## 4. Security report (changes in this release)

| Area | Status |
|---|---|
| AI executable-code insertion | Blocked server-side in every save path; tested P1–P4 |
| Keys in URLs | Off by default for new installs; warned; tested K1 |
| Key revocation | Immediate, address and header (K1, 3a, 3b) |
| SSRF + DNS rebinding | Pinned on cURL and streams; HTTPS-without-cURL and proxies refused; unpinned responses discarded; tested on both transports (section 5) |
| Earlier controls (OAuth, permissions, CSRF, uploads, limits, multisite) | Unchanged and re-tested |

## 5. Test results (all executed)

| Suite | Result |
|---|---|
| Security suite, PHP 8.3.6 (native) | **63 / 63** |
| Security suite in Docker: PHP 7.4.33, 8.0.30, 8.1.34, 8.2.35, 8.4.27 | **63 / 63 on each**; no plugin warnings, notices or deprecations (`WP_DEBUG_LOG`, `error_reporting=-1`) |
| DNS rebinding, cURL transport (PHP 8.3, 7.4, 8.4) | **10 / 10 each**: the control without pinning reached the internal server (proving the test works); `safe_get()` never did; private, loopback, IPv6 loopback, link-local metadata and CGNAT refused; unpinned response discarded; HTTPS ran pinned |
| DNS rebinding, streams transport (PHP 8.3, 7.4, 8.4) | **10 / 10 each**: as above; HTTPS refused as unpinnable |
| HTTP proxy configured | **1 / 1**: refused (`twdb_unpinnable`) |
| Multisite (network activation, 2 sites) | **13 / 13** |
| No mbstring (functions disabled) | **all 7 checks pass** |
| PHP syntax (`php -l`, all files) | pass |
| WP-CLI lifecycle on the release build | deactivate keeps data; fresh activate = 1.4.3, keys-in-URL off, no scripts option; `wp plugin uninstall` removes data and files |
| Plugin Check / PHPCS | section 3 |

Test highlights: P1 (scripts, iframes, `onerror`, `javascript:` links, `onclick` custom attributes and `data:text/html` all removed for an administrator acting user; modules intact; AI told), P2 (a human Code module with scripts survives edit_page_modules, find/replace and a full read-modify-write; a changed code value is sanitised), P3 (SVG, `<style>`, prose such as "JavaScript: the basics", colour tokens saved byte for byte), P4 (CSS attacks refused; policy present in every save path), K1 (keys in the URL refused by default, work after opt-in, revoked keys refused), N7 (upgrade keeps keys-in-URL for existing sites, removes the 1.4.2 opt-in).

Corrections made during testing (reported honestly):
- **First run, P2 failed:** my fixture inserted the page without `wp_slash()`, breaking its JSON. The fixture was fixed; the plugin was not at fault.
- **P3 exposed a real false positive** in the CSS check (prose "…: … regular expression (" matched). The check now requires CSS syntax (`property: expression(`).
- **The first HTTPS transport check had a wrong expectation.** The request had actually been pinned and completed, so the test was corrected.
- **One PHP-matrix attempt printed stale 1.4.2 results** because Docker had stopped. Those numbers were discarded; the helper now deletes old results before each run, and the matrix was re-run for real.

## 6. Remaining risks and untested items

1. **Not yet run on real Divi 5 with 1.4.3:** the code policy relies on standard block parsing and is verified locally and against markup shapes taken from EA Care, but not on a live Divi site. Install the 1.4.3 zip on EA Care and repeat the Divi checks (I can do this over the MCP connection).
2. **Divi modules whose output depends on a URL field** that legitimately holds a non-image `data:` URL would lose that value (none known).
3. **A heading or other plain value that is exactly a no-space `javascript:…` string** in a non-URL field is emptied (intended).
4. **Reference topic `custom-modules`** teaches developers to write Divi module code (PHP/JS) outside the plugin; the plugin cannot install it, but a reviewer may question it. Kept at the owner's request.
5. **HTTPS media import on servers without cURL now fails** (by design); almost all hosts have cURL.
6. **Sites using a wp-config HTTP proxy** must opt in (`twdb_allow_proxied_fetch`) for media import and client-metadata fetches.
7. **Existing sites that relied on the 1.4.2 opt-in lose AI script insertion** after upgrading. This is intentional for WordPress.org compliance.
8. Not tested: real AI clients over public HTTPS with 1.4.3; MySQL locally (SQLite used; EA Care uses MySQL); WordPress 6.0–6.7 at runtime.
9. Slug `tw-divi-builder` contains the "Divi" trademark (not at the start); WordPress.org reviewers decide.
10. `twdb-tabs.js` still loads site-wide while "Helper CSS and JS" is on (switchable).

## 7. Release decision

**READY AFTER MANUAL TESTING**

- All automated checks pass:
  - 63/63 security tests on six PHP versions;
  - 40/40 DNS-rebinding checks on both transports;
  - 13/13 multisite checks;
  - Plugin Check with no errors;
  - PHPCS with no errors.
- No known critical issue is open.
- Manual testing is still needed because the main change, the server-side code policy, alters how content is saved. It must be confirmed on a real Divi 5 site (EA Care) with real pages, including one with an existing human-made Code module, before submission.

WordPress.org approval cannot be guaranteed.
