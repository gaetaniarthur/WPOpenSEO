<div align="center">

# 🔎 WP OpenSEO

### WordPress SEO. Open code. No subscription.

**Write better search snippets, keep links working and see how readers find your site.**<br>
Built for Gutenberg, Elementor and the WordPress dashboard.

[![GPL v3+](https://img.shields.io/badge/license-GPL--3.0--or--later-245b93.svg)](COPYING)
![WordPress](https://img.shields.io/badge/WordPress-tested%207.1.5-21759b.svg)
![PHP](https://img.shields.io/badge/PHP-8.3%2B-777bb4.svg)
[![Release](https://img.shields.io/github/v/release/gaetaniarthur/WPOpenSEO?label=release&color=34495e)](https://github.com/gaetaniarthur/WPOpenSEO/releases/latest)
[![PRs welcome](https://img.shields.io/badge/PRs-welcome-25806b.svg)](CONTRIBUTING.md)

[Why](#why) · [Features](#features) · [Install](#install) · [Privacy](#privacy) · [Contributing](CONTRIBUTING.md) · [🇧🇷 Português](README.pt-BR.md)

[**Download the WordPress plugin ↓**](https://github.com/gaetaniarthur/WPOpenSEO/releases/latest/download/seo-maxxing.zip)

</div>

---

## Why

Changing a permalink takes seconds. Finding every broken link, checking the redirect and making sure the sitemap is current can take much longer. WP OpenSEO brings those jobs together in WordPress.

Start with the modules you need. Titles, structured data, internal links and XML sitemaps work without a Google account. Connect search and traffic reports when you want to measure the results.

## Features

| | What you can do |
|---|---|
| ✍️ **Editor** | Preview titles, descriptions and social cards in Gutenberg or Elementor. |
| 🧩 **Structured data** | Reuse schema presets, set insertion rules and build FAQ, HowTo and table of contents blocks. |
| 🗺️ **Sitemaps** | Generate XML, video and news sitemaps. Refresh cached entries after edits, including sites using Redis. |
| 🔗 **Internal links** | Find linking opportunities, prioritize cornerstone pages and preview keyword replacements before applying them. |
| 🚦 **Redirects & 404s** | Review missing URLs, manage redirects and export Apache or Nginx rules. |
| 📈 **Search & traffic** | Compare clicks, impressions, CTR, rankings and organic sessions with read-only Search Console and GA4 connections. |
| 🛠️ **Site operations** | Run technical checks, schedule reports, review imports and use WP-CLI for bulk operations. |

### A quick check before you publish

1. **Edit** a page and check the search preview and canonical URL.
2. **Review** the suggested internal links and inspect the structured data.
3. **Publish** and check the sitemap. If the address changed, test the redirect from the old URL.
4. **Measure** clicks over the next 30 days. The dashboard compares complete periods and flags stale data.

The dashboard widget reads an hourly local summary. It makes no external requests while rendering and adds no JavaScript.

## Install

**Requirements** · PHP 8.3+ with DOM, mbstring and Sodium. Bulk writes require InnoDB. Elementor and Redis are optional. The admin interface is primarily in Brazilian Portuguese.

1. Download [seo-maxxing.zip](https://github.com/gaetaniarthur/WPOpenSEO/releases/latest/download/seo-maxxing.zip) from Releases. GitHub’s automatic source archive is for development.
2. In WordPress, open **Plugins → Add New Plugin → Upload Plugin**, select the ZIP and activate **SEO Maxxing Open Source**.
3. Open **SEO Maxxing → Configuração e módulos** and select a profile. Check your site identity and XML sitemap.

**Moving an existing site?** Test on a staging copy first. Back up the database and keep only one SEO plugin generating metadata. Compare canonical URLs, robots directives, schema and redirects before switching.

WP OpenSEO is the project name. The installed folder remains `seo-maxxing`. Existing data keys, block names and the `wp csgs-seo` command remain compatible.

## Privacy

Search Console and GA4 use your own OAuth credentials. PageSpeed sends selected URLs to Google. IndexNow submits URLs to participating search engines. Review each service before enabling it. Keep credentials, exports and backups outside the repository.

[Configuration guide in Portuguese](docs/guia.pt-BR.md) · [Security](SECURITY.md) · [Changelog](CHANGELOG.md)

## Contributing

Bug reports, translations and reproducible tests are welcome. Start with the [contributor guide](CONTRIBUTING.md). For WordPress performance, see our companion project [⚡ WP OpenSpeed](https://github.com/gaetaniarthur/WPOpenSpeed).

## License

[GPL-3.0-or-later](COPYING). The deterministic analyzer, dictionaries and icon font include work from Rank Math Free 1.0.283. See the [bundled files and notices](plugin/assets/vendor/).
