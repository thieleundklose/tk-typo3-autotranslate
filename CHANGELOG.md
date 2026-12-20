# Changelog

## [3.8.0] - 2026-12-20

### Feature
- Allow configured root-level records, such as system categories, to be translated when saving them in a single-site installation. Thanks to magicsunday ([PR #173](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/173)).
- Added a batch mode that creates missing translations and preserves existing ones. Thanks to CybotTM ([PR #176](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/176)).

### Fixes
- Registered the AutoTranslate JavaScript module with the TYPO3 backend context menu so it can load the translation dialog callback on TYPO3 13.
- Removed Site TCA deprecation warnings by using named keys for language options and toggles. Existing language codes and defaults are preserved.
- Resolved the `ext_emconf.php` deprecation on TYPO3 14 by declaring the version and bundled packages in `composer.json`. The release version is maintained only in `composer.json`. Classic installations on TYPO3 12 and 13 continue to use `ext_emconf.php`, which reads the version from the manifest in a checkout. The TER build writes the same version into a standalone `ext_emconf.php` in the archive.
- Preserve manually corrected translations on inline child records when their source text is unchanged during a parent record save, including when the child form is collapsed. Thanks to magicsunday ([PR #172](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/172)).

### Compatibility
- Added PHP 8.6 tests for TYPO3 13.4 and 14.3 in the development repository. The full test matrix passed on TYPO3 12.4, 13.4, and 14.3.

## [3.7.0] - 2026-12-15

### Feature
- Added the `translationProviderClass` setting and an interface for custom translation providers. Providers supply their own languages and credentials and can translate records, rich text and file metadata. DeepL remains the default with its existing API key and quota checks.
- Added optional glossary support for custom providers and separated their translation and language caches by provider class and profile.

### Changes
- Renamed the site language palette to **Language Settings Autotranslate** and made the shared file metadata and batch translation labels provider-neutral.

### Compatibility
- Existing site language keys, DeepL cache entries, and SDK-based cache and glossary calls remain supported.

### Fixes
- Refresh the reference index for localized file references and invalidate cached rootlines for the affected pages, including the former owner when a reference moves. Synchronize file reference visibility when the localized relation field uses `parent`, including TYPO3's implicit default, thanks to zottermedia-dk ([Issue #184](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/184)).
- Preserve file metadata inheritance when translating nullable file reference fields. A reference with a `NULL` source value no longer gets an empty override, while an explicitly empty source value still clears the translated field, thanks to matin73 ([Issue #180](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/180)).
- Show only the source of the DeepL API key in Site Configuration and the batch dialog, using the site root page for site-specific keys. Redact the key if a validation error includes it, thanks to magicsunday ([Issue #171](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/171)).
- Reuse cached DeepL translations even when the quota is exhausted. When a cache miss requires a DeepL request, check the quota before creating a new localization, including for inline children of already translated records. If quota is exhausted, a later save can retry all configured fields ([Issue #164](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/164)).
- Added a TER ZIP build that includes the bundled DeepL and HTTP Discovery namespaces in the archive manifest to fix `Class "DeepL\Translator" not found` after a Classic mode installation.
- Included the multipart stream builder namespace and the release version and bundled package metadata required by TYPO3 14.2 in Classic mode.
- Processed parent records before their inline children so newly localized children receive a full translation and stay linked to the translated parent. Tables configured in both `additionalTables` and `additionalReferenceTables` now translate each field at most once per target language in the same run ([Issue #170](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/170)).
- Inline translation now respects the parent table and match fields from TCA. This prevents records from another parent table or inline field from being translated or reassigned with the current parent.
- Preserve the activation switch and target-language field in Site Configuration for tables listed in both `additionalTables` and `additionalReferenceTables`.

### Documentation
- Clarified how `additionalTables` and `additionalReferenceTables` work together, including target languages, exclusion settings, and inline children that are not submitted when saving the parent.

## [3.6.0] - 2026-10-10

### Feature
- Added an opt-in site setting to update existing translated page slugs through TYPO3's DataHandler when translated slug source fields change, allowing EXT:redirects to update same-language subpage paths.
- The same setting now regenerates the source page slug after a title change even without selected target languages, before updating any translated slugs.
- Batch and manual full page translations also regenerate the source slug before updating translated page slugs.
- Added `autotranslate:slugs:repair` to regenerate default-language page slugs and repair stale translated parent paths, with page IDs, target languages, descendant levels, and a dry-run option.
- Registered `tx_autotranslate_log` for TYPO3's Table garbage collection Scheduler task, so administrators can choose a log retention period without a separate command.

### Fixes
- Prevented sessionless CLI DataHandler saves from failing when automatic translation reports an error or skips a record. Flash messages are no longer enqueued in CLI requests, while the hook logs errors, warnings and skipped results with record context, thanks to CybotTM ([Issue #165](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/165)).
- Routed DataHandler hook diagnostics to `tx_autotranslate_log` so they appear alongside the extension's existing logs and follow the same retention policy.
- Batch runs now treat both `NULL` and an empty string in `tx_autotranslate_batch_item.error` as no error, so eligible items are no longer skipped with "No translation to run!". New backend items default to an empty error string, and existing `NULL` values can be read safely, thanks to xerc ([Issue #162](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/162)).

### Upgrade Notes
- Flush TYPO3 caches after deployment so the updated DataHandler logger configuration is loaded. Apply TYPO3's database schema update to add the index on `tx_autotranslate_log.time_micro`. Existing log entries need no data migration. An existing all-tables garbage collection task will delete entries older than 180 days on its next run.
- Existing due batch items with `error IS NULL` may be processed by the next batch run if they meet the other selection criteria; they need no data migration.

## [3.5.0] - 2026-09-06

### Fixes
- Preserved existing `l10n_state` entries when automatic translations update localized records, so fields manually switched to "Custom value" remain decoupled and are not overwritten by subsequent source-record saves, thanks to febuchner ([Issue #158](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/158)).

### Compatibility
- Modernized extension-owned TCA definitions to use associative item arrays and the dedicated `datetime` type, removing the corresponding TYPO3 v13 and v14 deprecations without changing the stored data or backend behavior.
- Replaced the deprecated custom `logTable` option of TYPO3's `DatabaseWriter` with an extension-specific writer that continues to persist AutoTranslate records in `tx_autotranslate_log` across TYPO3 v12-v14.
- Added repeatable compatibility-matrix coverage for TYPO3 12.4 on PHP 8.1-8.4 and TYPO3 13.4 and 14.3 on PHP 8.2-8.5, including unit tests, functional tests and PHP linting.
- Excluded generated runtime files from PHP linting so repeated matrix runs inspect only extension source and test files.

## [3.4.0] - 2026-08-30

### Feature
- Enhanced translation result handling and diagnostics ([Issue #156](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/156)):
- Batch translations now distinguish successful translations, expected no-op results, configuration warnings and actual errors.
- Backend editors receive clear Notice, Warning or Error messages, and complete batch errors are displayed below the affected table entry.
- Multi-language translations continue with the remaining target languages if one language fails. Successful translations are retained while partial failures are reported as Errors.
- DeepL target-language mappings are validated before localized records are created, and `autotranslate_last` is only updated after an actual field translation.
- CLI batch runs log the context and result of every processed item, including detailed failure information.
- Successfully processed recurring items remain highlighted until their next execution is due, with status badges that remain readable on every table background.

### Fixes
- Fixed error log messages being suppressed when debug mode is disabled. DeepL API key and quota failures are now always logged with the correct error level, while Notice, Warning and detailed translation messages remain controlled by the debug setting and the backend log view visually distinguishes debug, info, notice, warning and error entries ([Issue #157](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/157)).

## [3.3.0] - 2026-08-09

### Feature
- Added a PSR-14 `AfterTranslateEvent` that allows projects to post-process translated record columns before AutoTranslate persists them, enabling custom cleanup such as normalizing translated table separator characters, thanks to saneinsane ([Issue #95](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/95)).
- Added optional global `sys_file_metadata` translation for configured FAL metadata fields such as `alternative`, `title` and `description`, using an explicit TYPO3 language UID to DeepL language code mapping because file metadata is not bound to a single site ([Issue #73](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/73)).

## [3.2.2] - 2026-07-22

### Feature
- Passed the TYPO3 HTTP proxy configuration to the DeepL API client so installations behind an outbound proxy can validate API keys, load languages, synchronize glossaries, and translate content, thanks to trokohl ([Issue #114](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/114)).

### Fixes
- Fixed FlexForm translation for configured TCA `type=flex` fields, including custom flex columns beyond `pi_flexform`; FlexForm child fields with TCA `input` and `text` configs are translated, richtext-enabled `text` fields are sent as HTML, while link, check and other non-text fields are skipped, thanks to Thomas Rokohl / trokohl ([Issue #148](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/148)).

## [3.2.1] - 2026-07-17

### Fixes
- Cleared translated text fields when the corresponding source field is emptied, so removing content such as `bodytext` in the default language also removes the stale value from existing localized records, thanks to format-gmbh ([Issue #118](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/118)).
- Fixed experimental `pi_flexform` translation so translatable `settings.*` FlexForm values are passed to richtext detection with their string field index instead of a numeric array key, preventing a TypeError during translation, thanks to PeGuIwelt ([Pull request #141](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/141)).
- Fixed DeepL source and target language resolution when TYPO3 site configuration stores `languageId` values as strings, preventing strict comparisons from skipping configured languages, thanks to magicsunday ([Pull request #142](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/142)).
- Fixed generated Page TSconfig conditions for site-specific `autotranslate_languages` defaults by using `site("rootPageId")` instead of rootline-based tree checks, thanks to magicsunday ([Issue #127](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/127) / [Pull request #143](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/143)).
- Restricted hidden/disabled state mirroring for localized inline and file reference records to newly created localizations, so existing translated references keep editor-managed visibility and missing source records no longer force them visible, thanks to magicsunday ([Pull request #144](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/144)).

### Documentation
- Added documentation for excluding individual records from automatic translation, configuring additional record versus relation tables, copying fields without translation, and troubleshooting DeepL glossary synchronization including the `glossary_ready` database state.

## [3.2.0] - 2026-07-16

### Fixes
- Skipped direct and batch translations for records that no longer exist, preventing stale queue entries or deleted batch records from triggering null record access warnings and aborting batch runs, and added functional coverage for the regression, thanks to magicsunday ([Issue #109](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/109) / [Pull request #110](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/110)).
- Fixed cached DeepL translation roundtrips so restored cache entries are real `TextResult` instances and are no longer serialized back to `null`, preventing cached translations from being lost, thanks to magicsunday ([Pull request #111](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/111)).
- Preserved the disabled/hidden state when localized inline or file reference records are re-linked to translated parent records, so hidden source references no longer become visible in translations, thanks to magicsunday ([Pull request #121](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/121)).
- Fixed a TYPO3 v13 translation error in localized reference lookup by removing an obsolete TYPO3 v11 query execution switch from the v3 code path.
- Removed an unconditional CLI status line from the batch translation command to prevent cron jobs from sending unnecessary output mails, thanks to Johannes ([Pull request #117](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/117)).
- Fixed richtext field detection to also accept integer truthy `enableRichtext` TCA values, preventing translated richtext content from getting broken HTML tags, thanks to schugabe ([Pull request #116](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/116)).

## [3.1.1] - 2026-07-14

### Fixes
- Fixed glossary lookup for DeepL site language codes with uppercase or regional variants such as `EN`, `EN-GB`, `EN_US`, `DE-AT`, and `DE-CH`, so synchronized `deepltranslate-glossary` entries are found reliably, thanks to Tobias Hein ([Pull request #134](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/134)).
- Fixed unnecessary DeepL translation requests on automatic DataHandler updates that only change unrelated fields such as `hidden`, `starttime`, `endtime`, or a content header while leaving image/file reference fields untouched, while keeping full translation for manual triggers and newly created localizations, thanks to magicsunday ([Pull request #122](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/122)).

## [3.1.0] - 2026-07-12

### Features
- Added recursive localization and translation for configured relation tables. Nested inline/reference records are now localized with their translated parent record and their configured text fields are translated as part of the same run.
- Added site configuration fields for configured relation tables only when matching translatable text fields or file reference fields exist in TCA.

### Fixes
- Fixed additional relation table handling so existing localized child records are reused, re-linked to the localized parent record, and updated with their translation source fields instead of creating duplicate or orphaned relation records.
- Fixed batch translation work detection to include nested relation tables, so parent records with translatable child content are no longer skipped when the parent itself has no text fields to translate.
- Fixed text field filtering so only supported TCA `input` and `text` values are sent to DeepL, preventing numeric and non-text values from being translated accidentally.
- Fixed site configuration defaults so configured relation tables do not require their own enable checkbox before their text and file reference fields can be used.
- Fixed file reference field detection for modern TYPO3 `type=file` TCA fields on configured relation tables, so Content Blocks collection tables can expose and translate nested file reference fields such as image relations.

### Upgrade Notes
- No configuration key was renamed. The extension setting `additionalReferenceTables` remains compatible, but its visible label now says "Additional supported relation tables" because the setting covers inline/reference child tables, not only file references.
- Existing site configurations should be reviewed if numeric fields were listed as translatable text fields; these values are now ignored intentionally.

## [3.0.2] - 2026-07-06

### Fixes
- Deferred the DeepL API key usage check until a translation is actually attempted, while still validating the key before creating localized records. This avoids unnecessary usage endpoint calls for saves without translatable content and prevents empty localized records when the configured DeepL key is invalid or exhausted.
- Fixed the CLI batch translation summary to report failed translations based on the number of processed queue items instead of the requested run limit, thanks to xerc ([Pull request #105](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/105)).

## [3.0.1] - 2026-07-05

### Fixes
- Fixed recursive queue filtering in the batch translation backend module so the selected recursion scope is applied reliably again in the TYPO3 v12, v13, and v14 module variants.
- Fixed creation of batch translation queue items in the backend module across TYPO3 v12, v13, and v14, including compatible handling of the scheduled translation date field and stable submission of the selected page context.

## [3.0.0] - 2026-06-04

### Breaking Changes
- Dropped TYPO3 v11 support. The extension now supports TYPO3 v12 and v13 only.
- Raised the supported PHP range to 8.1.0 - 8.4.99.

### Refactor
- Consolidated the backend context menu integration into a single `AutotranslateItemProvider` with shared JS callback handling.
- Kept a TYPO3 v12 legacy callback-module path for backward compatibility while TYPO3 v13+ uses the modern module alias.
- Added guard rails so the context menu entry only appears for source-language records, enabled tables, and sites with available target languages.

## [2.6.3] - 2026-07-06

### Fixes
- Deferred the DeepL API key usage check until a translation is actually attempted, while still validating the key before creating localized records. This avoids unnecessary usage endpoint calls for saves without translatable content and prevents empty localized records when the configured DeepL key is invalid or exhausted.
- Fixed the CLI batch translation summary to report failed translations based on the number of processed queue items instead of the requested run limit, thanks to xerc ([Pull request #105](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/105)).

## [2.6.2] - 2026-07-05

### Fixes
- Fixed slug generation to respect excluded slug fields and guard missing `eval` configuration, preventing PHP warnings during localization, thanks to xerc and magicsunday ([Issue #108](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/108) / [Pull request #112](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/112)).
- Restored and stabilized recursive queue filtering in the batch translation module across TYPO3 v11, v12, and v13, including a dedicated recursion selector and clearer empty-state feedback when no queue entries exist for the selected page scope.

## [2.6.1] - 2026-06-14

### Fixes
- Fixed a fatal error with `deepltranslate-core` 6.x by extending the XClass configuration to implement the additional `ConfigurationInterface` methods introduced in the newer core version. This restores compatibility with `deepltranslate-glossary` 6.x and prevents backend/frontend crashes on page load, thanks to Tobias Hein ([Pull request #133](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/133)).

## [2.6.0] - 2026-05-31

### Features
- Added backend triggers for autotranslating a single record, including a TYPO3 list module action with target language selection in a modal dialog and context menu entries in backend record and page menus. The context menu integration is available in TYPO3 v12 and newer; TYPO3 v11 does not support it.

### Fixes
- Fixed batch translation handling for translated MM/select relations so localized records are linked correctly instead of keeping obsolete default-language references.
- Fixed site configuration handling so disabled tables are no longer localized or remapped by accident during batch translation.
- Fixed reference synchronization for localized relations to respect whether a table is enabled in the current site configuration.
- Fixed an unnecessary flash message during page save when autotranslate is installed but no translation targets or languages are configured for the site.
- Fixed DeepL rate-limit handling so temporary `429 Too many requests` responses are no longer reported as an invalid API key.
- Cached DeepL API usage validation per request to avoid calling `getUsage()` for every translated record in a batch run.
- Improved DeepL error messaging so temporary API overload is surfaced as a warning instead of stopping the translation flow with a misleading key validation error.

### Stabilizations
- Improved relation remapping for translated records with `MM` and `MM_opposite_field` usage in TYPO3 v12/v13 setups.
- Added safer guards around translation of additional tables and their reference fields.

## [2.5.1] - 2026-02-08

### Fixes
- Fixed: The `autotranslate_languages` field was accidentally removed from the database, which prevented content elements from being translated.

## [2.5.0] - 2026-01-17

### Features
- Added comprehensive support for relation tables including ContentBlocks collections, `sys_file_reference`, and custom inline relations
- Autotranslate fields now available on all page doctypes (Standard, External URL, Shortcut, etc.)

## [2.4.1] - 2025-12-29

### Fixes
- Compatibility and security, thanks to Sebastian Mendel ([Pull request #97](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/97)).
- Improved cache serialization to preserve array indices and prevent data corruption when mixing cached and fresh translations.
- Added defensive null checks in translation pipeline to prevent str_replace() errors with null values, thanks to Rainer Becker ([Issue #94](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/94)).

## [2.4.0] - 2025-10-12

### Features
- Use caching to save quota and speed up translations ([Issue #55](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/55)).

## [2.3.3] - 2025-10-08

### Fixes
- Corrected translation logic for handling with l10n_state fields, thanks to Rico Sonntag ([Issue #89](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/89)).
- Drop duplicate assignment, thanks to Rico Sonntag ([Pull request #88](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/88)).
- Determination of the API key in the hook in CLI mode corrected, tanks to Richard Krikler ([Pull request #86](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/86)).

## [2.3.2] - 2025-10-05

### Fixes
- Content can be created in free mode without being automatically translated into other languages, thanks to Michael Henke and Wolfgang Wagner([Issue #69](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/69)).

## [2.3.1] - 2025-07-23

### Stabilizations
- The DeepL source and target languages are now cached using the TYPO3 Cache Framework (“Autotranslate” cache), which ensures automatic cleanup when clearing the cache and no duplicate cache/data directories.

## [2.3.0] - 2025-07-18

### Features
- Log output and options for deleting logs in the backend module, log deactivation possible in the extension settings

## [2.2.5] - 2025-07-15

### Fixes
- (Un)Check all button is not working in TYPO3 v13, thanks to Rainer Becker ([Issue #57](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/57))
- Missing required dependency php-http/discovery causes fatal error in non-Composer TYPO3 installation, thanks to Andrew ([Issue #72](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/72))

## [2.2.4] - 2025-07-14

### Fixes
- Translation of the field title of pages and header of content elements: & becomes &amp;, thanks to Andreas Kessel ([Issue #49](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/49))
- $localizedUid being null during record localization, thanks to Andreas Kessel ([Issue #39](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/39))
- Optimization for determining the page ID due to php variable type check error, thanks to tot-bittner ([Issue #67](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/67))

## [2.2.3] - 2025-06-19

### Stabilizations
- Added index for big page trees like 1000+ pages, thanks to Thomas Schöne ([Issue #64](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/64) / [Pull request #63](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/63))

## [2.2.2] - 2025-06-14

### Fixes
- TypeError on HTML Attribute detection, thanks to Wolfgang Wagner ([Issue #60](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/60))

## [2.2.1] - 2025-06-09

### Fixes
- Backend authentication for CLI execution of batch translation to use the data handler to localize content elements

### Stabilizations
- API key check added to prevent site module breaks, the extension now provides feedback whether an API key is valid and whether the quota has been used up, thanks to Rainer Becker / saneinsane ([Issue #56](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/56))

### Features
- Show usage and quota in backend module, thanks to Rainer Becker / saneinsane ([Issue #54](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/54))

## [2.2.0] - 2025-06-04

### Features
- Added grid support for batch translations, thanks to Thomas Schöne ([Issue #42](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/42) / [Pull request #41](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/41))
- Preserve original values for specified fields in translated records, thanks to Thomas Schöne ([Issue #37](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/37) / [Pull request #36](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/36))
- Use PSR-14 event for TCA adjustments to avoid exceptions in production, thanks to Thomas Schöne ([Issue #47](https://github.com/thieleundklose/tk-typo3-autotranslate/issues/47) / [Pull request #46](https://github.com/thieleundklose/tk-typo3-autotranslate/pull/46))

## [2.1.3] - 2025-06-01

### Features
- Attribute translation for title tags of links in html content, thanks to t-bittner (Issue: https://github.com/thieleundklose/tk-typo3-autotranslate/issues/35)

### Stabilizations
- Remove deprecations
- Request processing of CLI queries for batch translations, thanks to bznovak (Issue: https://github.com/thieleundklose/tk-typo3-autotranslate/issues/40)

## [2.1.2] - 2025-04-13

### Fixes
- Stabilizations on TCA dependencies
- Support for 3rd party extensions with allowLanguageSynchronization like tt_address, thanks to Wolfgang Wagner (Issue: https://github.com/thieleundklose/tk-typo3-autotranslate/issues/26)

## [2.1.1] - 2025-03-25

### Fixes
- Keep line breaks in translations, thanks to Jahn Blechinger (Issue: https://github.com/thieleundklose/tk-typo3-autotranslate/issues/34)

## [2.1.0] - 2025-03-14

### Features
- Glossary support via compatibility with deepltranslate_glossary extension
- Possibility to define the DeepL API key globally for all sites in the extension configuration

### Fixes
- Stabilization backward compatibility
- Increased dependency on Official DeepL API version to support php 8.4

## [2.0.0] - 2025-02-27

### Added
- Editors can now also use BatchTranslation after approval via TYPO3 access rights
- PHP v8.4 support
- Update the DeepL PHP package for compatibility reasons

## [1.3.2] - 2025-02-26

### Fixes
- Add Missing BatchTranslation filename for usage in TYPO3 v13
- BatchTranslation created now with correct time offset from php / typo3 timezone settings

## [1.3.1] - 2025-02-20

### Fixes
- Handling of delete tca definition on additional tables
- Stabilizations, thanks to Rico Sonntag

## [1.3.0] - 2025-02-20

### Added
- Extension configuration to improve translation of 3rd party content (Check documentation for upgrade instructions)

## [1.2.3] - 2025-01-09

### Fixes
- Fixed: Empty database query caused SyntaxErrorException, thanks to Rico Sonntag

## [1.2.2] - 2024-10-27

### Fixes
- Stabilizations
- Fixed backend bugs when editing pages and content elements on pages without site configuration

## [1.2.1] - 2024-10-20

### Fixes
- Symfony command to perform a BatchTranslation in TYPO3 v13
- Number of translations per run limited to the maximum defined number

## [1.2.0] - 2024-10-15 (TYPO3 v13.4 LTS Release)

### Added
- Now with TYPO3 v13 support
- Compatibility of event listeners for PageTsConfig up to TYPO3 v13 established

## [1.1.1] - 2024-09-18

### Features
- Added the option to select a source language for DeepL translations in the page configuration. Otherwise, when translating individual words, the source language is often incorrectly recognized, thanks to Schorsch.

## [1.1.0] - 2024-09-09

### Features
- Added a new backend module "BatchTranslation", which enables automatic translation of pages and content elements. This feature streamlines the localization process, improving efficiency when managing multilingual content.
- Added a symfony command/scheduler task to process scheduled translations. This allows for automated handling of translations based on predefined plans, ensuring timely updates and improved workflow automation.

## [1.0.4] - 2024-05-22

### Fixes
- The news extension loaded condition did not work due to an incorrect extension key, thanks to SventB

## [1.0.3] - 2024-05-02

### Features
- Improved translations with tag_handling in DeepL

## [1.0.2] - 2024-04-21

### Fixes
- Bugfix a variable usage exception that was thrown caused by editing elements on the root page

## [1.0.1] - 2024-04-19

### Fixes
- Fixed Exception on DataHandler if no page or root page is selected

## [1.0.0] - 2024-03-22

### Fixes
- Translation mechanism restructured and errors in the translation process fixed

## [0.9.3] - 2024-02-26

### Fixes
- Fixed installation with Extension Manager from TER to use DeepL Vendor Files with TYPO3 autoloader (https://forge.typo3.org/issues/102443)
- PHP 8 bugfixes & translation stabilizations

## [0.9.2] - 2023-10-15

### Added
- TYPO3 v12 support

### Fixes
- Fixed field names in site configuration
- PHP 8 bugfixes & stabilizations
