=== Mloun Translate ===
Contributors: hackenwu
Tags: translation, multilingual, localization, language switcher, i18n
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.99.249
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add extra languages without duplicating content: translations are stored in a dictionary and rendered at runtime.

== Description ==

Mloun Translate gives an existing WordPress site additional languages without cloning posts, pages or products and without editing a single theme or plugin file.

**How it is different**

* **No duplicated content.** One post, one page, one product. Translations live in a dedicated dictionary table (`{prefix}mlountr_strings`) keyed by language and source string.
* **Nothing is written into themes or plugins.** Everything happens through filters at render time, so theme, plugin and core updates can never wipe your translations.
* **Front-end visual editor.** Open any page in the target language with `?mlountr_edit=1`, click a sentence, type the translation and save - no page reload, no admin forms.
* **Whole-paragraph or single-word editing.** Paragraphs that only contain inline formatting (strong, em, a, br, ...) are edited as one unit; anything else falls back to word-level editing so layout markup never leaks into the editor.
* **Content coverage.** Elementor data, Gutenberg blocks, post fields, titles, terms, menus, WooCommerce product fields, image alt/title and gettext strings from themes and plugins.
* **SEO basics built in.** html lang and dir plus a complete hreflang set with x-default and self-referencing canonical URLs, generated automatically for every language. Works alongside Yoast, Rank Math, SEOPress, AIOSEO and The SEO Framework.
* **Language switcher.** Floating widget, menu item or shortcode, with bundled SVG flags and dropdown or inline layouts.
* **Machine translation is optional.** Manual editing always works. DeepL, Google Translate and DeepSeek can be enabled for bulk translation, with a daily character limit so a mistake never becomes a surprise bill.
* **Import and export.** CSV in and out, plus compiled dictionaries and .mo files for review or migration.

**Requirements**

WordPress 6.2 or newer and PHP 7.4 or newer. No extra plugin or account is required for manual translation.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install it through **Plugins -> Add New**.
2. Activate the plugin through the **Plugins** screen.
3. Go to **Mloun Translate -> Settings -> General** and tick the languages you want to offer.
4. Open **Content translation**, scan your content, then translate by hand or with machine translation.

== Frequently Asked Questions ==

= Does it duplicate my content? =

No. Your posts, pages and products stay single. Only translated strings are stored, keyed by language.

= Will my theme updates break translations? =

No. Nothing is written into the theme or plugin directories. Translations survive any theme, plugin or core update.

= What about strings coming from theme code? =

They are captured through the gettext filter and stored in the same dictionary, so you can translate them without editing a single .po or .mo file.

= Does it work with Elementor and WooCommerce? =

Yes. Elementor widget data is translated through its own filter chain, and WooCommerce product titles, descriptions and attributes are translated as content fields.

= What happens if I disable machine translation? =

Nothing is lost. Manual editing remains available, and previously machine-translated strings stay in the dictionary.

== Screenshots ==

1. Content translation: manage every string on the site in one list.
2. Front-end visual editor: hover to show the pencil and edit any string inline.
3. Language switcher on the front-end, in the header and menus.
4. Tools: scanning, language packs (.mo) and dictionary maintenance.
5. Interface translation: theme and plugin strings grouped by text domain.
6. Language switcher settings with live preview.
7. Auto translation provider settings (DeepL, Google, DeepSeek) with daily quota.

== External services ==

This plugin works without any external service. Machine translation is optional and only runs when an administrator saves a provider API key and presses a translation button. When that happens, the text of the strings being translated is sent to the selected provider together with the source and target language codes. No site URL, user account data, order data, IP address or usage statistics are sent, and nothing is sent while the plugin is idle or while a visitor browses the site.

= DeepL SE =

Used when "DeepL" is the selected provider. The strings queued for translation are sent to the DeepL translation API, which returns the translated strings.
Sent: string content, source language, target language. Not sent: site URL, user data, IP address.
Service provided by DeepL SE, Cologne, Germany.
Terms: https://www.deepl.com/pro-license
Privacy: https://www.deepl.com/privacy

= Google Cloud Translation (and the public Google Translate endpoint) =

Used when "Google Translate" is the selected provider. With an API key, strings are sent to Cloud Translation v2. Without a key, the plugin uses the public keyless endpoint translate.googleapis.com.
Sent: string content, source language, target language. Not sent: site URL, user data, IP address.
Service provided by Google LLC.
Terms: https://cloud.google.com/terms
Privacy: https://policies.google.com/privacy

= DeepSeek =

Used when "DeepSeek" is the selected provider. Queued strings are sent to the DeepSeek chat completions API together with a translation instruction, and translated strings are returned.
Sent: string content, source language, target language. Not sent: site URL, user data, IP address.
Service provided by Hangzhou DeepSeek Artificial Intelligence Co., Ltd.
Terms: https://cdn.deepseek.com/policies/en-US/deepseek-terms-of-use.html
Privacy: https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html

The administrator can change or remove every key at any time from Settings, and no request is made to any of these services while no key is configured.

Plugin privacy policy: https://mloun.com/privacy-policy/

== Changelog ==

= 0.99.249 =
* Fix language switcher styles/scripts not loading when the switcher shortcode lives only outside post content (e.g. in the Woodmart header builder) — the assets are now enqueued on every front-end page when two or more languages are active
* Feature: floating switcher gains a "bottom center" position and per-site offset settings — horizontal (left/right) and vertical (top/bottom) distances in px for the corner positions, vertical only for bottom center (Settings → Switcher → Floating)
* Fix: the floating switcher dropdown now opens upward for the bottom center position (same behaviour the bottom corners already had)
* Fix: bundled translations are authoritative again — a stale wordpress.org language pack no longer shadows strings that are new in a release, and the bundled zh_CN pack includes the new switcher strings (note: .mo tables must stay sorted for WordPress's binary-search lookup)
* Fix: on small screens (max-width 600px) the floating switcher corner positions now follow the configured offset distances instead of a hardcoded 10px, clamped to a 10px minimum so the button never sits flush against the screen edge

= 0.99.248 =
* Fix locked-term tokens leaking onto the site: providers may mangle the [[MTn]] placeholder (drop a bracket pair, add inner spaces, change case), and the restore step only recognised the exact double-bracket form, so "[MT3]" ended up saved in translations and rendered in footers and body text. The restore now accepts 1–2 bracket pairs, arbitrary inner whitespace and any case, and translations that still carry an MT token are never persisted — they stay pending and surface in Untranslated instead.

= 0.99.247 =

* Fix: the daily character counter now uses the site timezone instead of UTC, so the budget tab, the interface quota badge and the PRO dashboard all count the same day (previously the PRO dashboard could clamp remaining characters with yesterday's spend). PRO 0.10.39 pairs with this: the budget shows total characters used on both counters and remaining = limit minus the sum of both.

= 0.99.246 =

* Fix: Load theme strings / Load plugin strings on the Translations interface silently imported nothing since 0.99.243. Catalog import called a non-existent store method, so the REST request died before any catalog string was saved and Write language packs (.mo) had nothing to export.
* Fix: after Write language packs (.mo) on the interface, the catalogue table kept showing stale pack names and sizes (a fresh export never updated the stored result, and a result from another language was shown for the language being viewed).
* Fix: clear the remaining Plugin Check warnings in the server-side translation queue (direct database query annotations).

= 0.99.245 =

* New server-side translation queue: the Content tab now starts a background job (REST `POST /translate-job`, status via `GET /translate-job`) instead of driving translation from the browser. Jobs persist server-side, survive a closed browser (WP-Cron keeps them running), retry provider errors, stop cleanly when the daily quota is used up and resume automatically once quota is available, and give up on strings that cannot be saved so they can be handled under Untranslated.
* The one-batch machine-translation REST endpoint (`/translate-pending`) is unchanged for backward compatibility.

= 0.99.244 =

* Extensibility: new `mlountr_host_lang` filter lets an addon map a per-language domain (e.g. es.example.com) onto its language, and `mlountr_lang_host` lets it rewrite language URLs onto the bound domain. No behavior change on its own.

= 0.99.243 =

* Compat: allow a provider preset to pin its own sampling temperature (Kimi for Coding rejects temperature 0).
* PRO: new "Kimi for Coding (subscription)" preset — sk-kimi-… keys only work on api.kimi.com/coding, not the open platform.
* Review & edit table: per-page selector (20/50/100/200) and a total string count next to the pagination.
* Machine translate: the status line now reports the remaining count of the selected scope instead of the whole dictionary.
* Fix: strings discovered by a site scan were never classified into type scopes (Products/Pages) and stayed under "All content" only. Scan-discovered and editor-discovered strings are now classified on the next scan.
* Fix: batch machine translation could loop forever and keep calling the provider when a source string fails the junk guards (markup/code blobs, or text already in the target script, e.g. Chinese template titles filed under Japanese). Such strings are now stored as-is so they leave the queue, and the batch stops with a notice when no progress can be made.
* Fix: clearing a translation (saving an empty value) was blocked by the target-language script guard, so junk rows could not be removed.
* Scan: raise the per-content-type URL limit from 60 to 200.

= 0.99.242 =
* Content translation: the default language is no longer offered as a translatable language (it is the source).
* Tools: new "Align language rows" button adds the missing empty rows so every target language covers the same source strings (existing translations are kept).

= 0.99.238 =
* When Mloun Translate PRO is active, the free "Translate pages on visit" auto-translation is now paused (not just hidden), so PRO's "Who triggers it" setting is the single source of truth for automatic translation. The stored free value is kept and resumes if PRO is deactivated.

= 0.99.237 =
* Fix PHP warning "preg_match_all(): Unknown modifier ']'" in the code-blob detector (class-mt-store.php) — an unescaped forward slash closed the pattern early on every scanned string.

= 0.99.236 =
* Settings -> Auto translation: when Mloun Translate PRO is active, the "Translate pages on visit" toggle is replaced by a note pointing to the PRO Instant translation settings, so the two overlapping switches no longer confuse. The stored value is kept untouched.

= 0.99.235 =
* Rich translation editor: force dark text colour so the existing Arabic/other translation is readable inside the panel (it inherited an almost-white colour from the theme).

= 0.99.234 =
* “Edit only this string” from a paragraph opened by hovering now selects the paragraph’s first fragment entry instead of showing the translated paragraph as source.

= 0.99.233 =
* Fixed opening a rich paragraph by hovering the paragraph itself: the block is matched by its translated text, so the source panel shows the English source instead of an Arabic synthetic fragment.

= 0.99.231 =
* Completed the dual-mode paragraph editor: full-segment panel now switches to a fragment list, rich paragraphs get a WYSIWYG translation field (bold/link without raw tags), and “Use fragment translations” removes only that paragraph’s block override (new POST /block-delete).

= 0.99.230 =
* Glossary-locked terms are protected inside longer sentences too: before calling the provider they are swapped for tokens and restored to the configured wording afterwards.

= 0.99.229 =
* Never store a paragraph/string whose source is already in the target language (legacy translated-as-source rows were being captured on ar pages); Tools: new “Delete translated-as-source rows” cleanup.

= 0.99.228 =
* Fixed the front-end editor showing target-language text (Arabic) as the source on Elementor pages: HTML translated before the buffer pass is mapped back to its stored source strings, so string entries and paragraph blocks keep English sources and correct dictionary keys. Already-target-language text is never collected as a new source.

= 0.99.227 =
* Editor string maps apply the dictionary filters (PRO glossary/review terms are no longer listed as pending); machine-translation batches return glossary-locked terms verbatim instead of sending them to the provider.

= 0.99.226 =
* JSON-LD stays as translated by PRO whenever the PRO plugin is active (the revert no longer depends on an active licence); new `mlountr_final_html` filter lets PRO translate schema blocks printed by the theme.

= 0.99.225 =
* Editor hides HTML markup / JS-JSON sources from the string list and the batch auto-translate; the auto-translate endpoint rejects them and drops empty provider results (so a page no longer reports “provider returned nothing” for junk entries).

= 0.99.224 =
* Fixed inline JavaScript/JSON (Elementor frontend config, unicode-escaped data) being collected as translatable copy when PHP flushes the output buffer in chunks mid-<script>: chunks are now held and translated as one complete document. Dictionary rejects JS/JSON blobs; Tools: new “Delete JS/JSON junk rows” cleanup.

= 0.99.223 =
* Product models, SKUs and technical codes (XL-FZ014, 6063-T5, IP65, 380V) are never collected or machine-translated; Tools: new “Delete model-code rows” cleanup.

= 0.99.222 =
* Never store raw HTML markup (for example `<meta …`) as a translatable string; the collector and the dictionary reject it. Tools: new “Delete HTML junk rows” cleanup for rows already collected.

= 0.99.221 =
* Editor admin-bar menu: languages list is filterable (mlountr_editor_targets) and the “Translation manager” link only shows to users who can manage the plugin.

= 0.99.220 =
* New filters for non-admin editors: mlountr_rest_can_edit, mlountr_can_edit_lang and mlountr_editor_can_edit (used by PRO's reviewer role to limit edits to selected languages).

= 0.99.219 =
* Fixed the compiled dictionary build deleting the files it had just written: the stale-file cleanup compared the salted file name with plain group names, so every rebuilt dictionary was removed in the same request and the cache folder stayed empty.

= 0.99.218 =
* Tools: the compiled dictionary table now counts the .json cache files it actually writes (it looked for .php files, so built dictionaries still showed as “Not built”).

= 0.99.217 =
* Developer options moved to Mloun Translate Pro (free no longer ships the hidden page or its CSS).
* New hooks for translation providers: mlountr_provider_chain (ordered fallback list), mlountr_provider_retries, mlountr_provider_backoff_ms, and the mlountr_provider_result action.
* Transient provider errors (429, 5xx, timeouts, rate limits) can be retried with backoff, then the next provider in the chain is tried.

= 0.99.216 =
* Free keeps JSON-LD structured data in the source language (schema translation is a PRO feature); reverse lookup now uses a real translation→source map.

= 0.99.214 =
* Plugin Check: removed the temporary trace diagnostics and switched direct filesystem / unsanitized reads to WordPress helpers.

= 0.99.213 =
* Editor: untranslated post summaries now get a pencil too, so they can be translated from the front-end editor.

= 0.99.212 =
* Editor: theme-generated post summaries (Woodmart builds them straight from post_content) are translated during the loop, so they get a pencil and can be edited in the front-end editor.

= 0.99.211 =
* Fix: the front-end editor page is translated again. On very large pages (the editor adds a multi-megabyte data block) the marker split regex hit the PCRE backtrack limit and the whole page was left in the source language, so auto excerpts showed English and offered no pencil in edit mode.

= 0.99.210 =
* Diagnostics: trace reports why the output buffer is skipped or left open.

= 0.99.209 =
* Diagnostics: trace records get_the_excerpt and the_excerpt filter inputs.

= 0.99.208 =
* Diagnostics: trace records the_content / excerpt filter calls and wp_trim_excerpt output.

= 0.99.207 =
* Diagnostics: trace records the buffer start and how the probed text splits across buffered parts.

= 0.99.206 =
* Diagnostics: the trace keeps only the HTML fragments that contain the probed text.

= 0.99.205 =
* Diagnostics: ?mlountr_trace=<prefix> together with ?mlountr_debug=1 logs dictionary lookups for texts starting with that prefix.

= 0.99.204 =
* Fix: the front-end editor UI now stays in the editing user's profile language. Interface translation no longer rewrites our own strings (e.g. the Save button) into the page language.

= 0.99.203 =
* Fix: when a compiled dictionary file is missing (uploads cleaned or not writable), the page now falls back to the database dictionary instead of rendering English. Previously the empty group was marked as loaded, so every string after the 500-lookup cap stayed in the source language (e.g. auto excerpts on the blog list).

= 0.99.202 =
* Diagnostics: /wp-json/mloun-translate/v1/debug?probe=<text>&lang=xx now reports normalize/hash, skip flag and whether the compiled dictionary holds the entry.

= 0.99.201 =
* readme: restored the per-version changelog entries below.

= 0.99.191 =
* Machine translation API keys are now write-only in the settings screen: the stored key is never printed into the page HTML, only a masked placeholder (first 3 and last 4 characters) is shown.
* Leaving a key field empty keeps the stored key; a “Remove saved key” checkbox clears it.

= 0.99.190 =

= 0.99.188 =
* RTL: Arabic, Hebrew, Persian and Urdu pages now load the theme and core -rtl.css assets and receive the rtl body class, so theme modules no longer sit on the wrong side.
* Plugin Check: no issues (the developer hooks file no longer ships in the plugin root).

= 0.99.100 =
* Machine translation reloads the list when a batch finishes.
* Shortcodes are never sent to a translation provider, so they keep working.
* Language packs are served through override_load_textdomain, which also works when WordPress resolves text domains just in time.
* Admin screens use a full-width layout with a plugin header.

= 0.99.39 =
* Images are now localised through the attachment itself, so translated artwork appears regardless of theme markup.
* Switcher links always point at the counterpart URL of the current page, in every menu and widget.
* Image picker in the front-end editor no longer renders behind the translation panel.
* Provider disclosure documented in the External services section.

= 0.93.1 =
* Documentation: standards-compliant plugin header and readme, external services disclosure.

= 0.93.0 =
* SEO settings tab redesigned as feature cards with a step-by-step guide.

= 0.92.0 =
* 58 languages available, each with a bundled SVG flag.

= 0.91.0 =
* Added Balkan, Baltic, Caucasus, Central Asian and South-East Asian languages.

= 0.90.0 =
* Image ALT panel: readable labels and higher contrast.

= 0.89.0 =
* Translations are never overwritten by a later scan or language-pack import.
* Default language rows are rejected and can be purged from Tools.

= 0.9.0 =
* Initial release: routing, dictionary, content filters, Elementor walker, gettext takeover, front-end visual editor, admin manager, CSV tools, hreflang.

== Upgrade Notice ==

= 0.93.1 =
Documentation and compliance update; no behaviour changes.
