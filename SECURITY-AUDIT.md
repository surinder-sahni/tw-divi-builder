# Security Audit — Tech Webers Divi 5 MCP Builder

| | |
|---|---|
| Plugin | Divi 5 MCP Builder (`tw-divi-builder`), audited version **1.4.0** |
| Audited source | commit `f7b2a3f` ("Import latest plugin source (v1.4.0) from uploaded zip") |
| Fixed version | **1.4.1** (this branch) — see `SECURITY-FIXES.md` |
| Date | 2026-11-11 |
| Method | Manual review of every PHP, JS and configuration file; WordPress Coding Standards security sniffs; PHPCompatibilityWP (7.4+); automated tests against a local WordPress 6.8.12 install (`SECURITY-TEST-REPORT.md`), run against both the unfixed and the fixed code |

All line numbers below refer to the **audited (unfixed) source**, commit `f7b2a3f`.

This audit reduces risk but cannot prove the absence of vulnerabilities. Items that need runtime conditions this audit could not reproduce (true concurrency, multisite, real Divi 5, real MCP clients over public HTTPS) are listed separately and are **not** claimed as confirmed.

---

## 1. Architecture summary

| Component | File | Notes |
|---|---|---|
| Bootstrap | `tw-divi-builder.php`, `includes/class-twdb-plugin.php` | Registers REST routes, OAuth hooks, front-end hooks, admin settings. |
| MCP server | `includes/class-twdb-mcp-server.php` | `POST /wp-json/tw-divi/v1/mcp` (+ `/mcp/<key>`), JSON-RPC 2.0. REST mirror `GET /tools`, `POST /tools/{name}`. All routes use `permission_callback => __return_true` and authenticate inside the handler (deliberate, so JSON-RPC errors and `WWW-Authenticate` can be returned). |
| Authentication | `includes/class-twdb-auth.php` | Order: key in path → OAuth access token → key in header (`Authorization: Bearer`, `X-TW-Divi-Key`, optional `?tw_key=`) → Application Password → cookie + REST nonce. Key and OAuth requests run as the configured **"AI acts as user"**. Minimum capability `edit_pages`. 30 failures / 15 min / IP lockout. |
| Connector keys | `includes/class-twdb-keys.php` | `twk_` + 40 chars (`wp_generate_password`, CSPRNG), stored as HMAC-SHA256 with `wp_salt('auth')`, `hash_equals` comparison, revocable, max 20. |
| OAuth 2.1 server | `includes/class-twdb-oauth.php` | RFC 9728 / 8414 metadata, RFC 7591 dynamic registration, client-ID metadata documents (CIMD), authorize via `admin-post.php` (admin consent + nonce), PKCE S256 only, code 5 min single-use, access 1 h, refresh 30 d rotated, RFC 7009 revocation. Tokens stored as SHA-256. Store = one option. |
| Tool dispatcher | `includes/class-twdb-tools.php` + `includes/tools/*` | Schema validation (`rest_validate_value_from_schema`), per-tool capability, group enable/disable, read-only mode, audit log for write tools. Object-level checks in `TWDB_Tools_Pages::load()` (`read_post` / `edit_post`). |
| Media import | `includes/tools/class-twdb-tools-media.php` | `upload_media_from_url`: `download_url()` + `media_handle_sideload()`. |
| Backups | `includes/class-twdb-backups.php` | Private CPT `twdb_backup`, payload in post meta (JSON). |
| Front end | `includes/class-twdb-frontend.php` | Prints plugin CSS in `<head>`; HMAC-signed 1-hour draft preview links. |
| Admin | `includes/class-twdb-settings.php`, `admin/settings-page.php` | `manage_options`; all `admin-post` handlers use `check_admin_referer`. |
| Uninstall | `uninstall.php` | Deletes options and backups. |

Trust boundary note: the MCP client is an AI agent. Besides a stolen key or token, a realistic attacker is **content the AI reads** (a web page, document or image description) that instructs it to call tools — prompt injection. Findings that "only" need authenticated tool access are therefore rated higher than they would be for a human-only admin API.

---

## 2. Confirmed vulnerabilities

Severity uses: Critical / High / Medium / Low / Informational. "Confirmed (runtime)" = reproduced by an automated test against the unfixed code. "Confirmed (code)" = deterministic from the source, not reproduced at runtime (reason given).

### V-01 — SSRF to link-local / cloud-metadata and internal IPv6 addresses through media import
- **Severity:** High (on affected WordPress versions and cloud hosting); Medium otherwise
- **Status:** Confirmed (code). Not reproduced at runtime because the test install runs WordPress 6.8.12, whose core check already blocks literal `169.254.0.0/16`.
- **Location:** `includes/tools/class-twdb-tools-media.php:87` (`wp_http_validate_url`), `:120` (`download_url`)
- **Root cause:** The only destination check was WordPress core's `wp_http_validate_url()` (and the same check inside `download_url()` → `wp_safe_remote_get()`). In the core sources checked for this audit — **6.0.11, 6.7.4, 6.8.0, 6.8.3 and 6.9.0** — that function does **not** block `169.254.0.0/16` (link-local, cloud metadata) or `100.64.0.0/10` (CGNAT); only recent patch releases (e.g. 6.8.12) do. It also resolves only IPv4 (`gethostbyname`), so a host with a public A record and an internal AAAA record passes while cURL may connect over IPv6, and it validates a DNS answer that cURL then looks up again (DNS-rebinding window). The plugin declares support for WordPress 6.0+.
- **Exploitation:** An MCP client with `upload_files` (or an AI agent manipulated by prompt injection) calls `upload_media_from_url` with `http://169.254.169.254/latest/meta-data/iam/security-credentials/<role>` and `filename: creds.txt`. The response is saved in the public Media Library (`.txt` is an allowed type), where the attacker reads it.
- **Impact:** Theft of cloud instance credentials (where IMDSv1 is enabled), access to internal-only HTTP services.
- **Remediation:** Own destination validation on every hop (all A/AAAA records, full private/reserved/link-local/CGNAT/IPv6-embedded ranges), manual redirect following with re-validation, connection pinned to the validated IP (`CURLOPT_RESOLVE`), port allow-list.

### V-02 — Active content (HTML/JS) upload through media import
- **Severity:** Medium
- **Status:** Confirmed (runtime) — the unfixed code stored `page.html` as attachment #52 (test 16a).
- **Location:** `includes/tools/class-twdb-tools-media.php:154`
- **Root cause:** Allowed types were whatever the acting user may upload. Administrators (the default acting user) have `unfiltered_html`, which keeps `htm|html` and `js` in `get_allowed_mime_types()`.
- **Exploitation:** A prompt-injected AI imports `https://attacker/x.html` containing script; the file is served from the site's own origin (`/wp-content/uploads/...`), giving stored XSS against anyone who opens it, including logged-in administrators.
- **Impact:** Stored XSS on the site origin → session riding against administrators.
- **Remediation:** Restrict imports to passive media and document types regardless of the acting user.

### V-03 — Unbounded download size in media import
- **Severity:** Low
- **Status:** Confirmed (code); the size check ran only after the full download (test 16b shows the post-download `too_large` path in the unfixed code).
- **Location:** `includes/tools/class-twdb-tools-media.php:120-125`
- **Root cause:** `download_url()` streams without `limit_response_size`; `filesize()` is checked afterwards.
- **Exploitation:** Repeated imports of multi-GB URLs.
- **Impact:** Disk exhaustion / bandwidth use on the server.
- **Remediation:** Cap while streaming; rate-limit imports.

### V-04 — `restore_backup` publishes content the acting user cannot publish
- **Severity:** Medium
- **Status:** Confirmed (runtime) — test 11b.
- **Location:** `includes/tools/class-twdb-tools-pages.php:820`
- **Root cause:** The post status from the backup payload was applied without the `publish_posts`/`publish_pages` check that `create_page`/`update_page` perform (`check_status_cap`).
- **Exploitation:** An acting user that can edit but not publish (custom role, or an Author-like role) restores a backup taken while the page was published (e.g. by an editor), publishing their unapproved draft.
- **Impact:** Bypass of the editorial publishing workflow.
- **Remediation:** Apply `check_status_cap()` to the restored status.

### V-05 — Theme Builder layouts editable without `edit_theme_options`
- **Severity:** Medium
- **Status:** Confirmed (runtime) — test 11a (with a stand-in `et_header_layout` post type).
- **Location:** `includes/tools/class-twdb-tools-pages.php:25` (allowed types include `et_header_layout`, `et_body_layout`, `et_footer_layout`), `:245` (only `edit_post` checked)
- **Root cause:** `create_or_update_template` requires `edit_theme_options`, but `update_page`, `trash_page`, `restore_backup`, `set_page_custom_css` and `edit_page_modules` reach the same site-wide layout posts with only `edit_post`.
- **Exploitation:** With an Editor as acting user, `update_page` on the global header layout rewrites the header on every page of the site.
- **Impact:** Site-wide defacement / script injection by a role that is not meant to change site-wide design.
- **Remediation:** Require `edit_theme_options` for Theme Builder post types in write paths and on create.

### V-06 — Deleted "AI acts as user" silently replaced by the first administrator
- **Severity:** Medium
- **Status:** Confirmed (runtime) — test 3d.
- **Location:** `includes/class-twdb-settings.php:65-80` (fallback at `:71`)
- **Root cause:** `acting_user_id()` fell back to the first administrator whenever the configured user did not exist.
- **Exploitation:** A site deliberately runs the AI as an Editor and hands out keys. When that editor account is deleted, every existing key and OAuth connection starts acting as an administrator.
- **Impact:** Privilege escalation of all connector keys / connections.
- **Remediation:** Fall back to an administrator only when no acting user was ever configured; otherwise refuse.

### V-07 — No OAuth refresh-token reuse detection
- **Severity:** Medium
- **Status:** Confirmed (runtime) — test 8a.
- **Location:** `includes/class-twdb-oauth.php:1024-1060` (refresh branch of `rest_token`)
- **Root cause:** Rotation replaced the hash, so a replayed old token was merely "unknown". An attacker who stole a refresh token and used it first kept the connection indefinitely while the legitimate client silently failed.
- **Impact:** Persistent access after refresh-token theft (RFC 9700 §4.14 recommends detection).
- **Remediation:** Remember the previous refresh-token hash; a replay outside a short grace window revokes the whole grant.

### V-08 — Internal error details returned to the client
- **Severity:** Low
- **Status:** Confirmed (runtime) — test 18b.
- **Location:** `includes/class-twdb-tools.php:207`
- **Root cause:** `'The tool failed: ' . $e->getMessage()` for any `Throwable`.
- **Impact:** Disclosure of file paths, SQL fragments or other internals to the API client.
- **Remediation:** Generic message to the client; details only to the debug log.

### V-09 — No request-size or batch limits on the MCP endpoint
- **Severity:** Low
- **Status:** Confirmed (runtime) — test 17a.
- **Location:** `includes/class-twdb-mcp-server.php:98` (body decode), `:109` (unbounded batch loop)
- **Root cause:** Any body size and any number of JSON-RPC messages per request; JSON depth unlimited.
- **Impact:** One authenticated request can trigger hundreds of tool executions / large memory use.
- **Remediation:** Body cap, batch cap, JSON depth limit (all filterable).

### V-10 — REST mirror executes a tool with defaults when the body is malformed
- **Severity:** Low
- **Status:** Confirmed (runtime) — test 18a.
- **Location:** `includes/class-twdb-mcp-server.php:303-305`
- **Root cause:** `json_decode()` failure → `null` → treated as `{}`.
- **Impact:** Tools with no required arguments (e.g. `clear_divi_cache` = clear all caches) run although the caller's arguments were never read.
- **Remediation:** Reject invalid JSON with 400.

### V-11 — OAuth consent fetches client metadata before checking the user's role
- **Severity:** Low
- **Status:** Confirmed (code).
- **Location:** `includes/class-twdb-oauth.php:783` (`client_record()` → CIMD fetch) runs before the `manage_options` check at `:804`
- **Root cause:** Ordering.
- **Exploitation:** Any logged-in user (e.g. a Subscriber) opens the authorize URL with `client_id=https://internal-or-arbitrary-host/...`, making the server issue HTTPS requests of their choosing (blind SSRF, limited to what `wp_safe_remote_get` allows — on affected core versions this includes link-local addresses on port 443).
- **Remediation:** Check `manage_options` first; harden the fetch as in V-01.

### V-12 — No rate limiting on OAuth registration and token endpoints
- **Severity:** Low
- **Status:** Confirmed (runtime) — test 8d.
- **Location:** `includes/class-twdb-oauth.php:669` (`rest_register`), `:963` (`rest_token`)
- **Impact:** Unauthenticated callers can flood the OAuth option with registrations (each a database write; registrations that never completed are evicted, so legitimate pending registrations can be pushed out) and hammer the token endpoint.
- **Remediation:** Per-IP limits on registrations and on failed token requests.

### V-13 — Parent page not validated in `update_page`
- **Severity:** Low
- **Status:** Confirmed (runtime) — test 12a.
- **Location:** `includes/tools/class-twdb-tools-pages.php:690` (and `:566` lacked the readability check on create)
- **Root cause:** Any integer accepted as `post_parent` (no type, existence, readability or cycle check).
- **Impact:** Pages can be attached under other users' private pages (URL / hierarchy manipulation), or into cycles.
- **Remediation:** Validate parent type, existence, `read_post`, and ancestry.

### V-14 — `list_backups` lists restore points of items the acting user cannot read
- **Severity:** Low
- **Status:** Confirmed (runtime) — test 12a.
- **Location:** `includes/tools/class-twdb-tools-pages.php:790`
- **Impact:** Disclosure of titles of private/draft posts owned by others (labels contain the title).
- **Remediation:** Filter by `read_post` (posts) or `edit_theme_options` (design-system backups).

### V-15 — Uninstall leaves transients and bookkeeping data behind
- **Severity:** Informational
- **Status:** Confirmed (runtime) — test X1 (10 rows left).
- **Location:** `uninstall.php:12`
- **Remediation:** Remove `_transient_twdb_*`, lock rows, `_twdb_source_url` meta; handle multisite.

---

## 3. Potential vulnerabilities requiring runtime testing

### P-01 — Lost updates on option-based stores (OAuth store, connector keys)
- **Locations:** `includes/class-twdb-oauth.php:106-119` (`save`), `:977` (code consumption), `:1169` (`last_used` write in `resolve_bearer`); `includes/class-twdb-keys.php:114` (`last_used` write in `match`)
- **Concern:** Read-modify-write of a whole option without a lock. Two concurrent token requests could both read an unconsumed authorization code; a `last_used` write that started before an administrator's revocation could write the revoked grant/key back.
- **Why not confirmed:** Needs precise concurrent interleaving; not reproduced. Fixed defensively (lock + re-read; `last_used` moved to a separate option).

### P-02 — Multisite: a site administrator can delegate a network Super Admin
- **Location:** `includes/class-twdb-settings.php:227`; OAuth consent `includes/class-twdb-oauth.php:804-813`
- **Concern:** A site-level administrator could select a Super Admin who is a member of the site as "AI acts as user" and approve OAuth connections, gaining the Super Admin's capabilities through the tools.
- **Why not confirmed:** No multisite install was available for testing. Fixed defensively (`TWDB_Settings::may_delegate()`).

### P-03 — DNS rebinding with a non-cURL HTTP transport
- **Concern:** The new connection pinning uses `CURLOPT_RESOLVE`; if a site runs WordPress's streams transport (cURL unavailable), the validated DNS answer cannot be pinned, leaving a small time-of-check/time-of-use window.
- **Why not confirmed:** Requires a controlled rebinding DNS server.

### P-04 — IP-based lockouts behind shared egress or proxies
- **Location:** `includes/class-twdb-auth.php:27`, `:178`
- **Concern:** Lockouts and the new rate limits key on `REMOTE_ADDR`. Behind a reverse proxy that does not restore the client IP, or for clients with shared egress (e.g. hosted AI connectors), one abuser can lock out other clients for 15 minutes. Using forwarded headers instead would let attackers evade the limit, so this was not changed.

### P-05 — Consent phishing through dynamic client registration
- **Concern:** Anyone can register a client with any name and an https redirect URI (RFC 7591 is open by design). An attacker can send an administrator an authorize link; if the administrator presses **Allow**, the attacker receives a code. Mitigated by the consent screen (shows the return host and the acting user) and administrator-only approval. Inherent to open DCR.

---

## 4. Security improvements and design observations (not vulnerabilities)

| ID | Observation | Location | Recommendation |
|---|---|---|---|
| I-01 | Connector key in the URL path is **on by default**. URLs end up in web-server/proxy logs and browser history. | `class-twdb-settings.php:31`, `class-twdb-mcp-server.php:40` | Prefer OAuth or header keys; consider defaulting this off for new installs (not changed: would break existing claude.ai key setups). |
| I-02 | Application Passwords accepted by default. | `class-twdb-settings.php:29` | Acceptable (core-validated); document. |
| I-03 | All OAuth connections act as one configured user, not as the approving administrator. | `class-twdb-auth.php:66-75` | By design; documented on the consent screen. |
| I-04 | Signed preview links show drafts and private posts to anyone holding the link for 1 hour. | `class-twdb-frontend.php` | By design; links are HMAC-signed and expire. |
| I-05 | A newly created key is kept in a transient (database) for up to 10 minutes until it is displayed once. | `class-twdb-settings.php:269-276` | Acceptable; deleted on first display. |
| I-06 | `site_info` revealed the active plugin list and PHP version to any acting user with `edit_pages`. | `tools/class-twdb-tools-site.php:134,144` | Hardened: plugin list needs `activate_plugins`, PHP version needs `manage_options`. |
| I-07 | `maybe_unserialize()` on a Divi option string. Not reachable with attacker data through this plugin. | `class-twdb-divi.php:161` | Hardened: `unserialize( …, ['allowed_classes' => false] )`. |
| I-08 | `safe_css()` removed `</style` in a single pass. Not exploitable because `set_custom_css` rejects any input the sanitizer changes. | `class-twdb-frontend.php:91` | Hardened: repeat until stable. |
| I-09 | Audit log stores client IP addresses. | `class-twdb-audit-log.php:136` | Mention in a privacy policy; log is capped at 300 entries and removed on uninstall. |
| I-10 | `render_page` mode "full" performs a loopback request with `sslverify` following `https_local_ssl_verify`. | `tools/class-twdb-tools-pages.php:914-922` | Same as WordPress core loopbacks; acceptable. |

---

## 5. Areas reviewed with no issue found

- **Key generation and storage:** `wp_generate_password()` (CSPRNG via `wp_rand`/`random_int`), 40 random characters, HMAC-SHA256 with a site salt, `hash_equals()` comparison, keys shown once, never returned by tools or logged (test 2c).
- **OAuth core flow:** `response_type=code` only, PKCE **S256 required** (plain refused), exact `redirect_uri` string match against the registered list, https or loopback-http only, no fragments/userinfo, single-use 5-minute codes bound to client and redirect, hashed tokens, consent behind `manage_options` + nonce, `X-Frame-Options: DENY` on the consent page, errors the client cannot be trusted with shown on screen rather than redirected (tests 5a-8e).
- **Cookie authentication:** WordPress core treats a cookie without `X-WP-Nonce` as logged out on REST (test 19b).
- **Admin forms:** every `admin-post` handler checks `manage_options` and `check_admin_referer` (test 19a); output on the settings page is escaped (`esc_html`, `esc_attr`, `esc_url`, `wp_kses` with a small allow-list).
- **Database:** no raw SQL in the audited code; all access through `WP_Query`, `get_posts`, options and meta APIs with sanitized arguments (test 14a).
- **Divi content:** markup is validated structurally but not stripped; WordPress's own `kses` filtering applies to users without `unfiltered_html` (test 13b), which preserves legitimate Divi HTML/CSS/shortcodes for administrators.
- **Menus:** custom URLs pass `esc_url_raw()` (blocks `javascript:`), classes `sanitize_html_class()`.
- **JavaScript (`assets/twdb-tabs.js`):** no `innerHTML`/`eval`; `location.hash` is only used as a lookup key.
- **No dangerous PHP functions:** no `eval`, `exec`, `system`, `assert`, `create_function`, `extract`, dynamic includes or variable variables; `call_user_func` only on registered tool callbacks.
- **Path traversal:** reference docs are read with `basename()` against a fixed list.

---

## 6. Third-party branding (owner request)

At the owner's request, references to the upstream projects' product names and website were removed from the UI, tool output, documentation and code comments, and the plugin is credited to **Deepak Juneja — www.techwebers.com**. The licences of the bundled third-party material **require** that its copyright notices stay with the code, so notices were kept, consolidated and minimised:

- `reference/LICENSE-reference-docs.txt` — the MIT licence text with its original copyright line, verbatim (required by the MIT licence).
- ~~`THIRD-PARTY-NOTICES.txt` — the GPL attribution for the sign-in code~~ — **no longer needed:** the sign-in (OAuth) server was replaced by an original implementation in `includes/class-twdb-oauth.php` and `includes/oauth/` (see `SECURITY-FIXES.md` §5), so its third-party notice was removed.

Removing the remaining notice while the reference documents are bundled would breach the MIT licence and is a common reason for WordPress.org rejection. Line numbers in this audit refer to the audited 1.4.0 code; the OAuth files have since been rewritten.
