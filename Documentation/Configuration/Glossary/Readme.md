# Glossary support

## Glossary mode per site

- **Automatic** respects the saved legacy WebVision setting while `deepltranslate_glossary` is active. When the extension is inactive, it uses AutoTranslate glossaries.
- **AutoTranslate** uses published glossaries from the page tree and the site's global glossaries.
- **DeepL Translate (Glossary)** uses the extension developed by web-vision. If the extension is inactive, the option is marked accordingly and translations run without a glossary until the extension is active again.
- **Off** disables glossary usage for the site.

After updating the extension, apply the TYPO3 database schema changes. In Automatic mode, sites with the legacy setting enabled continue to use their WebVision dictionaries. Sites with WebVision active and the legacy setting off continue to translate without a glossary. Use **Glossary mode** in the site configuration to change this behavior.

## Backend views

Use the menu in the top left of **Web > Glossaries** to switch views. Reload, bookmarks and shared links keep the current view, page and glossary.

- **Glossaries** opens by default. Edit terms here, then select **Synchronize** to review changes.
- **Synchronization** shows the comparison and publication controls allowed by the backend user’s permissions. Expand **Publication preview** for the affected page contexts and dictionaries. Only this view contacts the DeepL glossary API. After publication, the selected glossary stays open in Synchronization so you can see the result.
- **Effective terminology** shows the published AutoTranslate terms for the selected page and target language. **Local** includes glossaries assigned directly to the page. **Inherited** terms come from the parent pages up to the site root. **Global** identifies shared glossaries. The IDs link to the glossary record and its storage page. If the site uses a different glossary mode, these terms are a preview.

## Editor permissions

Grant access to **Web > Glossaries** and the relevant glossary tables in the TYPO3 backend group. Editors with read access can open **Effective terminology** for their pages and target languages. The view indicates when terms from inaccessible glossaries are hidden.

Under the backend group’s **Custom options**, grant the following permissions separately in **AutoTranslate glossaries**.

- **Publish AutoTranslate glossaries** allows publication, including ordinary preparation of dictionaries for the provider. Editors need write access to the glossary and edit permissions for the affected site roots and all pages that inherit the glossary, including hidden pages. Inheritance ends at a nested site root. Target language and glossary read permissions also apply.
- **Synchronize linked DeepL dictionaries** lets editors compare and repair a linked dictionary using the published terms. With both permissions, they can also synchronize and publish a draft. AutoTranslate limits this action to an existing link that covers the affected contexts. A dictionary shared with contexts outside that selection requires an administrator.

The same publication permission and scope apply when hiding, showing, moving, deleting or restoring a published glossary record. A copy starts as a draft. The DeepL account inventory and WebVision replacement, including resuming or restoring it, are administrator actions.

For sites that use AutoTranslate glossaries with DeepL, AutoTranslate prepares any newly effective dictionary before saving a glossary's visibility or placement change. If DeepL cannot prepare the dictionary, the change is blocked.

## AutoTranslate glossaries

1. In **Web > Glossaries**, choose a page or sysfolder and create a glossary. Select its **Source language** and **Target language** once, then add the source and target text for each term. The selectors show flags and list the languages of the relevant site tree above the other TYPO3 languages. A saved language remains selectable after it is removed from the site configuration. In the Site configuration, set an explicit translation source and the target languages.
2. Select a glossary at the top of the module. Its terms load automatically. Enter the source term and its translation in the first table row, then choose **Add term**. Select **Edit** on an existing row to edit it in place. The **Hidden** switch in an editable row takes effect when you save the row. The switch in a regular row saves to the draft immediately. **Remove** asks for confirmation in the same row.

3. Set the site's glossary mode to **AutoTranslate**. Publish the glossary in the module with the publication permission. The CLI also offers a preview and publication.

   ```bash
   vendor/bin/typo3 autotranslate:glossary:publish --glossary=42 --dry-run
   vendor/bin/typo3 autotranslate:glossary:publish --glossary=42
   ```

4. Glossaries on the site root apply throughout that site. A glossary on a section page applies to it and to its descendants. The closest definition wins for the same source term and language pair. Use **Additional AutoTranslate glossaries** in the page properties to reference an allowed glossary stored in a separate folder.

Use one glossary per language pair. Changes to its pair take effect for all terms at the next publication. Older AutoTranslate glossaries with a single pair stored per term adopt that pair on publication. Older glossaries containing several pairs retain their existing terms. Create a separate glossary per pair when reorganizing them.

For terminology shared by multiple sites, mark the glossary **Global** and enter its record ID in **Global AutoTranslate glossaries** in each site's configuration. Each site uses its own language configuration and translation credentials. Terms in the rootline can override global terms. For nested sites, inheritance ends at the nested site's root.

Publishing prepares dictionaries for sites that use AutoTranslate glossaries. When you enable that mode in Site Configuration, AutoTranslate prepares the published dictionaries before saving. On live pages, editing **Additional AutoTranslate glossaries** or moving a page to another branch prepares the resulting dictionaries before the change takes effect. The module also checks the remaining dictionaries before applying a change to the visibility or placement of a published glossary.

### Other translation providers

Glossary entries and inheritance are provider-independent. The built-in DeepL provider publishes a combined dictionary through the DeepL glossary API and sends its ID with the translation. A custom provider can implement `TerminologyTranslationProviderInterface` to receive the same combined terms and prepare an external dictionary or use the terms within a request. If the selected provider lacks this capability for a translation with applicable terms, AutoTranslate reports a configuration error.

### Compare and synchronize with DeepL

Select an AutoTranslate glossary in **Web > Glossaries** and click **Synchronize** with the corresponding permission. The module automatically compares an unambiguous dictionary and glossary, using the existing link if available. Administrators can expand **DeepL account** to list the glossaries visible to the site's API key. A glossary counts as one resource and can hold several directed dictionaries, for example EN → DE and DE → EN. DeepL does not include the account's glossary limit in this list. HTTP 456 during creation can indicate that the glossary quota is full. See [DeepL API error handling](https://developers.deepl.com/docs/best-practices/error-handling).

For an existing publication, AutoTranslate checks the saved draft against the published terms and checks the local DeepL binding for the checksum of each effective dictionary. It highlights **Synchronize** when changes or missing bindings require attention. Open the comparison to verify the entries currently stored at DeepL. The confirmation synchronizes and publishes the draft in one step. The account view also offers publication with a new DeepL glossary when a separate dictionary is needed.

Select the effective AutoTranslate dictionary and an existing DeepL glossary, then compare their entries. AutoTranslate includes inherited and global terms in the comparison. If the entries match, you can publish using the existing dictionary. If they differ, review the changes and explicitly confirm synchronization and publication. For a glossary already managed by AutoTranslate, DeepL replaces or adds the selected language pair under the same glossary ID. Applications sharing that dictionary will use the synchronized terms. AutoTranslate blocks changes when another page context still needs different entries in the same dictionary or a shared link would push a site beyond DeepL's five-glossary limit. Additional combinations in the publication are prepared through the standard publication flow.

The comparison prefers an existing exact regional dictionary, such as EN → DE-CH, and falls back to a base dictionary such as EN → DE. A glossary directly assigned to a site language outside an editor's scope can only be synchronized by an administrator.

For a glossary linked to **DeepL Translate (Glossary)**, confirm **Replace WebVision glossary and publish** to delete the old DeepL glossary and create a replacement. AutoTranslate backs up all original dictionaries before deletion and copies the other language pairs into the replacement. If DeepL rejects the entries, correct them in **Glossaries** and choose **Resume DeepL replacement** in **Synchronization**. You can also choose **Restore original DeepL glossary** to recreate the dictionaries from the backup without publishing the draft. Both replacement and restoration create a new DeepL glossary ID. Reconnect any WebVision records or other applications that use the old ID. If DeepL cannot confirm creation, resume the same operation to check for the new glossary before retrying.

When the old glossary is selected under **Existing DeepL glossaries** in Site Configuration, AutoTranslate lists the affected sites and languages and blocks replacement. Update those selections before replacing the glossary. After replacement, you can select the new glossary ID in Site Configuration.

If a linked glossary is deleted directly at DeepL, **Synchronization** detects the missing ID. Choose **Publish glossary again** or compare and reuse another glossary in the account.

## WebVision integration

Requirements for using WebVision glossaries directly:

- Install and configure `deepltranslate_core` and `deepltranslate_glossary`.
- Create the glossary in a sysfolder inside the same site tree as the translated page.
- Configure `deeplSourceLang` on the default site language.
- Configure `deeplTargetLang` on every target site language.
- Select **DeepL Translate (Glossary)** as the **Glossary mode** in the site configuration.
- Synchronize the glossary with DeepL.

DeepL glossaries require both a source and a target language. If the default site language has no `deeplSourceLang`, AutoTranslate cannot attach a glossary to the translation request.

### Language codes

`deepltranslate_glossary` stores glossary language values as lowercase language codes. Target languages are stored without regional variants, for example `en` instead of `EN-GB` or `EN-US`.

Current AutoTranslate versions normalize the configured DeepL language codes before querying the glossary table. If a glossary is still not found, check that the local `source_lang` and `target_lang` values match the expected source and target language pair.

### Troubleshooting

If glossary terms are not applied, check the following:

- The glossary sysfolder is below the same site root as the translated record.
- The glossary was synchronized after editing the glossary entries.
- The glossary is marked as ready in DeepL.
- The local `tx_deepltranslate_glossary` row has `glossary_ready = 1`.
- The local `glossary_id` still exists in the connected DeepL account.
- The source and target language values in the database match the site language configuration after normalization.

Useful database check:

```sql
SELECT uid, pid, glossary_id, glossary_ready, source_lang, target_lang, glossary_lastsync
FROM tx_deepltranslate_glossary
ORDER BY uid DESC;
```

If `glossary_ready` is `0`, the glossary exists locally but DeepL has not marked it as usable yet. Re-synchronize the glossary and check the glossary directly in the DeepL account.

With DeepL Free/API test accounts, stale synced glossaries or account limits can interfere when testing multiple language combinations. If the local state looks correct but DeepL does not apply the expected glossary, delete stale test glossaries in the DeepL account and synchronize again.
