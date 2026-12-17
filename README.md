**English** | [简体中文](README.zh-CN.md)

# Mloun Translate

Add extra languages to an existing WordPress or WooCommerce site **without duplicating posts, pages or products** and without touching a single theme or plugin file. Translations live in a dictionary and are rendered at runtime.

Published on [WordPress.org](https://wordpress.org/plugins/mloun-translate/). This repository is the source (v0.99.182).

## Features

- **No duplicated content** — one post, one page, one product. Translations are stored in a dedicated dictionary table keyed by language and source string.
- **Nothing is written into themes or plugins** — everything happens through filters at render time, so theme, plugin and core updates can never wipe your translations.
- **Front-end visual editor** — open any page in the target language with `?mlountr_edit=1`, click a sentence, type the translation and save. No page reload, no admin forms.
- **Whole-paragraph or single-word editing** — paragraphs that only contain inline formatting (`strong`, `em`, `a`, `br`, …) are edited as one unit; anything else falls back to word-level editing so layout markup never leaks into the editor.
- **Content coverage** — Elementor data, Gutenberg blocks, post fields, titles, terms, menus, WooCommerce product fields, image alt/title and gettext strings from themes and plugins.
- **SEO basics built in** — `html lang` and `dir` plus a complete hreflang set with `x-default` and self-referencing canonical URLs, generated automatically for every language. Works alongside Yoast, Rank Math, SEOPress, AIOSEO and The SEO Framework.
- **Language switcher** — floating widget, menu item or shortcode, with bundled SVG flags and dropdown or inline layouts.
- **Machine translation is optional** — manual editing always works. DeepL, Google Translate and DeepSeek can be enabled for bulk translation, with a daily character limit so a mistake never becomes a surprise bill.
- **Import and export** — CSV in and out, plus compiled dictionaries and `.mo` files for review or migration.
- **Multilingual** — standard WordPress text domain, Chinese language pack included.

## Need more? Mloun Translate PRO

The plugin in this repository is the complete free version. When a store goes multilingual for real, [Mloun Translate PRO](https://mloun.com/product/mloun-translate-pro/) adds the production workflow on top of it — as a separate plugin, installed next to this one:

| | Free | [PRO](https://mloun.com/product/mloun-translate-pro/) |
|---|---|---|
| Languages, visual editor, hreflang, switcher | Yes | Yes |
| Machine translation providers | DeepL, Google, DeepSeek | OpenAI, Qwen, GLM, Moonshot, Groq, OpenRouter, any OpenAI-compatible endpoint |
| HTML-safe translation | Per string | Paragraph-level, markup preserved |
| Review queue & bulk approve | — | Included |
| Glossary & tone of voice | — | Per language |
| Translated slugs with 301 redirects | — | Included |
| Multilingual sitemap | — | Index + one file per language |
| Budget cap per provider | Daily character limit | Cost estimate & hard cap |
| Automatic updates | WordPress.org | Private channel, licence-bound |

- **Product page & pricing:** <https://mloun.com/product/mloun-translate-pro/>
- **7-day free trial, no card required:** <https://mloun.com/free-trial/>
- **Feature tour:** <https://mloun.com/plugins/mloun-translate-pro/>

PRO requires this free plugin to be installed and active. Nothing here is limited or time-gated — the free version keeps working on its own.

## Installation

### From WordPress.org

1. In wp-admin go to **Plugins → Add New**
2. Search for *Mloun Translate*
3. Install and activate
4. Go to **Mloun Translate → Settings → General** and tick the languages you want to offer
5. Open **Content translation**, scan your content, then translate by hand or with machine translation

### From this repository

```
git clone https://github.com/hackenwu/Mloun-Translate.git
cp -r Mloun-Translate /path/to/wp-content/plugins/mloun-translate
```

Or zip the folder and upload it under **Plugins → Add New → Upload Plugin**:

```
zip -r mloun-translate.zip . -x ".git/*"
```

## Requirements

| | |
|---|---|
| WordPress | 6.2 or newer |
| PHP | 7.4 or newer |
| Extra account | none for manual translation |

## How it works

`mloun-translate.php` bootstraps the plugin and loads the classes in `includes/`:

```
mloun-translate.php               bootstrap, activation, defaults
includes/class-mt-store.php       dictionary storage (custom table), read/write
includes/class-mt-languages.php   language list, default language, per-language settings
includes/class-mt-router.php      /<lang>/ URL routing, redirects, canonical handling
includes/class-mt-translator.php  render-time string translation, gettext filter
includes/class-mt-interface.php   public HTML rewriting (content pages)
includes/class-mt-editor.php      front-end visual editor (?mlountr_edit=1) + REST endpoints
includes/class-mt-scan.php        content scanning for translatable strings
includes/class-mt-auto.php        optional machine translation (DeepL / Google / DeepSeek)
includes/class-mt-seo.php         html lang/dir, hreflang, canonicals
includes/class-mt-switcher.php    floating / menu / shortcode language switcher
includes/class-mt-menu.php        admin menu, admin-bar entry
includes/class-mt-admin.php       settings screens
includes/class-mt-cache.php       cache invalidation helpers
includes/class-mt-elementor.php   Elementor data translation filter chain
includes/class-mt-rest.php        REST API endpoints
assets/css, assets/js, assets/flags   admin, editor, switcher and SVG flags
languages/                        .po/.mo for zh_CN
docs/HOOKS.md                     extension hooks exposed for add-ons (repo only)
```

Strings are translated through a filter on the rendered output and a gettext filter for theme/plugin strings, so nothing is patched on disk. SEO tags (`hreflang`, `lang`, canonical) are emitted from the active language, which is why the plugin plays nicely with the major SEO plugins.

## License

GPLv2 or later — see [LICENSE](LICENSE).
