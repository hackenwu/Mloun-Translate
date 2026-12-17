[English](README.md) | **简体中文**

# Mloun Translate（免费版）

给已有的 WordPress / WooCommerce 站点加语言，**不复制文章、页面、产品**，也不改主题或插件的任何文件。译文存进字典表，渲染时替换。

已在 [WordPress.org](https://wordpress.org/plugins/mloun-translate/) 发布。本仓库是源码（v0.99.182）。

## 功能

- **不复制内容** — 一篇文章、一个页面、一个产品。译文存在专用字典表里，按"语言 + 原文"索引。
- **不写入主题与插件目录** — 全部通过渲染时的过滤器完成，主题/插件/核心更新不会冲掉译文。
- **前台可视化编辑器** — 目标语言页面地址后加 `?mlountr_edit=1`，点句子、输入、保存，不用刷新、不用后台表单。
- **整段或单词两种编辑粒度** — 只含行内标签（`strong`、`em`、`a`、`br` …）的段落整段翻译；其余回退到单词级，避免排版标记漏进编辑器。
- **覆盖范围** — Elementor 数据、Gutenberg 区块、文章字段、标题、分类项、菜单、WooCommerce 产品字段、图片 alt/title，以及主题/插件的 gettext 字符串。
- **内置 SEO 基础** — `html lang` 与 `dir`，完整的 hreflang（含 `x-default` 与自引用 canonical），每加一种语言自动生成。兼容 Yoast、Rank Math、SEOPress、AIOSEO、The SEO Framework。
- **语言切换器** — 悬浮挂件、菜单项或简码，自带 SVG 国旗，支持下拉与行内两种样式。
- **机器翻译可选** — 纯手工翻译始终可用。可开启 DeepL / Google Translate / DeepSeek 批量翻译，并设置每日字符上限，避免误操作变成账单。
- **导入导出** — CSV 进出，另可导出编译后的字典与 `.mo` 用于复核或迁移。
- **多语言** — 标准 WordPress text domain，自带简体中文语言包。

## 需要更多？Mloun Translate PRO

本仓库这个插件就是功能完整的免费版。当站点真的要长期做多语言时，[Mloun Translate PRO](https://mloun.com/product/mloun-translate-pro/) 作为**独立插件**叠加在它之上提供生产级工作流：

| | 免费版 | [PRO](https://mloun.com/product/mloun-translate-pro/) |
|---|---|---|
| 语言、可视化编辑器、hreflang、切换器 | 有 | 有 |
| 机器翻译服务商 | DeepL、Google、DeepSeek | OpenAI、Qwen、GLM、Moonshot、Groq、OpenRouter、任意 OpenAI 兼容端点 |
| HTML 安全翻译 | 按字符串 | 段落级，保留排版标记 |
| 审校队列与批量批准 | — | 包含 |
| 术语表与语气 | — | 按语言配置 |
| 翻译 slug + 301 跳转 | — | 包含 |
| 多语言 sitemap | — | 索引 + 每语言一份 |
| 服务商预算上限 | 每日字符限制 | 费用预估与硬上限 |
| 自动更新 | WordPress.org | 私有通道，绑定授权 |

- **产品页与价格：** <https://mloun.com/product/mloun-translate-pro/>
- **7 天免费试用，无需信用卡：** <https://mloun.com/free-trial/>
- **功能总览：** <https://mloun.com/plugins/mloun-translate-pro/>

PRO 需要先安装并启用本免费版插件。本仓库的任何功能都没有被阉割或限时——免费版可以独立长期使用。

## 安装

### 从 WordPress.org

1. 后台 **插件 → 安装新插件**
2. 搜索 *Mloun Translate*
3. 安装并启用
4. 进入 **Mloun Translate → Settings → General**，勾选要提供的语言
5. 打开 **内容翻译**，扫描内容，然后手工翻译或走机器翻译

### 从本仓库

```
git clone https://github.com/hackenwu/Mloun-Translate.git
cp -r Mloun-Translate /path/to/wp-content/plugins/mloun-translate
```

或打包后到 **插件 → 安装新插件 → 上传插件** 上传：

```
zip -r mloun-translate.zip . -x ".git/*"
```

## 环境要求

| | |
|---|---|
| WordPress | 6.2 或更高 |
| PHP | 7.4 或更高 |
| 额外账号 | 手工翻译不需要 |

## 工作原理

`mloun-translate.php` 负责引导，类文件在 `includes/`：

```
mloun-translate.php               引导、激活、默认值
includes/class-mt-store.php       字典存储（自建表）读写
includes/class-mt-languages.php   语言列表、默认语言、各语言设置
includes/class-mt-router.php      /<语言>/ 路由、跳转、canonical 处理
includes/class-mt-translator.php  渲染时字符串翻译、gettext 过滤
includes/class-mt-interface.php   前台 HTML 改写
includes/class-mt-editor.php      前台可视化编辑器（?mlountr_edit=1）与 REST 接口
includes/class-mt-scan.php        扫描可翻译字符串
includes/class-mt-auto.php        可选机器翻译（DeepL / Google / DeepSeek）
includes/class-mt-seo.php         html lang/dir、hreflang、canonical
includes/class-mt-switcher.php    悬浮 / 菜单 / 简码切换器
includes/class-mt-menu.php        后台菜单与工具栏入口
includes/class-mt-admin.php       设置页
includes/class-mt-cache.php       缓存失效辅助
includes/class-mt-elementor.php   Elementor 数据翻译过滤链
includes/class-mt-rest.php        REST API 端点
assets/css、assets/js、assets/flags   后台、编辑器、切换器与 SVG 国旗
languages/                        zh_CN 的 .po/.mo
docs/HOOKS.md                     对外暴露的扩展钩子（仅仓库）
```

译文通过渲染输出过滤器和 gettext 过滤器生效，磁盘上没有任何文件被改写；SEO 标签（`hreflang`、`lang`、canonical）按当前语言输出，因此能与主流 SEO 插件共存。

## 许可证

GPLv2 或更高 — 见 [LICENSE](LICENSE)。
