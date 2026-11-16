# Release Report — Tech Webers MCP Builder for Divi 5, version 1.4.2

| | |
|---|---|
| Previous version | 1.4.1 (GitHub `main`, merge `3195316`; backup tag `backup-before-1.4.2`) |
| This version | 1.4.2 |
| Date | 2026-11-12 |
| Release zip | `tw-divi-builder-1.4.2.zip` (77 files; development files excluded) |

Everything marked "executed" below was actually run. Anything not run is listed under section 9.

**Release decision: READY AFTER MANUAL TESTING** (reasons in section 10).

---

## 1. Issues found and fixed

| # | Area | Issue (1.4.1) | Severity | Fix | Test |
|---|---|---|---|---|---|
| 1 | Security / Divi | **WordPress's HTML filter destroyed Divi modules.** When the acting user lacks `unfiltered_html` (Editors, custom roles, every non-Super-Admin on multisite), kses treated raw HTML inside a block comment as text and escaped the whole Divi module. Found by test in this release. | High (data loss) | Divi markup is converted to WordPress's canonical block serialization (`<` → `<` inside attributes, the form Divi's own builder saves) on `content_save_pre` priority 8, before kses. kses then filters attribute values and keeps the structure. | N1, N8 |
| 2 | Security (multisite) | **Key privilege escalation:** a connector key created by a sub-site administrator could act as a network Super Admin (keys did not check who created them; the acting-user fallback could pick a Super Admin). Gains `unfiltered_html`, which sub-site admins lack. | High (multisite only) | Keys are checked with `may_delegate( creator, acting user )`, like OAuth approvals; the automatic fallback never selects a Super Admin. | Multisite run (13 checks) |
| 3 | WordPress.org policy | **AI-written executable code** (scripts, iframes, event handlers) was saved whenever the acting user was an administrator, with no site-level control. | Medium | New setting **"Allow the AI to add scripts and embeds"**: off on new installs (requests run without `unfiltered_html`, so WordPress filters code), kept on for sites upgrading from ≤ 1.4.1 (no breaking change). The plugin never executes PHP from clients (no `eval`, no dynamic includes). | N1, N7 |
| 4 | PHP compatibility | `mb_strcut()` called without fallback (`get_page`, `render_page`, reference paging): **fatal error** on hosts without mbstring. | Medium | `TWDB_Text::cut()`: uses mbstring when present, otherwise a byte-exact UTF-8 safe fallback. `mb_substr()` keeps WordPress core's compat fallback. | N5 + run with mbstring functions disabled |
| 5 | Divi / PHP | `edit_page_modules`: deleting or moving the **last child** of a container emitted 5 PHP warnings in `serialize_blocks()`. | Low | Containers that lose all children keep an empty open/close pair. | N6 |
| 6 | WordPress compatibility | `wp_cache_flush_group()` (WordPress 6.1) used while the plugin declares WordPress 6.0 (Plugin Check error). | Low | Guarded by `function_exists()`. | Plugin Check |
| 7 | WordPress.org | Readme short description 188 characters (limit 150, truncated). | Low | "Connect AI clients to WordPress and build, edit, and manage Divi 5 websites through a secure MCP server." (104). | Plugin Check |
| 8 | WordPress.org / perf | Admin `<style>` and `<script>` printed inline in the settings template. | Low | Moved to `assets/twdb-admin.css` / `assets/twdb-admin.js`, enqueued only on `settings_page_tw-divi-builder`; data passed through `data-` attributes. | Admin render |
| 9 | WordPress / perf | No stored plugin version or upgrade routine; a legacy-OAuth check ran on every request; settings option not autoloaded although read on every front-end request. | Low | `twdb_version` option and `TWDB_Plugin::maybe_upgrade()`; settings re-saved autoloaded; legacy check runs once. | N7 |
| 10 | MCP | Unsupported `MCP-Protocol-Version` header ignored (spec: answer 400); `null` request ids accepted (spec: forbidden); non-object tool `arguments` accepted. | Low | 400 for unsupported versions; id must be string/integer; `arguments` must be an object (-32602). Session id header sanitised. | N2, N3 |
| 11 | i18n | OAuth approval page (shown to administrators) not translatable. | Low | All strings through `__()` / `esc_html__()` with translator comments. | PHPCS i18n |
| 12 | Performance | Divi detection (`wp_get_theme()` etc.) recomputed many times per request. | Low | Cached per request once the theme has loaded. | Suite |
| 13 | Robustness | Long media downloads (60 s timeout) and loopback renders could hit PHP's 30 s limit. | Low | `TWDB_Security::extend_time_limit()` where the host allows `set_time_limit()`. | — |
| 14 | Docs | Readme listed 34 tools (36 exist), outdated SSRF text, no code policy. | Low | Updated: tool list, external services, code-policy FAQ, changelog. | — |
| 15 | Code quality | Three multi-value `get_post_meta()` calls without explicit `$single`. | Info | Explicit `false` (same behaviour). | PHPCS |

## 2. Files modified (since 1.4.1)

New: `includes/class-twdb-text.php`, `assets/twdb-admin.css`, `assets/twdb-admin.js`, `RELEASE-REPORT-1.4.2.md`.

Modified: `tw-divi-builder.php` (version), `readme.txt`, `uninstall.php`, `admin/settings-page.php`, `includes/class-twdb-plugin.php`, `includes/class-twdb-auth.php`, `includes/class-twdb-settings.php`, `includes/class-twdb-markup.php`, `includes/class-twdb-mcp-server.php`, `includes/class-twdb-security.php`, `includes/class-twdb-divi.php`, `includes/class-twdb-oauth.php`, `includes/oauth/class-twdb-oauth-consent.php`, `includes/tools/class-twdb-tools-{cache,media,modules,pages,reference,site,theme-builder}.php`, `tests/security/run-security-tests.php`, `.distignore`.

Backup: git tag `backup-before-1.4.2` marks the exact 1.4.1 code.

## 3. Security audit (1.4.2 review)

Reviewed again against the requested checklist; results:

| Item | Result |
|---|---|
| API keys: generation, storage, verification, revocation | CSPRNG (`wp_generate_password`), stored only as HMAC-SHA256, `hash_equals`, shown once, revocation immediate (tests 2a–3d). New: creator recorded and checked on multisite. |
| OAuth: expiry, refresh, reuse | Access 1 h, refresh 30 d with rotation and reuse detection, codes single-use under a lock, PKCE S256 only (tests 4a–8e, X3). |
| Authorization per tool | Per-tool capability + object checks (`read_post`/`edit_post`/`delete_post`), publish caps, `edit_theme_options` for site-wide design, `manage_options` for Reading settings (tests 9–12, N4). |
| Privilege escalation | Fixed multisite key path (#2); acting-user fallback hardened. |
| REST permission callbacks | Public routes are the MCP/OAuth endpoints that authenticate inside (documented); none expose data without credentials (tests 1a–1c). |
| SQL injection | Only WordPress APIs plus prepared statements (lock row, uninstall) (test 14a). |
| XSS | Admin output escaped; CSS sanitised; AI code filtered unless allowed (#3); Divi structure preserved (#1) (tests 13a/13b, N1, N8). |
| CSRF | Nonces on every admin action and the OAuth consent (tests 19a–19c). |
| SSRF | Validated per hop, all A/AAAA records, pinning, size cap (tests 15a–15c). |
| Path traversal / file access | No file reads from user input except reference docs via `basename()` + fixed list; uploads restricted to media types; no files written to the plugin folder (Plugin Check `write_file`). |
| Backups | Restore requires the same capabilities as a direct edit, including publish (test 11b). |
| Secrets in responses / logs | Keys and tokens never returned after creation and never logged; internal errors generic, details only with `WP_DEBUG_LOG` (tests 2c, 18b). |
| Destructive operations | `trash_page` (delete_post; front/posts page needs `force`), preset/colour deletes (`edit_theme_options`), restore points before every overwrite. No permanent delete and no media delete tools (test 20a). |

## 4. PHP compatibility report — executed

| PHP | Security suite (59 tests) | Workflow check | Plugin warnings / notices / deprecations |
|---|---|---|---|
| 7.4 (Docker `php:7.4-cli`) | 59 / 59 | pass | none |
| 8.0 | 59 / 59 | pass | none |
| 8.1 | 59 / 59 | pass | none |
| 8.2 | 59 / 59 | pass | none |
| 8.3 (native) | 59 / 59 | pass | none |
| 8.4 | 59 / 59 | pass | none |

- `WP_DEBUG` + `WP_DEBUG_LOG` on, `error_reporting=-1`. The only log lines were WordPress core failing to reach wordpress.org for update checks (no internet in the sandbox).
- PHPCompatibilityWP (`testVersion 7.4-`): no issues.
- Without mbstring (functions disabled with `disable_functions` on PHP 8.3): `get_page`, `render_page`, `get_divi_reference`, `get_page_tree` and audit logging all work and return valid UTF-8.

## 5. WordPress compatibility — executed

| Check | Result |
|---|---|
| Activation (WP-CLI, fresh install) | Version stored, safeguard on, acting user resolved at runtime. |
| Deactivation | Settings and data kept (nothing destructive). |
| Upgrade from 1.4.1 | Scripts setting preserved as allowed, settings autoloaded, old OAuth data converted (N7, X3). |
| Uninstall (single site) | All options, transients, lock rows, backups, meta removed (X1). |
| Multisite (network activation, 2 sites) | 13/13: per-site upgrade, fallback never a Super Admin, key delegation blocked, per-site data, network uninstall cleans every site. |
| Divi inactive | Every one of the 36 tools answers cleanly (`divi_not_active` or argument error), no PHP warning (N4). |
| WordPress versions | Tested on 6.8.12 (local) and 7.1.4 (EA Care staging, plugin 1.4.1). |

## 6. MCP testing report — executed

| Area | Result |
|---|---|
| Initialization | Version negotiation (newest supported `2025-11-25`), server info, tools capability (N2). |
| Discovery | `tools/list` returns 36 tools; read-only mode lists only read tools (9a). |
| Execution | All tools callable; schema validation (9d); notifications never execute (9c). |
| Invalid parameters / JSON | -32602, -32600, -32700, -32601 as appropriate; REST mirror refuses bad JSON (18a, N3). |
| Unauthorized calls | 401 with OAuth challenge / 403 (1a–3d, 10a). |
| Large payloads | Body cap 413, batch cap 413, JSON depth 64 (17a). |
| Protocol header | Unsupported `MCP-Protocol-Version` → 400 (N2). |
| End-to-end over HTTP | Discovery → registration → consent → token → `tools/list` → refresh → revoke (1.4.1 run; OAuth code unchanged in 1.4.2 except translations). |

## 7. Divi 5 testing report

Executed on **EA Care staging (Divi 5.17.0, WordPress 7.1.4) with plugin 1.4.1**, draft content only, cleaned up afterwards:

| Feature | Result |
|---|---|
| Divi 5 detection | `is_divi5: true`, builder version 5.17.0 |
| Page creation / retrieval | Draft created; `get_page`, `get_page_tree` correct |
| Nested modules | Group containing a nested row rendered (`et_pb_row_nested`) |
| Code module | Rendered with its HTML and script |
| Responsive settings | Phone padding emitted under `max-width:767px`; phone column classes |
| Editing | `edit_page_modules` edit / add / move / delete; `update_page` find-and-replace |
| Backup and restore | Restore point restored heading, button and image |
| Custom CSS | Page CSS printed on the page |
| Presets | Module preset created, applied (class + CSS), deleted |
| Global modules / Library | Global section (Component) created and rendered via `divi/global-layout` |
| Theme Builder | Template scoped to the draft page replaced the header only there |
| Layout serialization | Canonical form written by `edit_page_modules` rendered correctly (basis for fix #1) |
| Trash | Page, library item and layout trashed |

Not yet executed with **1.4.2** on Divi: the code safeguard and canonicalisation on a real Divi site (verified locally only). See section 9.

Left on staging: Theme Builder template #1463 "TWDB QA template (safe to delete)", **disabled** (no tool deletes templates). Delete it under Divi → Theme Builder.

## 8. Plugin Check results — executed

Plugin Check 2.2.0 (the version installed on EA Care), run with WP-CLI on the **release files**:

- `wp plugin check tw-divi-builder` → **No errors found**
- with `--include-experimental` → **No errors found**
- with runtime checks (`--require=…/cli.php`, categories performance, general, plugin_repo, security) → **No errors found**

Before the fixes (1.4.1, whole repository): 1 real error (`wp_cache_flush_group` vs WordPress 6.0), 1 readme warning (short description), plus development files that are not shipped.

Limitation: api.wordpress.org was unreachable from the sandbox, so checks that query WordPress.org (if any) could not contact it.

PHPCS (WordPress-Extra + PHPCompatibilityWP): **0 errors**, 12 style warnings (parameter names `$object`/`$parent`/`$default`, one unused filter parameter required by its hook signature).

## 9. Remaining unresolved issues and untested functionality

1. **Not yet run on real Divi with 1.4.2:** the scripts safeguard and the canonical-markup fix. Install the 1.4.2 zip on EA Care and repeat the Divi checks (I can do this through the MCP connection once it is installed).
2. **Real AI clients** (claude.ai, ChatGPT, Codex, Gemini CLI) not connected over public HTTPS in this release.
3. **`twdb-tabs.js` (3 KB) loads on every front-end page** when "Helper CSS and JS" is on. Loading it only where tabs are used needs a way to detect Divi 5 tab markup reliably in Theme Builder layouts, which could not be verified here. Can be switched off in settings.
4. **WordPress 6.0–6.7 runtime** not tested (6.8.12 and 7.1.4 only); static checks pass for 6.0.
5. **MySQL / MariaDB** not tested locally (SQLite); EA Care staging uses its own database and works.
6. **True concurrency** (parallel token requests) not load-tested; logic covered by the lock tests.
7. **Origin header validation** (MCP Streamable HTTP recommends it against DNS rebinding of *local* servers): not enforced, because the endpoint is a public, token-authenticated site and some legitimate clients send browser origins. Documented.
8. **Name / slug:** the slug `tw-divi-builder` contains the "Divi" trademark (not at the start). Plugin Check's trademark check passed, but the WordPress.org review team decides.
9. **Theme Builder templates** cannot be deleted through the tools (only disabled).

## 10. Release decision

**READY AFTER MANUAL TESTING**

Why not "ready for submission" yet:
- The two most important changes in 1.4.2 (scripts safeguard and canonical Divi markup) are verified locally and on six PHP versions, but **not yet on a real Divi 5 site**. They touch how page content is saved, so they must be confirmed on EA Care before release.
- Real AI clients have not been connected end-to-end over HTTPS with this version.

Why not "not ready":
- No critical issue is open. All automated checks pass: 59/59 security tests on PHP 7.4–8.4, 13/13 multisite checks, Plugin Check with no errors, PHPCS with no errors.

Remaining risks: behaviour differences on Divi versions other than 5.17; hosts with unusual HTTP transports (DNS pinning needs cURL); WordPress.org reviewers' judgement on the trademark in the slug and on AI-generated code (mitigated by the off-by-default setting).

No approval by WordPress.org is guaranteed.
