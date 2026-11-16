# Release report: AI Site Builder for Divi 5, version 1.4.8

Date: 2026-11-16. Base: 1.4.7 (backup tag `backup-before-1.4.8`).

## Manual checks on EA Care staging

Environment: WordPress 7.1.4, Divi 5.17.0, plugin 1.4.7, uploaded by the owner.

| # | Check (from RELEASE-REPORT-1.4.4.md, section 7) | Result |
|---|---|---|
| 0 | The upgrade kept the existing AI connection; the new name shows | pass: site_info reports "AI Site Builder for Divi 5" 1.4.7 |
| 1 | A page with a person-added Code module is read and saved back unchanged | **not run (blocked by a client-side transport problem; see the incident).** The plugin side behaved correctly: the first attempt was refused by validation and nothing was saved. Covered locally by test P2. |
| 2 | `edit_page_modules` on that page (Appointment #1255): move modules, Code module kept | pass: an atomic move out and back. The structure is identical, `[formwright id="1"]` is intact, and the live page renders the heading, text, image and the full Formwright form. |
| 3 | New page with heading, text, button, image and SVG icon | pass: all five render. It exposed a false "Removed HTML" warning, fixed in 1.4.8. The temporary draft #1504 was trashed. |
| 4 | `get_divi_reference` paging until `next_offset` is null | pass: 18,410 characters in pages 0 → 6000 → 12000 → 18000 → null, continuous at every boundary |
| 5 | Network sub-site with a key in the address | not applicable (EA Care is not a network); covered by tests U2 and the multisite suite |
| 6 | Security contact | confirmed by the owner: the techwebers.com contact form |

## Incident during check 1 (resolved)

- **What happened:** to send the Appointment page back unchanged, the content had to keep Divi's `"`
  escapes. The AI client's tool layer decoded them in transit.
  - The first attempt arrived as invalid JSON. The plugin refused it and saved nothing.
  - A second attempt with doubled escapes was valid, so it was saved. It stored the escapes as visible text
    (`<h1…`).
- **Impact:** the published Appointment page showed escape text for about 12 seconds, from 05:26:06 to
  05:26:18 UTC.
- **Recovery:** restored from the automatic restore point #1498, taken just before the update. The page was
  verified byte-identical: 3,693 bytes, same markup. The pre-restore state is kept as #1500.
- **Follow-up in this release:** the validator now warns about escape sequences written out as text (test V1).
  Re-sending a full page through this client is not done again; structural edits use `edit_page_modules`.

## Fixes

| Severity | File | Problem | Correction |
|---|---|---|---|
| Low | `includes/class-twdb-code-policy.php` | HTML with single-quoted attributes (pasted SVG) was reported as "Removed HTML that is not allowed" although nothing was removed. WordPress only changed the quotes. | Quote style is ignored when deciding whether something was removed; such content is saved unchanged. Real removals are still reported (test P8). |
| Low | `includes/class-twdb-markup.php` | Nothing warned when a value held escape text (`<`, `"` …), the sign of double escaping that shows on the page as text. | A new validator warning reaches the AI client. Normal Divi markup does not trigger it (test V1). |

## Tests

| Environment | Result |
|---|---|
| WordPress 7.1.4 + PHP 7.4 / 8.0 / 8.1 / 8.2 / 8.4 (Docker) | unit 63/63, security suite 85/85 |
| WordPress 6.0.11 and 7.1.4 + PHP 8.3, with and without mbstring | 85/85 each |
| Multisite | 13/13 |
| Plugin Check 2.2.0 on the built zip | no errors in all four modes |
| PHPCS | 0 errors, 9 warnings (unchanged) |
| Debug log | no notices from plugin code |

Package: `dist/tw-divi-builder-1.4.8.zip`, 81 files, SHA-256
`18a7575cc8a61c1adde9730f5bd500ac257344f7c5ff72f5b187a4e81a54ce0d`.
