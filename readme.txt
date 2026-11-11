=== Divi 5 MCP Builder ===
Contributors: techwebers
Tags: divi, divi 5, mcp, ai, page builder
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect AI clients (Claude, ChatGPT, Codex, Gemini, Cursor, Grok Bot, any MCP client) to your Divi 5 site and let them build pages, design systems, Theme Builder templates, menus and more.

== Description ==

Tech Webers Divi 5 Builder adds a secure MCP (Model Context Protocol) server to WordPress at:

`https://your-site.com/wp-json/tw-divi/v1/mcp`

AI clients connect to it by signing in with WordPress (OAuth) or with a connector key, and get 34 tools:

* **Site:** site_info, get_divi_reference (bundled Divi 5 markup docs), set_front_page, set_posts_page
* **Pages:** list_pages, list_posts, get_page, validate_markup, create_page, update_page (replace / append / prepend / find-and-replace), trash_page, render_page
* **Safety:** list_backups, restore_backup (a restore point is saved automatically before every overwrite)
* **Design system:** get_design_system, set_global_colors, delete_global_color, set_global_variables, list_presets, upsert_preset, delete_preset
* **Theme Builder:** list_templates, create_or_update_template (header / body / footer)
* **Library:** list_library_layouts, save_library_layout (incl. global Components)
* **CSS:** get_custom_css, set_custom_css, set_page_custom_css
* **Menus:** list_menus, create_or_update_menu (nested items, locations)
* **Media:** upload_media_from_url
* **SEO:** get_seo, set_seo (Yoast SEO or Rank Math)
* **Cache:** clear_divi_cache (Divi static files plus LiteSpeed, WP Rocket, W3TC, WP Super Cache, SiteGround, WP Fastest Cache, Autoptimize, Hostinger)

Safety features:

* Sign in with WordPress (OAuth 2.1 with PKCE): an administrator approves each app, every connection is listed under Connected people and can be revoked on its own.
* Named connector keys, shown once and stored only as a hash. A key can go in a header or inside the connector address (for apps such as claude.ai that have no header field). Revoke any key at any time.
* Choose which WordPress user the AI acts as. Every tool checks that user's capabilities.
* Read-only mode, plus switches to turn whole tool groups off.
* An automatic restore point before every overwrite (last 25 per item), and new pages are drafts by default.
* A History tab with the last 300 changes and connection events: who (key name, or app and approving administrator), tool, page or item, result.
* Divi markup is validated before saving, and broken markup is rejected.
* Media downloads only from public URLs (WordPress SSRF protection).

Tools marked BETA write Divi data structures that have not yet been checked on every Divi 5 release. Check the result in the Visual Builder after you use them.

== Installation ==

1. In WP Admin, go to Plugins > Add New > Upload Plugin, choose `tw-divi-builder.zip`, then Install and Activate.
2. Go to Settings > TW Divi Builder > **Access settings** and choose the **acting user**: an administrator for full access, or an editor for content only.
3. On the **Connection** tab pick your AI (Claude, Claude Code, ChatGPT, Codex, Gemini CLI or any MCP app) and how it should sign in. The page shows the exact steps and the address to paste.
   * **Sign in with WordPress:** paste the address, press Connect in your AI, sign in as an administrator and press Allow. No key to copy.
   * **Connector key:** create a key; the address with the key inside is shown once.
4. For apps that read a config file, for example:

Cursor (`~/.cursor/mcp.json`) and other clients that support remote HTTP servers:

    {
      "mcpServers": {
        "tw-divi-builder": {
          "url": "https://your-site.com/wp-json/tw-divi/v1/mcp",
          "headers": { "Authorization": "Bearer YOUR_API_KEY" }
        }
      }
    }

Claude Desktop (uses the mcp-remote bridge; Node.js is required):

    {
      "mcpServers": {
        "tw-divi-builder": {
          "command": "npx",
          "args": ["-y", "mcp-remote", "https://your-site.com/wp-json/tw-divi/v1/mcp",
                   "--header", "Authorization:${TWDB_AUTH}"],
          "env": { "TWDB_AUTH": "Bearer YOUR_API_KEY" }
        }
      }
    }

Instead of a key, you can authenticate with a WordPress Application Password (Basic auth). This needs HTTPS. Turn it off in the settings if you don't want it.

== Frequently Asked Questions ==

= Does it work without Divi? =
Yes, the plugin activates safely. Page, CSS, menu, media, SEO, settings and cache tools work. The design system, preset, Theme Builder and library tools return a clear "divi_not_active" error until Divi 5 is active. On Divi 4 they return "divi4_detected".

= The Authorization header is not reaching WordPress =
Some Apache/CGI hosts strip it. Use the `X-TW-Divi-Key: YOUR_API_KEY` header instead, or add `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` to .htaccess.

= claude.ai says it could not register with the sign-in service =
Open the addresses listed under "Sign-in not connecting?" on the Connection tab. Each must show JSON in your browser. Some hosts answer every /.well-known/ address themselves, and a site in a subfolder (for example /eacare/) needs those addresses to be served from that folder. If they cannot be fixed, use the connector key route: it needs none of them.

= Is there also a plain REST API? =
Yes. `GET /wp-json/tw-divi/v1/tools` lists the tools. `POST /wp-json/tw-divi/v1/tools/{tool_name}` with a JSON body runs one. It uses the same key and the same rules.

= What happens on uninstall? =
Deleting the plugin removes its settings, key hashes, sign-in connections, history, restore points and the CSS saved with set_custom_css (target "plugin"). Pages, menus, media and Divi data it created stay.

== Credits ==

The sign-in server in `includes/class-twdb-oauth.php` is adapted from Wiplink by The Imperfect Mind (divilove.com), GPLv2 or later; see NOTICE-wiplink.txt. The Divi 5 reference documents in `/reference` come from divi5-skill v0.7.3 by Shashank Gupta (divilove.com), https://github.com/divilovewp/divi5-skill, MIT License (see reference/LICENSE-divi5-skill.txt). Divi is a trademark of Elegant Themes. This plugin is not affiliated with Elegant Themes.

== Changelog ==

= 1.4.0 =
* New: "house-rules" reference topic with the owner's defaults: section side padding 50px / 30px / 20px (desktop / tablet / phone), rows 100% wide, 16px gaps (row columnGap/rowGap, column and group rowGap), equal-size cards in a row, native tabs by default, no look-alike sections, a responsive mobile menu, and uploaded designs copied exactly with nothing added.
* New: front-end helpers (Access settings > "Helper CSS and JS", on by default): buttons never change letter-spacing on hover (opt out with class twdb-keep-ls), equal-height card rows (class twdb-equal-cards on the row), and custom tabs made of buttons and rows with a small script (classes twdb-tabs / twdb-tab-btn / twdb-tab-panel; keyboard and ARIA support, deep links, all panels visible without JS).
* New: the markup validator warns when two adjacent sections have the identical layout, or three or more share the same multi-column layout.
* Change: the header/footer navigation guidance now requires a real responsive divi/menu instead of a row of links.
* Change: SKILL.md lists the house rules at the top; the MCP instructions tell the AI to read them first.

= 1.3.0 =
* New: "mockup" reference topic (DIVI5-MOCKUP-FIDELITY.md). When you supply a mockup, Figma, PDF or HTML, the AI skips discovery/plan approval and reproduces your design exactly with native Divi modules: design inventory, exact values on every module (no preset/default leakage), native module mapping, assets, draft build, and a measure-and-fix loop targeting <= 1% pixel difference per breakpoint, with an honest report.
* Change: SKILL.md starts with a mode check; MCP instructions point to the new topic.

= 1.2.1 =
* Fix: buttons no longer change letter-spacing on hover. The skill/reference now tells the AI to write the same letterSpacing (default 0px) in the resting AND hover state of every button, the MCP instructions repeat it, and the markup validator warns when a button has no hover letterSpacing or a hover value that differs from the resting one.

= 1.2.0 =
* New: DeepSeek Harness guide on the Connection tab (cordis.patch.yml entry using Harness's built-in MCP client; the key is read from an environment variable).
* New: Self-test tab. Creates and removes a throw-away page and test color/variable, so you can see on the real site whether Divi 5 storage, editing and front-end rendering work.
* New tools: get_page_tree and edit_page_modules (change, replace, add, delete or move single modules by path without rewriting the page).
* Fix: global colors and variables are saved through Divi 5's own GlobalData API, so they appear in the Divi builder (Divi 5.17 tested against a stand-in; verify with the Self-test).
* Fix: render_page in full mode returns the page body instead of Divi's inline CSS, so truncation no longer hides the content (include_head returns everything).

= 1.1.0 =
* New: Sign in with WordPress (OAuth 2.1, PKCE, dynamic client registration and client ID metadata documents). Works with claude.ai, Claude Code, ChatGPT, Codex, Gemini CLI and other MCP apps. Includes the discovery forms a site in a subfolder needs.
* New: connector key inside the address (`/mcp/<key>`) for apps with no header field, such as claude.ai.
* New: named connector keys (up to 20), each with last-used time and its own Revoke. The original single key keeps working until you revoke it.
* New: Connection tab with an AI picker, per-app steps and copy buttons; Connected people tab with Revoke; Access settings tab; History tab.
* Change: the audit log is now History, keeps 300 entries, and records who acted (key name, or app and approving administrator) and which item was touched.

= 1.0.1 =
* Fix: signed draft previews no longer redirect to the homepage when the draft has no slug (canonical redirect disabled for valid signed preview requests).
* Fix: render_page full mode warns when the fetched HTML is not the requested page instead of silently returning another page.
* Fix: preview no-cache headers are sent earlier (send_headers) and tell page-cache plugins (DONOTCACHEPAGE, LiteSpeed) not to cache previews.
* Fix: titles in tool output are decoded (e.g. "Press & Media" instead of "Press &#038; Media").
* Docs: note that some hosts/CDNs override Cache-Control on previews.

= 1.0.0 =
* First release.
