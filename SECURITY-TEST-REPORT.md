# Security Test Report — Tech Webers Divi 5 MCP Builder 1.4.1

## 1. Environment (all tests were actually executed)

| | |
|---|---|
| WordPress | 6.8.12 (from the `johnpbloch/wordpress-core` mirror; wordpress.org downloads were blocked by the sandbox network) |
| Database | SQLite via the official `sqlite-database-integration` drop-in v2.1.16 (no MySQL available) |
| PHP | 8.3.6 CLI; HTTP tests through PHP's built-in web server on `localhost:8899` |
| Divi | **Not installed** (proprietary). Divi-only tools were not exercised; a stand-in `et_header_layout` post type was registered to test the Theme Builder capability rule. |
| Network | No outbound internet. Outbound HTTP in tests is mocked with `pre_http_request`; SSRF checks use literal IPs or names that resolve locally. |
| Test suite | `tests/security/run-security-tests.php` (50 tests, self-contained, no PHPUnit) |
| Date | 2026-11-11 |

Run it against a **disposable** install only — it creates users, pages, keys and connections and changes settings:

```bash
TWDB_WP_LOAD=/path/to/wp-load.php TWDB_BASE_URL=http://localhost:8899 php tests/security/run-security-tests.php
```

`TWDB_BASE_URL` enables the five browser-level tests (OAuth consent screen, cookie CSRF); without it they are reported as SKIP.

## 2. Summary

| Code under test | Passed | Failed | Skipped |
|---|---|---|---|
| **1.4.1 (fixed)** | **50** | **0** | 0 |
| 1.4.0 (original, commit `f7b2a3f`) — baseline | 35 | 15 | 0 |

The same suite was run against the original code to show that the tests detect the problems they are meant to detect. The 15 baseline failures correspond to the confirmed findings in `SECURITY-AUDIT.md`.

Honest notes on how the results were reached:
- The first run on the fixed code had **3 failures that were mistakes in the test harness**, not in the plugin: test 2b left the administrator logged in in-process from a previous call (the cookie path then answered); test 20a used `get_post_status()`, which reports unattached media as "publish" by design; test X1 read a value from the in-process cache after the database row was deleted. The tests were corrected (not the plugin) and re-run.
- After the baseline run against the original code, test 16a failed once on the fixed code because the **original** code had left `page.html` (attachment #52) in the shared test database. The leftover was deleted and the test now counts only attachments it creates itself.
- After `phpcbf` formatting and the final small changes, the full suite was re-run: 50/50.

## 3. Results by requested scenario

"Baseline" = result on the original 1.4.0 code. Expected results are what a secure implementation must do.

| # | Requested scenario | Test(s) | Expected | Actual (1.4.1) | Baseline |
|---|---|---|---|---|---|
| 1 | Unauthenticated REST API requests | 1a, 1b, 1c | 401 with OAuth `WWW-Authenticate`; REST mirror 401; non-POST 405; nothing executed | As expected | PASS |
| 2 | Invalid API keys | 2a, 2b, 2c | 401 (header), 403 (path); `?tw_key` ignored unless enabled; keys random, HMAC-stored, never echoed or logged | As expected | PASS |
| 3 | Revoked API keys | 3a, 3b, 3c, 3d | Revoked key 401 immediately; key use cannot restore a revoked key; 30 failures → 429 per IP; deleted acting user → 403 (not admin) | As expected | 3d **FAIL** (acted as admin) |
| 4 | Expired access tokens | 4a, 4b | 401 `invalid_token`; token dead when approver loses admin | As expected | PASS |
| 5 | Invalid OAuth state | 5a | `state` is opaque to the server: returned byte-for-byte for the client to verify (RFC 6749 §10.12) | As expected | PASS |
| 6 | Missing PKCE verifier | 6a, 6b, 6c | Authorize without challenge or with `plain` → `invalid_request`; token without/with wrong verifier → `invalid_grant`; code burned on failure; code single-use, client-bound, expiring, redirect-bound | As expected | PASS |
| 7 | Invalid redirect URI | 7a, 7b | Registration refuses http (non-loopback), `javascript:`, userinfo, fragments, protocol-relative, `data:`; authorize with unregistered URI shows an error page, never redirects; no prefix/path-traversal match | As expected | PASS |
| 8 | Refresh token reuse | 8a, 8b, 8c, 8d, 8e | Rotation; replay after grace ends the connection; replay within 10 s refused without ending it; RFC 7009 revocation; rate limits on token failures/registration; tokens hashed; metadata S256-only | As expected | 8a **FAIL** (no reuse detection), 8d **FAIL** (no rate limit) |
| 9 | Unauthorized MCP tool execution | 9a, 9b, 9c, 9d | Read-only mode hides/blocks writes; disabled groups and unknown tools refused; notifications never execute; schema enforced | As expected | PASS |
| 10 | Subscriber attempting admin operations | 10a, 10b | Subscriber session or acting user → 403; admin-post handlers die 403 for non-admins | As expected | PASS |
| 11 | Editor attempting unauthorized modifications | 11a, 11b | Editor acting user cannot set CSS, front page, menus, or Theme Builder header; restore cannot publish without publish rights | As expected | 11a **FAIL** (header changed), 11b **FAIL** (published) |
| 12 | Cross-user object access | 12a, 12b | Other writer's drafts / admin's private page cannot be read, edited, trashed, used as parent, listed or seen in backups | As expected | 12a **FAIL** (unreadable parent accepted) |
| 13 | XSS payload handling | 13a, 13b | CSS that escapes `<style>` refused/neutralised (incl. nested fragments); modern CSS still accepted; kses filters script/handlers for users without `unfiltered_html`; `javascript:` menu URL refused | As expected | PASS |
| 14 | SQL injection payloads | 14a | Payloads in `search`/`slug` treated as data; no extra rows; tables intact | As expected | PASS |
| 15 | SSRF attempts | 15a, 15b, 15c | 18 internal/odd targets refused (loopback, `localhost`, `169.254.169.254`, RFC 1918, CGNAT, `0.0.0.0`, `[::1]`, `[::ffff:127.0.0.1]`, ULA, link-local v6, decimal and hex IP forms, `ftp:`, `file:`, userinfo, port 22); redirect to metadata never requested; redirect chains capped; CIMD internal/redirect refused | As expected | 15a/15b **FAIL** (helper did not exist); 15c PASS |
| 16 | Malicious file uploads | 16a, 16b | `.php`, `.html`, `.svg`, `.js`, PHP disguised as `.jpg`, `x.php.jpg`, `.htaccess` refused even for an administrator; real PNG imported with sanitized alt; oversized refused while downloading | As expected | 16a **FAIL** (`page.html` stored), 16b **FAIL** (size checked only after full download) |
| 17 | Oversized requests | 17a | Body > cap → 413 (MCP and REST mirror); batch of 26 → 413; batch of 5 → 5 responses | As expected | **FAIL** (accepted) |
| 18 | Malformed JSON | 18a, 18b | Parse error −32700 / invalid request −32600; REST mirror 400 and tool not run; nesting depth limited; internal errors generic | As expected | **FAIL** (tool ran; exception text leaked) |
| 19 | CSRF attempts | 19a, 19b, 19c | Six settings handlers + OAuth revoke die 403 with a forged nonce; forged consent POST → 403, no code; logged-in cookie without REST nonce → 401; non-admin cannot approve | As expected | PASS |
| 20 | Unauthorized media deletion | 20a, 12b | No tool can delete media; attachments not reachable through page tools; trashing another user's page refused | As expected | PASS |
| — | Uninstall cleanup | X1 | Options, keys, connections, transients, lock rows, backups removed | As expected | **FAIL** (10 rows left) |
| — | Lock primitive | X2 | Exclusive, released | As expected | n/a (new) |

## 4. Other checks executed

| Check | Result |
|---|---|
| `php -l` on every PHP file | No syntax errors |
| PHPCompatibilityWP, `testVersion 7.4-` | No issues |
| WordPress-Extra + security sniffs (`phpcs.xml.dist`) | 0 errors, 12 warnings (style), 0 security-category findings after annotating verified false positives |
| Plugin's built-in Self-test (Settings > Self-test logic, run in-process) | All checks ok (Divi checks skipped: Divi not installed) |
| Admin settings page, all 5 tabs rendered | Render without PHP notices; credit link present |
| End-to-end tool workflow via MCP with a connector key: `create_page`, `update_page` (find/replace), `get_page_tree`, `list_backups`, `restore_backup`, `set_page_custom_css`, `set_custom_css`, `create_or_update_menu`, `get_divi_reference`, `render_page` (content), `site_info`, `trash_page` | All succeeded |
| `debug.log` during the workflow | Empty (no warnings or notices) |
| WordPress core `wp_http_validate_url()` source in 6.0.11, 6.7.4, 6.8.0, 6.8.3, 6.9.0 | No `169.254.0.0/16` rule (supports finding V-01); present in 6.8.12 |

## 5. Tests requiring manual verification

These could not be executed in this environment and are **not** claimed as passing:

| Item | Why not run | Suggested manual test |
|---|---|---|
| Real Divi 5 site | Divi is proprietary, not installable here | Run the Self-test tab and a full page build (create → edit modules → presets → Theme Builder template) on a staging site with Divi 5. |
| Real MCP clients (claude.ai, Claude Code, ChatGPT, Codex, Gemini CLI) over public HTTPS | No public HTTPS endpoint | Connect each client via OAuth and via a key on staging; confirm sign-in, token refresh after 1 h, and revoke from "Connected people". |
| Client ID metadata documents from real vendors | No internet | Connect claude.ai with OAuth; confirm the consent screen shows the vendor host. |
| DNS-rebinding defence (`CURLOPT_RESOLVE` pin) | Needs a rebinding DNS server | Point a test domain at a rebinding service and import from it; the request must go to the first (public) answer or be refused. |
| True concurrency (code double-redemption, lost updates) | Needs parallel requests against MySQL | Fire 20 parallel token requests with the same code; exactly one must succeed. Revoke a key while hammering it; it must stay revoked. |
| Multisite Super-Admin delegation | No multisite install | On a network, as a site admin, try to select a Super Admin as acting user and to approve OAuth; both must be refused. |
| SSRF on an affected core version (≤ 6.9.0) with the **original** code | Test install had a patched core | Optional: confirm that 1.4.0 on WordPress 6.8.0 imports from `http://169.254.169.254/` and that 1.4.1 refuses. |
| MySQL / MariaDB | Not available; tests used SQLite | Run the suite on a MySQL staging copy (the lock uses `INSERT IGNORE`, standard MySQL). |
| PHP 7.4 runtime | Only PHP 8.3 available | Static PHPCompatibility check passed; run the suite once on PHP 7.4. |
| Rate limits behind a reverse proxy | Needs proxy setup | Confirm `REMOTE_ADDR` is the real client IP on the host; otherwise all clients share one counter. |

No test was run against a production website.
