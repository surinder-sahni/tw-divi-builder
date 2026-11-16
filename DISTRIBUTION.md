# Distribution: WordPress.org (free) and Elegant Themes Divi Marketplace (paid)

AI Site Builder for Divi 5 is published in two places from one codebase. This file is for the maintainers
and is not shipped in the plugin zip.

## One build for both channels

Build the zip with `bin/build-zip.sh`. Use the same zip for both channels.

| | WordPress.org | Elegant Themes Divi Marketplace |
|---|---|---|
| Price | Free | Paid: yearly subscription, unlimited sites; Elegant Themes keeps 30% |
| Updates | WordPress.org | Elegant Themes, with the customer's Elegant Themes username and API key |
| Custom updater or licence code | Not allowed | Not allowed (only the update hook Elegant Themes provides, if any) |
| Review | Plugin review team; Plugin Check must pass | About one week, line-by-line code audit; every update is reviewed |
| Support | WordPress.org forum | Elegant Themes tickets, answered within 48 hours; 30-day refunds |

Rules that keep both channels valid:

- **Same features in both.** The WordPress.org version must not be a locked or trial version (Guideline 5,
  "Trialware is not permitted"). Give Marketplace customers value through support, priority fixes and
  documentation, not through code that is missing from the free version.
- **No licence keys, kill switches or update servers** in either build (Guideline 8; Elegant Themes
  developer guidelines: "No custom update functions").
- **Keep the code identical.** Both copies install into the folder `tw-divi-builder`, so WordPress treats
  them as the same plugin. A Marketplace customer will also see WordPress.org updates for it, and the other
  way round. That is harmless only while both channels ship the same code at the same version.
  - Release to both channels together, with the same version number.
  - If Elegant Themes later requires its own update snippet, add it in a way that also works in the
    WordPress.org build, or give the Marketplace build a different folder name. Doing so turns it into a
    separate plugin for WordPress, and existing customers would have to switch over by hand.
- **Check Elegant Themes' current terms before listing.** I have not confirmed whether the Marketplace
  accepts a product that is also free on WordPress.org.
  - Seller FAQ: https://www.elegantthemes.com/marketplace/seller-faq/
  - Developer guidelines: https://www.elegantthemes.com/marketplace/developer-guidelines/

## Name, slug and text domain

- **Display name:** AI Site Builder for Divi 5. This follows the "X for Divi" format allowed by Guideline 17
  and the Elegant Themes trademark policy, with the exact notice: "Divi is a registered trademark of Elegant
  Themes, Inc. This website is not affiliated with nor endorsed by Elegant Themes."
- **Folder, main file and text domain:** `tw-divi-builder`. These stay unchanged so that existing
  installations, saved connections and the connector address (`/wp-json/tw-divi/v1/mcp`) keep working.
- **WordPress.org slug:** WordPress.org normally proposes a slug from the plugin name
  (`ai-site-builder-for-divi-5`). When you submit, ask the review team to use `tw-divi-builder`: it starts
  with your own brand and matches the text domain. If they assign a different slug, the text domain must be
  changed to match before approval; that is a mechanical change.

## Release checklist

1. Update the version in three places, which must match:
   - the `Version:` line in `tw-divi-builder.php`;
   - `TWDB_VERSION` in `tw-divi-builder.php`;
   - `Stable tag` in `readme.txt`.
2. Update `CHANGELOG.md` and the short changelog in `readme.txt`.
3. Run `tests/run-dev-tests.sh` and Plugin Check.
4. Run `bin/build-zip.sh`.
5. Upload the same zip to WordPress.org (SVN) and to the Elegant Themes seller dashboard.
