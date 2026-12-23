# Changelog

All notable changes to unoSignature will be documented in this file.

## 0.3.4

- Business visa agreement: a public page listed on a `business_visa_services` rule shows a company form. The signer is the representative. Company details go in the sponsor textarea. Position is sent as the recipient city. The signing-request name is last name, first name, and company.
- Visa and business walk-in signatures stay separate even when they share one Firma template, because the active request stores `agreement_group`.

## 0.3.3

- Plugin details list the notes for the version shown beside them, including the version that is already installed.

## 0.3.2

- Plugin strings use gettext. Russian translations ship in `languages/unosignature-ru_RU.po`.
- A signing rule can list public pages as well as products and categories. Checkout still matches products and categories. The visa agreement form is shown on a page listed by a rule that uses the visa template fields.
- Visa textarea overrides are sent when a rule has those field UUIDs, including a rule whose agreement group is not `visa_services`.

## 0.3.1

- Walk-in visa agreement: a plain HTML form on the public pages opens the same Firma visa template, without a product, EPO, or WooCommerce order.
- Walk-in form token does not expire and does not depend on the WordPress login, so a long form fill still submits.
- Walk-in page: a completed Firma signature clears the form and shows success. A failed send keeps the entered details.
- Walk-in fields use the checkout and EPO format checks. A checked optional party is required; an empty unchecked party is left out of the contract.
- On a wide screen the primary applicant stays beside Other parties, and each opened party block fills the shorter column.
- Checkout payload and fingerprint accept optional party data, so the walk-in page does not read the cart.
- Visa textarea: a blank line separates each person under Additional Applicant's.

## 0.2.0

- Milestone: production release for paid consultations and visa service products (EPO → Firma checkout).
- Visa `visa_services`: primary, spouse/partner, additional adults, minors, sponsor, and representative mapped into contract textareas.
- Checkout session: recreate signing requests when billing or visa EPO data changes; keep the 48h declined cool-off.

## 0.1.38

- Checkout: abandon stale Firma session when billing email or contract data (visa EPO) changes, and create a new signing request.
- Checkout: after a cancelled/expired request, fall through to create instead of blocking on an empty `sent` notice.
- Checkout: do not bypass the 48h declined cool-off when cart/billing fingerprint changes.

## 0.1.37

- Visa EPO: parse `firma_spouse_*` contact fields and include a `Spouse/Partner:` line in the additional applicants textarea.

## 0.1.36

- Firma recipient: restore `N/A` fallback for empty `postal_code` and `state_province` so send succeeds when WooCommerce hides those fields (e.g. UAE). Keep empty strings for other optional address fields.

## 0.1.35

- Settings: move the template rule Remove button to the right and style it red so it is less likely to be mistaken for Save.

## 0.1.34

- Update details modal: load the full `CHANGELOG.md` from the GitHub release tag instead of the installed copy, so skipped versions (e.g. 0.1.32–0.1.33) appear before you update.

## 0.1.33

- Visa minor child birthdates: always format contract dates as `d-M-Y`, parsing EPO `DD/MM/YYYY` correctly instead of relying on `strtotime()`.

## 0.1.32

- Fix update details modal: show the offered release changelog from GitHub when the installed plugin does not include that version yet.

## 0.1.31

- Visa `additional_applicants` textarea: put Primary Applicant first; show the Additional Applicant's header only when there are additional adults or minor children.
- Firma recipient address: use empty strings instead of `N/A` when optional billing fields are missing.

## 0.1.30

- Switch the GitHub updater to public releases: hardcoded `unostar/unoSignature`, no token required.
- Remove the Plugin updates (GitHub) section from Settings; drop stored GitHub credentials on upgrade.

## 0.1.29

- Restructure the GitHub repository to plugin-only files (clean public layout).
- Inline release automation in GitHub Actions; remove the `scripts/` folder from the repo tree.

## 0.1.28

- Redesign the SVG plugin icon: contract sheet, signature stroke, and verified seal on an indigo background.

## 0.1.27

- Replace plugin PNG icons with a single SVG icon: document, signature, and signed badge on an indigo background.
- Drop PNG icon assets; WordPress update UI uses the SVG only.

## 0.1.26

- Regenerate plugin icons with a transparent PNG background so rounded corners no longer show black edges in the WordPress admin UI.
- Add an SVG plugin icon for sharper rendering on update screens.

## 0.1.25

- Fix duplicate View details link on the Plugins screen (WordPress already adds one via the update API).
- Render plugin description HTML correctly in the details modal instead of showing escaped tags.

## 0.1.24

- Add plugin icon (128px and 256px) for the WordPress plugins list and update details modal.
- Drive release versions from the top `CHANGELOG.md` entry instead of auto-bumping the plugin header, so release numbers and notes stay in sync.

## 0.1.23

- Load WooCommerce product categories for signing rules with an unfiltered WordPress term query when WPML is active, so RU and EN categories are visible together in the admin selector.

## 0.1.21

- List all WooCommerce product categories (all WPML languages) in signing agreement rules; keep saved slugs when switching admin language.
- Remove unused `state` field from visa EPO adult contact parsing; EPO uses `city_region` and postcode only.

## 0.1.20

- Add visa EPO parser and text builder; visa_services checkout sends Firma read-only textarea overrides from cart contact blocks.
- Detect visa contact blocks by `firma_*` cssclass only; ignore questionnaire and EPO toggle classes.
- Track visa project docs in git (`.agent.md`, `assets/visa/README.md`, conversation history).

## 0.1.19

- Move visa Firma textarea field UUIDs into each Signing agreement rule row (per template).
- Remove separate Visa service agreement settings section and wp-config overrides for field UUIDs.

## 0.1.17

- Add Visa service agreement settings for three Firma textarea field UUIDs (additional applicants, representative, sponsor).
- Expose `Config::get_visa_firma_fields()` and `Config::is_visa_agreement_group()` for upcoming visa checkout flow.
- No hardcoded field UUIDs in plugin code; values come from admin settings or optional wp-config overrides.

## 0.1.16

- Add View details link on the Plugins screen with standard WordPress plugin information modal.
- Rewrite plugin description to reflect firma.dev API integration and configurable contract workflows.

## 0.1.15

- Move Firma debug and test mode settings below signing agreement rules.
- Render plugin update changelog in standard WordPress HTML format from CHANGELOG.md.

## 0.1.14

- Restore white card layout for signing rules with collapsible details panels.
- Add admin-only rule name field for clearer rule identification in settings.

## 0.1.13

- Rework signing agreement rules UI with native WP details panels and form-table layout.
- Narrow settings block to 480px and use standard buttons with fit-content select2 tags.

## 0.1.11

- Fix product search in signing agreement rules with substring, SKU, and ID matching.
- Improve multi-select tag layout in agreement rules settings.

## 0.1.10

- Publish GitHub Release notes from `CHANGELOG.md` instead of generic automated text.

## 0.1.9

- Allow saving an empty signing rules list and fully removing the last rule.
- Drop browser-required validation on template ID; empty rows are ignored on save.

## 0.1.8

- Redesigned signing agreement rules UI as compact vertical cards.
- Removed hardcoded legacy defaults; all configuration now comes from plugin settings.
- Added wp-config.php constant overrides with priority over saved options.
- Migrated old flat template ID settings into template_map rows on upgrade.

## 0.1.7

- Moved signing agreement rules (products, categories, templates) to Settings → unoSignature admin UI.
- Replaced hardcoded template map with configurable repeater using WooCommerce product search.

## 0.1.6

- Added Firma test API key and test mode toggle in plugin settings.
- Added local dev scripts for Firma create-request and fake-webhook flows.
- Report WordPress compatibility in private update metadata.

## 0.1.5

- Collapsed GitHub updater settings behind a closed details panel.

## 0.1.4

- Masked Firma API key and webhook secret in settings like the GitHub token.

## 0.1.2

- Renamed checkout helper functions from `unosignature_*` to `uno_*`.
- Switched plugin text domain from `reality-maker` to `unosignature`.

## 0.1.1

- Added automated GitHub Releases packaging for the installable plugin ZIP.
- Added private release update support for WordPress sites.
- Added settings screen for provider and updater configuration.
- Ported the initial WooCommerce checkout signature flow into the plugin structure.

## 0.1.0

- Initial unoSignature plugin scaffold.
