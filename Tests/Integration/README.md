# Powermail regression test (#170)

This standalone DataHandler test needs a **development installation**, a configured
site and a Powermail storage page. It uses the installed TYPO3 version and the loaded
Autotranslate extension. It does not call DeepL: a Translator test double records
field translation attempts and returns deterministic text. Database changes are
rolled back, but auto-increment counters and TYPO3 cache/log side effects can remain.

Prerequisites:

- Powermail form/page/field tables have the Autotranslate columns.
- All three tables are enabled in site settings, with `title` configured as a text field.
- Site language 1 has a DeepL target language.
- The configured storage page belongs to that site.

Run in the development PHP container (defaults: root `/var/www/html`, storage PID 7):

```sh
TRANSLATION_TEST_MODE=both php packages/autotranslate_v2/Tests/Integration/PowermailTranslation.php
```

Repeat for `excluded`, `reference`, `existing`, `collapsed`, `main`, `main-existing`, `nested`, `languages`, and `disjoint`.
The `foreign-table-field` and `foreign-match-fields` cases check that only children
of the configured inline relation are translated and linked to the translated parent.
`TYPO3_TEST_ROOT` and `TRANSLATION_TEST_PID` override the installation path and PID.
The test alters table-role configuration only in its own PHP process.

The cases cover combined table roles, exclusion, stale exclusion on reference-only
records, first translation of existing originals, children absent from the submitted
datamap, and independent tables without recursive reference configuration. Each
case checks the translated parent relation, field-call counts and subsequent
individual/unchanged saves. Nested fields, standalone pages and a second language
selected only on the child are also covered. Reference-only children cannot translate
on their own save; a later parent run can pick up their changed content.

`make app-autotranslate-v2-test` in the development repository runs PHP lint and the
complete PHPUnit suite for all 13 configured TYPO3/PHP combinations. It does not
provision Powermail databases; run this integration test separately. The unit suite
covers run isolation, parent ordering/cycles, language-specific snapshots, field
coordination, and table-role exclusion semantics on every matrix combination.

For a later 3.x merge, carry over the hook, Translator, TranslationRun, regression
tests and documentation together. No database migration or new dependency is needed.
Run the 3.x matrix separately before releasing that branch.

A merge rehearsal against the current 3.x tree finds an overlapping Hook
error-handling block after extracting the queue processor. Preserve the 3.x
`Throwable` handling when resolving that hunk; do not replace its existing
metadata/record safeguards with the 2.x versions. The Translator changes apply
to the current 3.x file without conflicts.
