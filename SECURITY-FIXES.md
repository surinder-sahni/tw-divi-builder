# Security Fixes — version 1.4.1

Fixes for the findings in `SECURITY-AUDIT.md` (audited version 1.4.0, commit `f7b2a3f`). Every fix is covered by an automated test in `tests/security/run-security-tests.php` (see `SECURITY-TEST-REPORT.md`), except where noted.

The plugin architecture, all MCP tools, OAuth support and Divi content handling are unchanged. No new dependencies were added.

---

## 1. New shared helper — `includes/class-twdb-security.php` (new file)

`TWDB_Security` provides:

| Function | Purpose |
|---|---|
| `is_public_ip()` | Rejects loopback, RFC 1918, link-local (incl. `169.254.169.254`), CGNAT `100.64/10`, documentation/benchmark/multicast/reserved IPv4 ranges, and IPv6 `::1`, `::`, ULA `fc00::/7`, link-local `fe80::/10`, site-local, multicast, Teredo, documentation; judges IPv4-mapped (`::ffff:0:0/96`), NAT64 (`64:ff9b::/96`) and 6to4 (`2002::/16`) by the embedded IPv4 address. |
| `check_url()` | http/https only (https-only on request), no userinfo, port allow-list (80, 443, 8080, 8443; filter `twdb_allowed_fetch_ports`), rejects `localhost`/`*.localhost`, resolves **all A and AAAA records** and requires every one to be public. Returns the address to pin. |
| `safe_get()` | `wp_safe_remote_get()` with `redirection => 0`; follows up to N redirects itself, re-validating each new destination **before** requesting it; pins the connection to the validated IP with `CURLOPT_RESOLVE` (DNS-rebinding defence). |
| `download()` | `safe_get()` streamed to a temp file with `limit_response_size`, rejects non-200 and anything over the cap. |
| `rate_ok()` | Fixed-window per-IP counter in a transient (uses the object cache when present; one write per counted event). All limits filterable with `twdb_rate_limit` (return 0 to disable a bucket). |
| `lock()` / `unlock()` | Atomic named lock using `INSERT IGNORE` on a dedicated options row (prepared statement), with stale-lock recovery after 30 s. |
| `fresh_option()` | Re-reads an option bypassing the request cache (used under the lock). |

Loaded from `includes/class-twdb-plugin.php`.

---

## 2. Fixes by finding

### V-01 SSRF in media import — `includes/tools/class-twdb-tools-media.php`
- `wp_http_validate_url()` + `download_url()` replaced by `TWDB_Security::check_url()` (up-front, clear error) and `TWDB_Security::download()` (validated, redirect-checked, pinned, size-capped).
- `attach_to` must be an existing non-attachment post the acting user can edit.
- **Compatibility:** URLs on private networks, `localhost`, or non-standard ports are now refused even if the site's own core version would have allowed them. Intranet image hosts must be made public or the files uploaded by hand.

### V-02 Active content uploads — `includes/tools/class-twdb-tools-media.php`
- During the import, `upload_mimes` is narrowed (`restrict_mimes()`) to image/*, audio/*, video/*, PDF, plain text, CSV and Office/OpenDocument types; anything matching `svg|xml|html|javascript|x-shockwave|x-php` is removed even if another plugin allowed it. WordPress still verifies file contents against the extension.
- New filter `twdb_import_mimes` lets a site owner extend the list deliberately.
- **Compatibility:** HTML, JS, SVG and XML can no longer be imported through the AI tool (they can still be uploaded by an administrator in WP Admin).

### V-03 Unbounded download — `includes/tools/class-twdb-tools-media.php`
- Size cap (`twdb_max_upload_bytes`, default 25 MB) is enforced while streaming.
- Imports are limited to 100 per hour per client IP (filter `twdb_rate_limit`, bucket `media_import`).

### V-04 `restore_backup` publish bypass — `includes/tools/class-twdb-tools-pages.php`
- The restored status goes through `check_status_cap()`; Theme Builder type check applied too. The check runs **before** the pre-restore backup and the untrash, so a refused restore changes nothing.

### V-05 Theme Builder layouts — `includes/tools/class-twdb-tools-pages.php`
- New `check_type_cap()`: writing to `et_header_layout`, `et_body_layout`, `et_footer_layout`, `et_template`, `et_theme_builder` requires `edit_theme_options`. Applied in `load( $id, true )` (so `update_page`, `trash_page`, `set_page_custom_css`, `edit_page_modules`, `set_seo`, `clear_divi_cache` for one post) and in `create_page` and `restore_backup`.
- **Compatibility:** an Editor acting user can no longer change header/footer/body layouts through page tools — the same rule the Theme Builder tool already had. Administrators are unaffected.

### V-06 Acting-user fallback — `includes/class-twdb-settings.php`
- `acting_user_id()` returns 0 (endpoint answers 403 "No acting user") when the configured user no longer exists. The first-administrator fallback remains only when no acting user was ever configured (e.g. activation from WP-CLI), as before.
- **Compatibility:** if the chosen user is deleted, an administrator must pick a new "AI acts as user" in Settings.

### V-07 Refresh-token reuse — `includes/class-twdb-oauth.php`
- On rotation the grant keeps `prev_refresh_hash` and `rotated`. If an already-rotated refresh token is presented:
  - within 10 s (`REUSE_GRACE`, a client retrying a lost response) → `invalid_grant`, connection kept;
  - later → the whole grant is revoked and an `oauth.refresh_reuse` entry is written to History.
- PKCE `code_verifier` must now match the RFC 7636 grammar (43–128 unreserved characters).
- **Compatibility:** a client that keeps using an old refresh token after it was rotated is disconnected and must sign in again (RFC 9700 behaviour).

### P-01 Lost updates / code double-redemption — `includes/class-twdb-oauth.php`, `includes/class-twdb-keys.php`
- Every OAuth store write (registration, code creation, token exchange, refresh, revocation, `last_used`, admin revoke) runs under `TWDB_Security::lock( 'oauth_store' )` and re-reads the store inside the lock. The authorization code is deleted and saved **before** any other check. Token work runs in `try/finally` so the lock is always released. If the lock cannot be taken within 5 s the endpoint answers 503 `temporarily_unavailable` with `Retry-After`.
- Connector-key `last_used` moved to its own option `twdb_keys_used`; request handling never writes the key list. `revoke()` re-reads the key list fresh.
- `match()` compares against every key without early exit.

### P-02 Multisite delegation — `includes/class-twdb-settings.php`, `includes/class-twdb-oauth.php`
- New `TWDB_Settings::may_delegate( $approver, $acting )`: on multisite a non-Super-Admin cannot select a Super Admin as acting user, cannot approve a connection that acts as one, and existing grants stop working if this becomes true (checked at token exchange, refresh and on every request). **Not runtime-tested** (no multisite install).

### V-08 Error disclosure — `includes/class-twdb-tools.php`
- Unexpected exceptions return a generic `internal_error` message; the detail is written to the PHP error log only when `WP_DEBUG` and `WP_DEBUG_LOG` are on. Tool errors that the tools raise on purpose (`TWDB_Tool_Error`) keep their helpful messages.

### V-09 / V-10 Request limits and malformed JSON — `includes/class-twdb-mcp-server.php`
- Body cap 8 MB (filter `twdb_max_request_bytes`), checked from `Content-Length` and the actual body → HTTP 413.
- Batch cap 25 messages (filter `twdb_max_batch`) → HTTP 413.
- `json_decode` depth limited to 64.
- REST mirror (`POST /tools/{name}`): a non-empty body that is not valid JSON → HTTP 400; the tool is not executed. An empty body still means `{}`.
- **Compatibility:** single page markups larger than 8 MB need the filter raised.

### V-11 Consent ordering and CIMD fetch — `includes/class-twdb-oauth.php`
- The authorize step checks `manage_options`, the acting user and `may_delegate()` **before** looking up the client, so only administrators can trigger a metadata-document fetch.
- The fetch uses `TWDB_Security::safe_get()` (https only, no redirects, private/link-local refused, pinned, 16 KB cap) and is limited to 30 lookups per hour per IP.

### V-12 OAuth rate limits — `includes/class-twdb-oauth.php`
- Registration: 20 per hour per IP (HTTP 429). Each client may register at most 10 redirect URIs.
- Token endpoint: after 30 failed token requests in 15 minutes from one IP, further requests get 429 with `Retry-After`. Successful requests are not counted.

### V-13 Parent validation — `includes/tools/class-twdb-tools-pages.php`
- New `check_parent()`: parent must exist, be the same post type, be readable by the acting user, not be the page itself and not be one of its descendants. Used by `create_page` and `update_page`.

### V-14 Backup listing — `includes/tools/class-twdb-tools-pages.php`
- `list_backups` returns post restore points only for posts the acting user can read, and design-system/CSS restore points only to users with `edit_theme_options`.

### V-15 Uninstall — `uninstall.php`
- Also removes `twdb_keys_used`, all `_transient_twdb_*` / `_transient_timeout_twdb_*` rows, `twdb_lock_*` rows and `_twdb_source_url` post meta; runs on every site of a multisite network. Imported media files are kept (they may be in use on pages).

### Hardening items
| Item | File | Change |
|---|---|---|
| I-06 | `includes/tools/class-twdb-tools-site.php` | `site_info` lists active plugins only to users with `activate_plugins`; PHP version only to `manage_options`. |
| I-07 | `includes/class-twdb-divi.php` | Serialized Divi option strings are decoded with `unserialize( …, array( 'allowed_classes' => false ) )` instead of `maybe_unserialize()`. |
| I-08 | `includes/class-twdb-frontend.php` | `safe_css()` removes `</style`, `<style`, `<script`, `</script` repeatedly until stable. Valid modern CSS such as `@media (width < 600px)` is still accepted (tested). |

---

## 3. Code quality and standards

- `phpcs.xml.dist` added (WordPress-Extra + PHPCompatibilityWP 7.4+, prefixes, text domain). Result: **0 errors**, 12 warnings (style only, listed in `WORDPRESS-ORG-READINESS.md`); no security-category findings.
- 137 whitespace/alignment violations fixed automatically with `phpcbf` (formatting only; tests re-run afterwards, all passing).
- `class-twdb-settings.php`: the 15 false-positive "nonce missing" warnings are annotated — every handler calls `guard()` → `check_admin_referer()` first.
- Two missing translator comments added; three clarity issues fixed without behaviour change (loop `count()`, short ternary, operator precedence parentheses in `restore_backup`).
- `.distignore` added so tests, `phpcs.xml.dist` and these reports are left out of a release zip.

---

## 4. Branding and licence files (owner request)

| Change | Files |
|---|---|
| Plugin author set to **Deepak Juneja**, Author/Plugin URI `https://www.techwebers.com/` | `tw-divi-builder.php` |
| Credit line "Developed by Deepak Juneja, www.techwebers.com" | `admin/settings-page.php` (footer of every tab), `readme.txt`, `README.md`, `NOTICE.txt`, OAuth class header, `get_divi_reference` tool output |
| Upstream product names and website removed from UI text, tool descriptions/output, code comments, readme files and reference documents (front-matter `author:` lines, footers, a git-remote setup section, a live-site example) | `admin/settings-page.php`, `includes/class-twdb-oauth.php`, `includes/tools/class-twdb-tools-reference.php`, `includes/class-twdb-divi.php`, `includes/class-twdb-markup.php`, `readme.txt`, `README.md`, `NOTICE.txt`, `reference/*.md` |
| Removed (not served by any tool topic) | `NOTICE-wiplink.txt`, `reference/NOTICE.txt`, `reference/README-divi5-skill.md` |
| Renamed, content kept verbatim | `reference/LICENSE-divi5-skill.txt` → `reference/LICENSE-reference-docs.txt` |
| New consolidated notice | `THIRD-PARTY-NOTICES.txt` |

**Why one notice remains:** the MIT licence of the bundled reference documents requires its copyright and permission notice to be included in all copies, so it is kept in `reference/LICENSE-reference-docs.txt` (listed in `THIRD-PARTY-NOTICES.txt`). The GPL notice for the sign-in code was removed once that code was replaced by an original implementation (§5).

---

## 5. Original sign-in (OAuth) server

At the owner's request the sign-in server was rewritten from the published specifications (RFC 6749, 7009, 7591, 7636, 8414, 9728 and the OAuth client ID metadata document draft) so that the plugin no longer contains third-party OAuth code and needs no notice for it.

| File | Role |
|---|---|
| `includes/class-twdb-oauth.php` | Public interface used by the rest of the plugin; wires up routes and hooks. |
| `includes/oauth/class-twdb-oauth-discovery.php` | Metadata documents (RFC 8414 / 9728, OpenID form) and the `/.well-known/` addresses. |
| `includes/oauth/class-twdb-oauth-clients.php` | Dynamic registration, return-address rules, client metadata documents (fetched via `TWDB_Security::safe_get()`). |
| `includes/oauth/class-twdb-oauth-consent.php` | Administrator Allow / Deny page on `admin-post.php`; new design, `X-Frame-Options`, `frame-ancestors 'none'`, `Referrer-Policy: no-referrer`. |
| `includes/oauth/class-twdb-oauth-tokens.php` | Token endpoint, refresh rotation with reuse detection, revocation, bearer check. |
| `includes/oauth/class-twdb-oauth-repository.php` | Storage in three options (`twdb_oauth_clients`, `twdb_oauth_codes`, `twdb_oauth_grants`); every change in a locked transaction. |
| `includes/oauth/class-twdb-oauth-response.php` | Uncached JSON / OAuth error responses. |

All security properties of 1.4.1 are kept (PKCE S256 only, exact return-address match, single-use codes, hashed secrets, approver checks, locking, reuse detection, rate limits, SSRF-safe metadata fetch).

**Compatibility:** endpoint addresses, token prefixes (`twoa_` / `twor_`), client-ID prefix and scope are unchanged, so AI apps need no reconfiguration. Connections stored by earlier versions (option `twdb_oauth`) are converted once on the first page load after the update and keep working; pending authorization codes (valid five minutes) are not carried over. Verified by test X3 and by an end-to-end HTTP run (discovery → registration → consent → token → MCP call → refresh → revoke).

## 6. Compatibility summary

| Change | Who is affected | What to do |
|---|---|---|
| Private/internal URLs refused by `upload_media_from_url` | Sites importing from intranet hosts | Upload by hand, or make the source public. |
| HTML/JS/SVG/XML no longer importable by URL | Rare | Upload in WP Admin, or extend `twdb_import_mimes` knowingly. |
| Old refresh token replayed after rotation ends the connection | Buggy clients | Client signs in again. |
| Theme Builder layouts via page tools need `edit_theme_options` | Sites whose acting user is an Editor | Use an Administrator, or grant the capability. |
| Deleted acting user → 403 | Sites that deleted that user | Choose a new acting user. |
| >25 messages per batch, >8 MB body | Very large pages | Raise `twdb_max_batch` / `twdb_max_request_bytes`. |
| `site_info` hides plugin list / PHP version from non-admins | AI clients acting as Editors | None needed. |
| Rate limits (registration 20/h, failed tokens 30/15 min, imports 100/h, CIMD lookups 30/h per IP) | Very heavy automated use | Adjust with `twdb_rate_limit`. |

All settings, options, REST routes, tool names and schemas, and the OAuth/MCP wire format are unchanged. Existing keys and OAuth connections keep working after the update.
