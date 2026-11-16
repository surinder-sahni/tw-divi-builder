# Release report: AI Site Builder for Divi 5, version 1.4.7

Date: 2026-11-16. Base: 1.4.6 (backup tag `backup-before-1.4.7`). Formerly "Tech Webers MCP Builder for Divi 5".

## Owner decisions applied

| Decision | Change |
|---|---|
| Name: "AI Site Builder for Divi 5" | Display name changed everywhere: plugin header, admin menu (Settings > AI Site Builder), settings page, OAuth approval page, MCP server info and AI instructions, messages, readme, README, notices and reference-doc footers. Folder, text domain (`tw-divi-builder`), options and the connector address are unchanged, so existing connections, keys and settings keep working. |
| Sell on both WordPress.org (free) and the Elegant Themes Marketplace (paid) | One build for both channels. `DISTRIBUTION.md` (not shipped) records the rules: no trialware, no custom updater, identical code in both channels because they share the same folder name, and the request to keep the slug `tw-divi-builder` when submitting to WordPress.org. |
| Security contact: techwebers.com contact form | Kept in `SECURITY.md`; also added to the readme FAQ. |

## Work-plan item 2.6: beta tools tested on live Divi

EA Care staging: WordPress 7.1.4, Divi 5.17.0, plugin 1.4.5 (the tool code is unchanged since then). Every
temporary item was removed afterwards. Each step saved a restore point (#1480–#1494).

| Tool | Test | Result |
|---|---|---|
| set_global_colors | create, update (hex to rgba), read back with get_design_system | pass |
| delete_global_color | archive, then permanent delete | pass |
| set_global_variables | create number, string and gradient variables; update; delete | pass |
| upsert_preset | create a button preset with hover state; read back in Divi's format (version 5.17.0); update | pass |
| delete_preset | delete; confirmed gone from list_presets | pass |
| save_library_layout | create, update, read back, trash | pass |
| create_or_update_template | updated the existing disabled test template #1463 (conditions, exclusions, header layout, area switches); read back; restored | pass |
| render_page | content and full modes, already used repeatedly on page #1471 | pass |
| set_seo | not testable: no Yoast SEO or Rank Math on EA Care | **still beta** |

The 8 passing tools are no longer labelled beta.

## Other changes

- New Access setting "Record IP addresses". It is on by default, as before; off keeps IP addresses out of the History log.
- Suggested privacy-policy text under Settings > Privacy.
- Help text for the Tool groups setting, so every setting now has help text (Elegant Themes design guideline).
- The tool-group and read-only messages are now translatable.

## Tests

| Environment | Result |
|---|---|
| WordPress 7.1.4 + PHP 7.4 / 8.0 / 8.1 / 8.2 / 8.4 (Docker) | unit 63/63, security suite 83/83 |
| WordPress 6.0.11 and 7.1.4 + PHP 8.3, with and without mbstring | 83/83 each |
| Multisite | 13/13 |
| WooCommerce-module test | 14/14 (library step skipped locally: no Divi) |
| Browser (Chromium) | new name in the page title, menu and plugins list; "Record IP addresses" saves both ways; privacy-guide text present; no inline styles |
| Plugin Check 2.2.0 on the built zip | no errors in default, experimental, low-severity and runtime modes |
| PHPCS | 0 errors, 9 warnings (unchanged) |
| Debug log | no notices from plugin code |

New test R3: IP recording on and off, the plugin name, an unchanged text domain, and AI instructions that use
the new name.

Package: `dist/tw-divi-builder-1.4.7.zip`, 81 files, SHA-256
`a082ba1866a17ef8d8788b83f2e7be2cd2e226776a0e082f4f81a8dfbf9e7c43`.
