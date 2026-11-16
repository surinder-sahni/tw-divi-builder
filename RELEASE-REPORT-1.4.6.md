# Release report: Tech Webers MCP Builder for Divi 5, version 1.4.6

Date: 2026-11-16. Base: 1.4.5 (backup tag `backup-before-1.4.6`). Scope: the code items of Phase 1 of the
"DIVI-5-MCP: Marketplace Readiness Work Plan" (Elegant Themes Divi Marketplace).

## Work-plan items addressed

| Plan item | What changed |
|-----------|--------------|
| 2.1 Installable zip | `bin/build-zip.sh` builds `dist/tw-divi-builder-<version>.zip` from git with only the plugin folder. It honours `.distignore`, checks that the version numbers match, refuses hidden or development files, and won't overwrite an existing zip. The GitHub Release itself is still to be created. |
| 2.2 No inline CSS/JS on the settings page | 19 inline `style` attributes and 3 `onclick` confirms removed. They are replaced by classes in `assets/twdb-admin.css` and `data-twdb-confirm` handled in `assets/twdb-admin.js`. Both files are enqueued only on the plugin's screen. Front-end custom CSS goes through `wp_add_inline_style()`. |
| 2.4 Real permission callbacks | All four MCP and `/tools` routes authenticate in a `permission_callback`. The OAuth discovery routes stay public by definition (RFC 8414 / RFC 9728). A rejected MCP request keeps its JSON-RPC body and `WWW-Authenticate` header. |
| 2.5 Trademark notice | The exact Elegant Themes notice is in readme.txt, README.md, NOTICE.txt and THIRD-PARTY-NOTICES.txt. No Divi logos. The rename is not done: the owner decides the name. |
| 2.7 i18n / standards / PHP / CI | About 210 messages sent to users and AI clients are now translatable. PHPCS: 0 errors. No notices on PHP 7.4–8.4. GitHub Actions CI added. |
| 2.8 License | `license.txt` with the full GPL-2.0 text. MIT reference-doc notices kept. |

**Not done (needs the owner or the live site):**

- 2.3 acting-user fallback for a never-configured site: unchanged. A deleted acting user already fails closed.
- 2.6 beta tools: need testing on live Divi 5.
- 2.9 listing assets and seller setup.
- Phase 2, Phase 3 and the nice-to-haves.

## Tests

| Environment | Result |
|-------------|--------|
| WordPress 7.1.4 + PHP 7.4 / 8.0 / 8.1 / 8.2 / 8.4 (Docker) | unit tests 63/63, security suite 82/82 |
| WordPress 6.0.11, 6.8.12, 7.1.4 + PHP 8.3, with and without the mbstring extension | 82/82 each |
| Multisite | 13/13 |
| WooCommerce-module test | 14/14 (library save skipped: Divi is not installed locally) |
| Browser test (Chromium), settings screen | 0 inline styles or `onclick` on all five tabs; app picker works; Revoke asks first: Cancel keeps the key, OK revokes it |
| Plugin Check 2.2.0 on the built zip | no errors in default, experimental, low-severity and runtime modes |
| PHPCS (WordPress-Extra + PHPCompatibilityWP) | 0 errors, 9 warnings (unchanged) |
| Debug log | no notices from plugin code, including no early-translation notices |

New tests:

- **R1:** every plugin route has a real permission callback; 401, 405 and success responses are unchanged.
- **R2:** tool, authentication, validator and code-policy messages go through translation.

**CI:** the workflow was added in this release. Its WordPress job downloads WordPress from wordpress.org, which the build sandbox can't reach, so that job is first verified on GitHub.
