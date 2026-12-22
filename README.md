# Seekmodo for Zen Cart

[![Latest release](https://img.shields.io/badge/release-v1.3.118-2563eb)](https://github.com/numinix/seekmodo-zen-cart-connector/releases/latest)
[![Download](https://img.shields.io/badge/download-seekmodo.com%2Fplugins%2Fzen--cart-22c55e)](https://seekmodo.com/plugins/zen-cart)
[![Docs](https://img.shields.io/badge/docs-INSTALL%20%C2%B7%20CONFIG%20%C2%B7%20UPGRADE-64748b)](docs/)

The official **Seekmodo** connector for **Zen Cart 2.1.0 through 2.2.3**. It provides cloud-assisted product search, typeahead, recommendations, catalog indexing, click attribution, and analytics while keeping native Zen Cart search available as the fallback. The same package includes **Seekmodo AI Chatbot v1.1.4** for optional shopper chat, live-agent takeover, and ticket mail.

> Looking for the SaaS product? Visit **<https://seekmodo.com>**.

## Plugins Library trust boundary

The v1.3.115 remediation build is designed for the Zen Cart Plugins Library encapsulated-plugin rules:

- runtime code stays inside `zc_plugins`;
- no core-file edits and no installer writes to catalog root, admin includes, e-mail template directories, sibling `admin*` directories, `.well-known`, or `/etc/cron.d`;
- no self-updater, downloaded replacement code, remote settings channel, or background release-manifest polling;
- public endpoints are routed through Zen Cart's encapsulated `index.php` init system; direct execution of endpoint PHP files under `zc_plugins` returns 403;
- CLI index/maintenance scripts are plugin-local and refuse direct web execution;
- shopper telemetry is privacy-minimised with tenant-scoped pseudonymous session/network tokens and coarse user-agent classes;
- the chat widget shows a privacy notice before chat content is sent to the configured AI/provider and support systems.

Seekmodo is a service connector: after explicit merchant pairing, product catalog data and shopper search queries are sent to the configured Seekmodo tenant so the service can provide search. Merchants should disclose that processing in their store privacy policy.

## Requirements

| Component | Supported versions |
|---|---|
| Seekmodo search connector | Zen Cart 2.1.0 and 2.1.1 (PHP 8.2–8.3), 2.2.1 and 2.2.2 (PHP 8.2–8.5), 2.2.3 (PHP 8.2–8.6) |
| Seekmodo AI Chatbot | Zen Cart 2.1.0 and 2.1.1 (PHP 8.2–8.3), 2.2.1 and 2.2.2 (PHP 8.2–8.5), 2.2.3 (PHP 8.2–8.6) |
| PHP extensions | `curl`, `openssl`, `mysqli`, `sodium`; APCu/OPcache recommended |
| Service | A paired Seekmodo tenant; cloud features require an active service plan |

The declared versions are the ones each release passes on the Numinix Zen Cart plugin testbed (contracts in [`zctest/`](zctest/)); the manifests' `zcVersions` list exactly those. The code still carries its earlier compatibility paths: Zen Cart 1.5.7 does not emit the later `NOTIFY_SEARCH_RESULTS` hook, so the connector uses stock `NOTIFY_SEARCH_ORDERBY_STRING` there and rewrites the listing query before pagination (regression coverage: `tests/test_notifier_core_compatibility.php`). Zen Cart 1.5.7, 1.5.8, and 2.0.x are no longer declared because the testbed does not cover them.

## Install

1. Back up the store files and database.
2. Download the complete package from the Zen Cart Plugins Library or seekmodo.com.
3. In Zen Cart admin, open **Tools → Plugin Manager → Upload New Plugin** and upload the zip.
4. Install **Seekmodo**. The installer seeds local configuration with `NUMINIX_SEEKMODO_MODE=off` and does not copy files outside `zc_plugins`.
5. Optionally install **Seekmodo AI Chatbot** if you plan to use chat or ticket mail.
6. Open **Tools → Connect to Seekmodo**, click **Connect**, and approve the tenant on seekmodo.com. The explicit pairing writes the tenant id and HMAC secret, starts an initial catalog push, and currently activates enforce mode so the integration can be tested immediately. You can change the mode locally at any time.
7. Verify storefront search, the Installation Setup checks, and the Indexing & Sync status.

Detailed install, privacy, cron, upgrade, uninstall, troubleshooting, and support instructions are maintained in [`connector-docs/zen-cart.yaml`](connector-docs/zen-cart.yaml), which is rendered as the zip's `README.html` at build time.

## Modes

| Mode | Behaviour |
|---|---|
| `off` | Bypass Seekmodo and use native Zen Cart search. |
| `active` | Connector-managed mode: begin in shadow, promote to enforce when healthy, and demote on sustained failures. |
| `shadow` | Call the service for observation but always show native results. |
| `enforce` | Use Seekmodo as primary with native fallback when unavailable. |

## Indexing

The explicit pairing flow starts an initial catalog push. Seekmodo can then invoke the signed encapsulated endpoint `index.php?seekmodo_endpoint=index-trigger` for scheduled full/delta indexing. The plugin never writes system cron entries.

Merchants who prefer their own scheduler may create cron entries manually. Example, adjusted for the installed version and store path:

```cron
11 3 * * * cd /path/to/store && /usr/bin/php zc_plugins/Seekmodo/v1.3.118/catalog/numinix_seekmodo_push_catalog.php >> logs/numinix_seekmodo_indexer.log 2>&1
*/15 * * * * cd /path/to/store && /usr/bin/php zc_plugins/Seekmodo/v1.3.118/catalog/numinix_seekmodo_index_delta.php >> logs/numinix_seekmodo_delta.log 2>&1
```

## Upgrade and uninstall

Upgrade only through complete packages in Zen Cart Plugin Manager. There is no in-plugin self-updater.

To uninstall, uninstall **Seekmodo AI Chatbot** first and then **Seekmodo** in Plugin Manager. The uninstallers remove plugin-owned configuration, admin pages, chat tables, caches, runtime artifacts, and marker-verified legacy external files. Then remove `zc_plugins/Seekmodo/` and `zc_plugins/SeekmodoAiChatbot/` if you do not intend to reinstall; Zen Cart does not delete the uploaded package tree itself. Manually remove any cron entries or rewrite rules you created.

## Development and verification

- PHP 7.4 compatibility shims live in both plugin trees; the plugin files are linted with PHP 7.4 and PHP 8.3 before release.
- Regression tests live under `tests/` and cover endpoint encapsulation, direct-web execution guards, click nonces, forget-me identity mapping, privacy minimisation, Markdown XSS escaping, inbox replay protection, chat rate limiting, installer behavior, and manifest/version consistency.
- Release builds are operator-local and require Jeff's explicit approval. See [`AGENTS.md`](AGENTS.md) and [`docs/version-cut.md`](docs/version-cut.md).

## Support

- Public docs: <https://seekmodo.com/docs>
- Issues: <https://github.com/numinix/seekmodo-zen-cart-connector/issues>
- Email: `support@seekmodo.com`
- Security disclosures: `security@seekmodo.com`

## License

This plugin is published by **Numinix Technology Inc.** under the GPL v2 license inherited from Zen Cart. See [`LICENSE`](LICENSE) and `license.txt` for the full terms.
