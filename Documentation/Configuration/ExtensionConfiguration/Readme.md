# Extension Settings

Configure the translation provider, the DeepL API key for the default provider, and supported third-party content.

Use "Additional supported record tables" for regular records such as news or address records.
Use "Additional supported relation tables" for inline/reference child tables such as `sys_file_reference` or Mask item tables.
For nested Content Blocks collections, add the generated collection tables to "Additional supported relation tables".
If one of those relation tables contains file fields, the site configuration exposes a matching `FileReferences` field
where the file relation columns can be selected, for example `level_three_image`.

**After adding tables, a database compare must be performed using the install tool**

![DeepL](../../Images/ExtensionConfiguration.png)

## Detailed debug logging

Enable **Enable detailed debug logging for Autotranslate** (`general.debug`) to store detailed translation messages in the AutoTranslate log shown in the BatchTranslation backend module.

For detailed translation messages, the setting controls log persistence, not editor feedback:

| Message level | `general.debug = 0` | `general.debug = 1` | Backend flash message |
| --- | --- | --- | --- |
| Notice | Not written to the AutoTranslate log | Written to the AutoTranslate log | Shown when applicable |
| Warning | Not written to the AutoTranslate log | Written to the AutoTranslate log | Shown when applicable |
| Error | Always written | Always written | Shown when triggered from an interactive backend action |

Notices describe expected no-op situations, for example saving a record without changing a configured translation field. Warnings indicate a configuration condition that may need attention, for example selecting target languages while no translatable fields are configured. Errors indicate an actual failed translation, such as an invalid API key, missing target-language mapping or provider failure. With partial multi-language results, AutoTranslate keeps successful translations and reports each failed target language as an error.

Regular CLI item-processing status may still be written independently of detailed translation logging. Flash messages are never suppressed by the debug setting.

Automatic DataHandler hook outcomes are also logged independently of this setting so errors and skipped translations remain visible in sessionless CLI runs.

## Additional supported record tables

Use **Additional supported record tables** for records that can be translated directly, for example `tx_news_domain_model_news`.

These tables get the record-level AutoTranslate control fields:

- `autotranslate_exclude`
- `autotranslate_languages`
- `autotranslate_last`

## Additional supported relation tables

Use **Additional supported relation tables** for inline/reference child tables, for example `sys_file_reference`, Mask item tables or generated Content Blocks collection tables.

Relation tables are translated through their parent record. They only get `autotranslate_last`; record-level exclusion and language selection stay on the parent record.

## Fields copied without translation

The extension setting **Fields to be copied into translated records** copies configured field values from the source record to the localized record without sending them to the translation provider.

The default is:

```text
pi_flexform, hidden
```

Use this for fields that should stay synchronized but should not be translated, for example technical configuration fields or visibility flags.

## HTTP proxy for DeepL requests

AutoTranslate uses the TYPO3 HTTP proxy setting for DeepL API requests.

Configure the proxy in `system/additional.php`:

```php
$GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = 'https://user:pass@proxy.example.org:3128';
```

If the TYPO3 proxy setting is configured as an array, AutoTranslate uses the `https` proxy first and falls back to the `http` proxy:

```php
$GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = [
    'https' => 'https://user:pass@proxy.example.org:3128',
    'http' => 'http://user:pass@proxy.example.org:3128',
];
```

The proxy is used for API key validation, DeepL language loading, glossary access and translation requests.

## Translation provider

The optional `translationProviderClass` setting selects a translation provider for the installation. Leave it empty to use DeepL with the existing API key and usage settings.

To try a replacement, put a class implementing `ThieleUndKlose\Autotranslate\Translation\TranslationProviderInterface` in your extension, register it as a public service, and set its class name:

```yaml
services:
  Vendor\MyExtension\Translation\MyProvider:
    public: true
```

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass']
    = \Vendor\MyExtension\Translation\MyProvider::class;
```

The provider manages its own credentials. Return one `TranslatedText` per input in the input order, preserving tags and attributes for HTML requests. The provider supplies the language options for the site form. Keep the configured site language codes and file metadata mapping compatible with the selected provider.

Use the model or translation profile as the cache identifier. The cache also includes the provider class. Implement `GlossaryTranslationProviderInterface` if the provider can resolve the IDs stored by `deepltranslate_glossary` and apply the matching glossary. The DeepL provider supports this integration by default.

## Global file metadata translation

AutoTranslate can translate global FAL metadata records from `sys_file_metadata`.

This is intentionally configured in the extension settings instead of the site configuration, because FAL metadata belongs to files in storages and is not reliably bound to a single page tree or site.

### Enable file metadata translation

Enable **Enable file metadata translation** to allow automatic translation of default-language `sys_file_metadata` records. Clear the TYPO3 system cache after changing this setting so the autotranslate fields are updated in the metadata edit form.

Only records with `sys_language_uid = 0` trigger automatic translation. Localized metadata records keep their own values and do not trigger another translation run.

### File metadata fields to translate

Use **File metadata fields to translate** to define which `sys_file_metadata` fields are sent to the translation provider.

Default:

```text
alternative,title,description
```

Only TCA fields of type `input` and `text` are translated. Technical fields and unsupported field types are ignored.

### File metadata language mapping

Use **File metadata language mapping** to map TYPO3 `sys_language_uid` values to language codes supported by the translation provider.

The mapping must include language UID `0` for the source language.

```text
0=DE,1=EN-US,2=FR
```

AutoTranslate converts regional source codes such as `0=EN-US` or `0=PT-BR` to the base code `EN` or `PT`. Target languages can retain their regional codes.

In this example:

- `0=DE` means default `sys_file_metadata` records are sent to the provider as German source content.
- `1=EN-US` means localized metadata records with `sys_language_uid = 1` are translated to English (US).
- `2=FR` means localized metadata records with `sys_language_uid = 2` are translated to French.

If a selected target language has no mapping entry, AutoTranslate skips that language and writes a warning to the log when debug logging is enabled.

### File metadata default target languages

Use **File metadata default target languages** to preselect target languages for new default-language file metadata records.

Example:

```text
1,2
```

The values are TYPO3 language UIDs. Language UID `0` is ignored as a target.

Editors can still adjust the selected target languages in the file metadata edit form.

### Database fields

The feature adds AutoTranslate control fields to `sys_file_metadata`:

```sql
CREATE TABLE sys_file_metadata (
    autotranslate_exclude tinyint(4) DEFAULT '0' NOT NULL,
    autotranslate_languages varchar(255) DEFAULT NULL,
    autotranslate_last int(11) DEFAULT '0' NOT NULL,
);
```

Run the TYPO3 database compare after enabling or updating the extension.

### How to test

1. Configure a translation provider or set a global DeepL API key to use the default provider.
2. Enable file metadata translation.
3. Configure the language mapping, for example `0=DE,1=EN-US`.
4. Configure default target languages, for example `1`.
5. Open the TYPO3 Filelist module and edit a file metadata record in the default language.
6. Fill one of the configured fields, for example `alternative`.
7. Keep the target language selected and save the default metadata record.
8. Open the target language metadata record from the language dropdown in the Filelist module.
9. Check that the configured fields have been translated and `autotranslate_last` has been updated.

### Important: TYPO3 v12 and older

In older TYPO3 versions you have to provide the required fields for the 3rd party tables in your site package via ext_tables.sql.

## Example sql schema for additional tables

Except for tx_news_domain_model_news, here we already provide the sql schema.

```
CREATE TABLE tx_table_name (
    autotranslate_exclude tinyint(4) DEFAULT '0' NOT NULL,
    autotranslate_languages varchar(255) DEFAULT NULL,
    autotranslate_last int(11) DEFAULT '0' NOT NULL
);
```

## Example sql schema for relation tables

Except for sys_file_reference, here we already provide the sql schema.

```
CREATE TABLE tx_table_name_item (
    autotranslate_last int(11) DEFAULT '0' NOT NULL
);
```

> [!NOTE] If fields from third-party extensions that have allowLanguageSynchronization enabled (tt_address) are to be translated, the backend cache must be cleared once after editing the site configuration.
