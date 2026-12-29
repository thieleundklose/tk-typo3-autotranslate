# Site Configurations

The basic configuration must be done via **Site Management / Sites / Autotranslate**.

![DeepL](../../Images/SiteConfiguration.png)

### Language Settings Autotranslate

Select the source language for your site’s default language. If you leave it empty, the provider receives a request to detect the language from the source text.
![DeeplSourceLanguage](../../Images/DeeplSourceLanguage.png)

Select the target language for each site language you want to translate into. The configured translation provider supplies the language options.
![DeeplTargetLanguage](../../Images/DeeplTargetLanguage.png)

If glossary support is enabled, the source language must be configured explicitly. DeepL glossaries require both source and target languages.

With DeepL as the translation provider, save the source and target languages, then open the target language and select **Existing DeepL glossaries**. The list shows the glossaries available to this site's API key that contain a dictionary for the selected language pair. For a regional target such as German (Switzerland), the list also includes dictionaries for the base language. The selection applies to every page in the site for that target language. You can use those glossaries immediately.

AutoTranslate includes the published glossary effective for the page when the glossary mode is **AutoTranslate**, or the applicable WebVision glossary when the mode is **DeepL Translate (Glossary)**. Direct selections work even when **Automatic** leaves the WebVision glossary disabled. Set the mode to **Off** to disable all glossary use. DeepL accepts up to five distinct IDs per translation, including the glossary effective for the page. The site configuration and glossary publication check the combined selection. A missing dictionary stops translation for the affected language until you correct the selection.

### Translatable types

You can choose for which of the supported content types (pages, tt_content or additional tables configured in [extension settings](../ExtensionConfiguration/Readme.md)) the automatic translation should be active.

![checkbox](../../Images/TranslateableElement.png)

### Example configuration for page

In the example, translations for pages are active. The title of the pages and files of the Media type is translated into German and French.

![ExamplePage.png](../../Images/ExamplePage.png)

### Glossary support

Choose **Automatic**, **AutoTranslate**, **DeepL Translate (Glossary)**, or **Off** in the site configuration. Automatic respects the previous WebVision setting while its extension is active and selects AutoTranslate otherwise. Add global AutoTranslate glossary IDs here for shared terminology. Local AutoTranslate glossaries are inherited along the page tree up to the site root.

For publication, WebVision integration, and troubleshooting, see [Glossary Support](../Glossary/Readme.md).

### Record-level exclusion

Individual pages, content elements and configured additional record tables can be excluded from automatic translation on the record itself.

For details, see [Excluding Records](../ExcludingRecords/Readme.md).
