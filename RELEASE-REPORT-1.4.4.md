# Release report: Tech Webers MCP Builder for Divi 5, version 1.4.4

Date: 2026-11-12. Base: 1.4.3 (commit `b9fd997`, backup tag `backup-before-1.4.4`).
Package: `tw-divi-builder-1.4.4.zip`, 87 entries, SHA-256 `63ae911fc5efac8af05e7c9a082ea2a728905ee4c794325db8b4e72613cc6f16`.

**Release decision: READY AFTER MANUAL TESTING.** Every automated check passed. Divi 5 itself is not
installed in the local test sites, so the changed code policy still has to be checked once with real Divi
pages on the EA Care staging site (see "Manual tests required").

## 1. Issues fixed

| # | Severity | File | Problem | Correction |
|---|----------|------|---------|------------|
| 1 | Medium | `includes/class-twdb-text.php` | When a start offset fell inside a multibyte character, `cut()` moved **back** to the start of that character. Consecutive reference pages repeated text, and the result depended on mbstring. | The start moves **forward** to the next whole character. The end moves back so the byte budget is never exceeded. Invalid UTF-8 bytes are dropped from the output but still counted in offsets. No mbstring or intl is needed. The signature is unchanged; the 4th argument is accepted and ignored. New `range()` method. |
| 2 | Medium | `includes/tools/class-twdb-tools-reference.php` | `next_offset` was `offset + strlen(chunk)`, which is wrong when the start moved or invalid bytes were dropped. `max_chars` and `offset` were not limited on the server. | `next_offset` is the end of the range from `TWDB_Text::range()`, so pages tile the text exactly. `max_chars` is clamped to 1000–120000 and `offset` to 0 or more. |
| 3 | Medium | `includes/class-twdb-code-policy.php` | Existing values were kept if the same string appeared **anywhere** in the stored page. An AI client could copy a person's stored `<script>` into another module or attribute, or duplicate it. | Values are preserved by block type, attribute path and number of occurrences. Moving a module still keeps its code. Copying the code elsewhere or making extra copies is cleaned. |
| 4 | Medium | `includes/class-twdb-code-policy.php` | There was no independent check after cleaning. | A final scan counts executable constructs (`script`, `iframe`, `object`, `embed`, `applet`, `frame`, `base`, `meta`, `link`, `foreignObject` and `on*=` handlers, including JSON-escaped ones). If the result would contain more than the stored content, the save is refused and nothing is saved. |
| 5 | Low | `includes/tools/class-twdb-tools-pages.php`, `includes/tools/class-twdb-tools-library.php` | Page titles, excerpts and library titles were not covered by the code policy. | They are cleaned with `TWDB_Code_Policy::clean_text()`; an unchanged value is kept. |
| 6 | Low | `includes/class-twdb-code-policy.php` | On WordPress 7.1, kses lower-cases attribute names (`viewBox` becomes `viewbox`). Harmless SVG was then reported as "removed" and the saved content was rewritten. *Found by the new WordPress 7.1.4 test run.* | Case-only differences are no longer counted as removals, so the content is kept byte for byte. |
| 7 | Medium | `includes/class-twdb-plugin.php` | Some sites upgraded from 1.4.2 or earlier with no saved settings but with connector keys, for example network sub-sites. On those, 1.4.3 silently switched off keys inside the connector address. | Those sites keep the old behaviour (on). Sites without keys, sites already on 1.4.3, and new installations keep the safer default (off). |
| 8 | Low | `includes/class-twdb-security.php` | Host names longer than 253 characters raised PHP warnings from `gethostbynamel()`. *Found by the new malformed-URL test.* | Such host names are refused before any DNS lookup. |
| 9 | Info | `includes/class-twdb-backups.php` | A docblock type was wrong (PHPStan). | Changed to `string\|int`. |

## 2. Files modified

- **Plugin code:**
  - `includes/class-twdb-text.php`
  - `includes/class-twdb-code-policy.php`
  - `includes/class-twdb-plugin.php`
  - `includes/class-twdb-security.php`
  - `includes/class-twdb-backups.php`
  - `includes/tools/class-twdb-tools-reference.php`
  - `includes/tools/class-twdb-tools-pages.php`
  - `includes/tools/class-twdb-tools-library.php`
  - `tw-divi-builder.php` (version 1.4.4)
- **Docs:** `readme.txt` (Stable tag 1.4.4, changelog, upgrade notice), `CHANGELOG.md`, `SECURITY.md`, `.distignore`.
- **Tests (not shipped):**
  - `tests/unit/text-test.php` (new)
  - `tests/security/run-security-tests.php` (N5 rewritten; 15d, 15e, P5–P7 and U1–U4 added; helpers store settings autoloaded, as the plugin does)
  - `tests/run-dev-tests.sh`

## 3. UTF-8 test report

Run it with `php tests/unit/text-test.php`. It needs no WordPress, PHPUnit or mbstring, and exits with 0 on success.

There are 33 hand-written cases:

- ASCII;
- 2-, 3- and 4-byte characters;
- emoji;
- mixed text;
- an offset at a boundary, inside a 2-byte character, at the 2nd or 3rd byte of a 3-byte character, inside a 4-byte character, at the end and beyond the length;
- an empty string, a zero limit and negative arguments;
- a limit smaller than the next character;
- non-string input and the backward-compatible 4th argument;
- invalid input: stray continuation bytes, overlong forms, truncated sequences, surrogates, values above U+10FFFF and 0xFF.

One more case checks 351,600 properties over 300 generated strings, half of them with invalid bytes:

- the output is valid UTF-8 and within the byte budget;
- it never contains text from before the offset;
- `cut()` equals `range()`;
- for valid input, a start at 0 gives the same result as `mb_strcut`;
- pagination at 4, 5, 7 and 16 bytes tiles the string exactly, with no gap or overlap.

| PHP | With mbstring | mbstring disabled |
|-----|---------------|-------------------|
| 7.4, 8.0, 8.1, 8.2, 8.4 (Docker) | 34/34 | n/a |
| 8.3.6 (native) | 34/34 | 34/34 |

## 4. Security report

- **API keys:**
  - stored as `hash_hmac('sha256', key, wp_salt('auth').'twdb')` and compared with `hash_equals` (U3);
  - the key itself is never stored, logged or echoed back (U3, U4);
  - revoking a key takes effect at once, both in the header and in the address (K1, U4);
  - a new key works at once and other keys are unaffected (U4).
- **Upgrade:**
  - 1.4.2 sites keep their stored choice, on or off (U1), and so do 1.4.3 sites, on or off;
  - sub-sites without settings but with keys keep keys-in-address on (U2);
  - new installations default to off (U2, N7);
  - a real 1.4.3 → 1.4.4 zip upgrade kept the settings and 3 keys, and an old key answered 200 in both the header and the address.
- **Keys in the URL:** the risks are documented in the readme FAQ, on the settings screen and in `SECURITY.md` (web-server, CDN and proxy logs, browser history, config files). OAuth or the Authorization header is recommended.
- **SSRF:**
  - checked on every redirect hop;
  - private, loopback, link-local, metadata, CGNAT, multicast, broadcast, benchmark, NAT64-mapped and IPv6-mapped targets are refused (15a, 15d);
  - malformed, relative, over-long and odd-scheme URLs are refused before any request (15d);
  - redirects to internal addresses and redirect loops are refused (15b);
  - CIMD redirects are not followed (15c);
  - after timeouts, HTTP errors and oversize responses no temporary file is left (15e);
  - a public HTTPS download succeeds (15e, 16b).
- **DNS rebinding** (real transports, `/etc/hosts`):
  - cURL 10/10 and streams 10/10;
  - a fetch through an HTTP proxy is refused (`twdb_unpinnable`) unless the site allows it.
- **Code policy:** P1–P7 cover scripts, iframes, handlers, URLs, CSS, preservation, copying and duplication, titles and the final scan.

No security guarantee is made; this is the result of the tests listed.

## 5. Compatibility report

| Environment | Result |
|-------------|--------|
| WordPress 7.1.4 + PHP 7.4.33 / 8.0.30 / 8.1.34 / 8.2.35 / 8.3.6 / 8.4.27 | security suite 72/72 on each |
| WordPress 6.8.12 + PHP 8.3.6 | 72/72 |
| WordPress 6.0.11 (minimum) + PHP 8.3.6 | 72/72 |
| Multisite (WordPress 6.8.12) | 13/13 |
| Without mbstring | no-mbstring test passed; unit tests 34/34 |
| PHPCompatibilityWP, `testVersion 7.4-` | no findings |
| PHP debug log over all runs | no notices, warnings or deprecations from plugin code |

The minimum versions (PHP 7.4, WordPress 6.0) are unchanged. mbstring is optional.

## 6. WordPress.org compliance report

**Plugin Check 2.2.0** on the exact release build (WordPress 7.1.4) found no errors in any mode:

- default;
- `--include-experimental`;
- low-severity errors and warnings;
- runtime checks (`--require=.../plugin-check/cli.php`).

**Readme:**

| Check | Result |
|-------|--------|
| Size | 8,425 bytes (limit 10 KB) |
| Short description | 104 characters (limit 150) |
| Header description | 129 characters (limit 140) |
| Stable tag | 1.4.4, matches the plugin header |
| Changelog | full history in `CHANGELOG.md` |
| Licence notices | kept: `NOTICE.txt`, `THIRD-PARTY-NOTICES.txt`, `reference/LICENSE-reference-docs.txt` (MIT, with the original and the Tech Webers lines) |

**Policy review.** Quotes are from the official guidelines repository `WordPress/wporg-plugin-guidelines` (commit `acbbf5b`, 20 July 2025). developer.wordpress.org could not be reached from the build environment, so the live page may be newer.

- **Guideline 8:** *"Plugins may not send executable code via third-party systems … Executing outside code within a plugin when not acting as a service is not allowed."*
  - The plugin does not download, install or execute code.
  - Clients cannot write files other than images through media import.
  - Every content-writing tool removes executable code on the server, and the final scan refuses anything that slips through.
  - Assessment: compliant as implemented. This is not a guarantee of approval.
- **Guideline 7:** *"plugins may not contact external servers without explicit and authorized consent."*
  - Outbound requests happen only when an administrator-authorised client asks for a media import or an OAuth client metadata document. These are documented in the readme.
- **Guideline 9:** *"Utilizing the user's server or resources without permission"* and *"Intentionally attempting to exploit loopholes in the guidelines"*.
  - Clients act only with credentials an administrator created, as a chosen WordPress user, with rate limits.
- **Guideline 17:** *"we will not permit a slug to begin with another product's term."*
  - The slug `tw-divi-builder` does not begin with "Divi", and the name follows the "X for Divi 5" format.

**Unresolved concerns** (for the reviewer or the owner to decide):

1. **AI-generated content in general.** No guideline mentions AI clients or generated content. A reviewer could still ask how AI changes are controlled. The answers are: the acting-user model, read-only mode, restore points and the activity log.
2. **The `custom-modules` reference topic** describes how a developer builds PHP/JavaScript Divi modules. The plugin never executes or installs such code, but a reviewer may question shipping it. The owner has asked to keep all reference docs.
3. **Reference docs that say `divi/code` may hold a "third-party embed".** Since 1.4.3 the server removes such embeds and tells the client why. The docs were left unchanged at the owner's request, so the guidance and the behaviour differ slightly.
4. **Preserving code a person added.** Keeping existing human-made scripts when an AI edits around them could be read as "AI tools handling code". It is kept so that legitimate pages aren't broken. It cannot be copied, duplicated or changed by the client.
5. **The "Divi" trademark** in the display name: guideline 17 allows the "for Divi" format. Final acceptance is the reviewers' call.

## 7. Testing report

**Passed** (all executed in this session):

- `php -l` on all PHP files.
- UTF-8 unit tests: 34/34 on PHP 7.4–8.4, and without mbstring.
- Security suite: 72/72 on WordPress 7.1.4 × PHP 7.4/8.0/8.1/8.2/8.3/8.4, WordPress 6.8.12 and WordPress 6.0.11.
- Multisite: 13/13.
- No-mbstring test.
- DNS rebinding: cURL 10/10, streams 10/10, proxy refusal 1/1.
- WP-CLI upgrade 1.4.3 → 1.4.4 from the real zips.
- Plugin Check (4 modes): no errors.
- PHPCS (WordPress-Extra): 0 errors, 9 warnings. These are the same 9 as 1.4.3: alignment and a reserved-keyword parameter name.
- PHPCompatibilityWP 7.4+: clean.
- Secrets scan of the build: nothing found.
- Package: no tests, dotfiles, `phpcs.xml.dist` or reports.

**Informational:**

- PHPStan 2.3-dev with WordPress stubs (cloned; composer could not reach GitHub) found **no real defects**. One wrong docblock (#9) was fixed.
- Level 0 and level 3 findings: 2 each — calls to Divi's `et_get_option`/`et_update_option`, which exist only when Divi is active.
- The 22 level-5 findings are false positives:
  - Divi and Autoptimize classes that PHPStan can't see;
  - `wp_slash()` array shapes;
  - `add_option()` with `'yes'`/`'no'` autoload, which is still supported and needed for WordPress 6.0;
  - a static property changed by HTTP hooks.

**Failed:** none at release. During the work, the WordPress 7.1.4 run found #6, and the 6.0.11 run showed that test helpers changed the option's autoload flag, which leaves a stale cache on WordPress 6.0. That was a test-only issue, fixed in the helpers. The over-long URL test found #8.

**Not executed:**

- PHPUnit (not used; standalone tests instead).
- Composer licence audit (no Composer dependencies are shipped; the plugin has no `vendor/`).
- Tests with a live Divi 5 theme.

**Manual tests required before submission:**

1. On EA Care staging, update to 1.4.4. Then run `get_page`, then `update_page` with the same content, on a real Divi page that contains a human-made Code module. The code must be unchanged and no "Removed" warning should appear.
2. `edit_page_modules` on that page: move the Code module up and down (it must keep its code), and change a heading.
3. Create one page with a heading, text, button, image and SVG icon, then check it in the Visual Builder and on the front end.
4. Run `get_divi_reference` over a long topic with `offset`/`max_chars` until `next_offset` is null. Pages must join without gaps.
5. Network sites only: confirm that a sub-site connector that uses a key in the address still connects.
6. Confirm the `SECURITY.md` contact route (techwebers.com contact form).
