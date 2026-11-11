# WordPress.org Readiness — Tech Webers Divi 5 MCP Builder 1.4.1

Assessment against the WordPress.org Plugin Directory guidelines and Plugin Review Team expectations, after the fixes in `SECURITY-FIXES.md`. Approval is decided by the Plugin Review Team; this document lists what was checked and what still needs work. It is not a guarantee of acceptance.

**Overall:** the security blockers found in the audit are fixed and tested. **Two items must still be addressed before submission** (plugin name / trademark and the WordPress.org username in `Contributors`), plus a few recommended clean-ups.

---

## 1. Security readiness

| Area | Status | Notes |
|---|---|---|
| Authentication on every REST route | ✅ | MCP, REST mirror and tool routes authenticate inside the handler; OAuth routes are public by design (RFC 8414/9728/7591/6749/7009) and check their own credentials. Reviewers sometimes question `permission_callback => '__return_true'`; each such route carries a comment explaining why. |
| Authorization / capabilities | ✅ | Per-tool capability, object-level `read_post` / `edit_post` / `delete_post`, publish checks, `edit_theme_options` for site-wide design and Theme Builder layouts, `manage_options` for reading settings and approving OAuth. |
| Nonces on admin actions | ✅ | All `admin-post` handlers and the OAuth consent form. |
| Sanitization / escaping | ✅ | No security-category PHPCS findings remain. Tool error messages go only into JSON (documented exclusion in `phpcs.xml.dist`). |
| SQL | ✅ | WordPress APIs throughout; the two direct queries (lock row, uninstall cleanup) use `$wpdb->prepare()` and carry justifications. |
| Outbound requests / SSRF | ✅ | Validated, pinned, redirect-checked, size-capped (`TWDB_Security`). |
| File uploads | ✅ | Media/document types only; WordPress content-type verification. |
| Secrets | ✅ | Keys stored as HMAC, OAuth tokens as SHA-256; nothing secret logged or returned. |
| Rate limiting | ✅ | Auth failures, OAuth registration/token failures, CIMD lookups, media imports. |
| Automated tests | ✅ | 50/50 pass (`SECURITY-TEST-REPORT.md`); manual items listed there. |

## 2. Guideline compliance

| Guideline | Status | Finding |
|---|---|---|
| GPL-compatible licence | ✅ | `GPL-2.0-or-later` header and readme. Bundled MIT reference docs are GPL-compatible. |
| Third-party attribution | ✅ | Consolidated in `THIRD-PARTY-NOTICES.txt` and `reference/LICENSE-reference-docs.txt`. **Keep both files** — the licences require them. |
| No obfuscated code | ✅ | None. The one `base64_encode` is the PKCE S256 computation (annotated). |
| No tracking / telemetry / phoning home | ✅ | No request is made on the plugin's own initiative. |
| External services disclosed in readme | ✅ (added) | New FAQ "Does the plugin contact external services?" covers media import, client-ID metadata documents and the loopback render check. |
| No external assets loaded (CDN fonts/scripts) | ✅ | All CSS/JS is local. |
| Secure update mechanism | ✅ | No custom updater; updates come from WordPress.org. |
| No unnecessary permissions | ✅ | Admin page requires `manage_options`; tools default to the least capability that fits each action. |
| Uninstall cleanup | ✅ | `uninstall.php` removes all plugin options, transients, lock rows, backups and bookkeeping meta, per site on multisite. Content the user created (pages, menus, media) is kept, as documented. |
| Text domain = slug (`tw-divi-builder`) | ✅ | |
| Prefixing | ✅ | `TWDB_` / `twdb_` throughout; the shared `DONOTCACHEPAGE` constant is annotated. |
| PHP 7.4+ compatibility | ✅ (static) | PHPCompatibilityWP clean; runtime tested on PHP 8.3 only. |
| Coding standards | ⚠️ Minor | 0 errors, 12 warnings (see §4). |
| **Trademarks in plugin name** | ❌ **Must fix** | Display name "Divi 5 MCP Builder" **starts with** "Divi", a trademark of Elegant Themes. WordPress.org does not allow names that begin with another company's trademark. |
| **`Contributors` field** | ❌ **Verify** | `Contributors: techwebers` must be an existing WordPress.org username belonging to you (e.g. Deepak Juneja's WordPress.org account). |
| `Tested up to: 7.1` | ⚠️ Verify | Must equal the latest **released** WordPress major version on the day you submit. |
| Inline `<script>` / `<style>` in admin page | ⚠️ Recommended | `admin/settings-page.php:351` (`<style>`) and `:362` (`<script>`) print inline blocks. Reviewers increasingly ask for `wp_enqueue_script()`/`wp_add_inline_script()` and `wp_add_inline_style()`. Functionally safe (no user data inside, values escaped). |
| Slug contains a trademark | ⚠️ Possible question | `tw-divi-builder` does not *start* with the trademark, which is usually accepted, but reviewers may suggest a slug such as `tw-mcp-builder-for-divi`. A slug cannot be changed after approval, so decide before submitting. Changing it later would also change the text domain and option prefix expectations. |
| Plugin Check (PCP) | ⏳ Not run | The Plugin Check plugin could not be downloaded in the audit environment. Run it on a staging site before submitting. |

## 3. Remaining issues and recommended actions (in priority order)

1. **Rename the display name** to put your brand first, e.g. **"Tech Webers MCP Builder for Divi 5"**. Change it in the `Plugin Name:` header (`tw-divi-builder.php`), the `=== … ===` line of `readme.txt`, `serverInfo.title` in `includes/class-twdb-mcp-server.php`, and the `resource_name` / page titles in `includes/class-twdb-oauth.php`. This is a text-only change; it does not affect settings or connections. It was **not** done here because the product name is your decision.
2. **Set `Contributors:`** in `readme.txt` to your WordPress.org username(s).
3. **Set `Tested up to:`** to the current WordPress release when you submit.
4. **Run Plugin Check** (Tools > Plugin Check) on staging and address anything it reports.
5. **Move the admin page's inline `<style>`/`<script>`** into `wp_add_inline_style()` / `wp_add_inline_script()` on the `admin_enqueue_scripts` hook for the settings screen.
6. **Run the manual tests** in `SECURITY-TEST-REPORT.md` §5 on a staging site with Divi 5 and real MCP clients.
7. **Consider turning "key inside the connector address" off by default** for new installs (audit I-01): OAuth already works with claude.ai, and keys in URLs end up in server logs. Existing installs would keep their setting.
8. **Add a privacy note** to the readme: the History log stores the client IP address and the name of the acting user/app for each write (300 entries max, removed on uninstall). Optionally suggest text through `wp_add_privacy_policy_content()`.
9. Build the release zip with the `.distignore` rules (tests, `phpcs.xml.dist` and these reports are excluded).

## 4. Remaining PHPCS warnings (style, no security impact)

| File:line | Warning | Note |
|---|---|---|
| `includes/class-twdb-backups.php:56, 112, 146` | Parameter named `$object` (reserved keyword) | Renaming is safe but cosmetic. |
| `includes/class-twdb-security.php:137` | Parameter named `$default` | Cosmetic. |
| `includes/class-twdb-markup.php:130`, `tools/class-twdb-tools-menus.php:96, 209`, `tools/class-twdb-tools-modules.php:236` | Parameter named `$parent` | Cosmetic. |
| `includes/tools/class-twdb-tools-theme-builder.php:144, 160, 161` | `get_post_meta()` without `$single` | Intentional: these read multi-value meta (`_et_template`, `_et_use_on`, `_et_exclude_from`). |
| `includes/class-twdb-mcp-server.php:474` | Unused `$server` parameter | Required by the `rest_pre_serve_request` filter signature. |

## 5. Submission checklist

- [ ] Display name no longer starts with "Divi"
- [ ] `Contributors:` = your WordPress.org username
- [ ] `Tested up to:` = current WordPress release
- [ ] Plugin Check run, findings addressed
- [ ] Manual staging tests (Divi 5, real clients, MySQL, PHP 7.4) done
- [ ] Release zip built without `tests/`, `phpcs.xml.dist`, `SECURITY-*.md`, `WORDPRESS-ORG-READINESS.md`
- [ ] `THIRD-PARTY-NOTICES.txt` and `reference/LICENSE-reference-docs.txt` included
- [ ] Screenshots and banner/icon assets prepared for the SVN `assets/` folder
