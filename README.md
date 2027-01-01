# Seekmodo for Zen Cart

[![Latest release](https://img.shields.io/badge/release-v1.6.0-2563eb)](https://github.com/numinix/seekmodo-zen-cart-connector/releases/latest)
[![Download](https://img.shields.io/badge/download-seekmodo.com%2Fplugins%2Fzen--cart-22c55e)](https://seekmodo.com/plugins/zen-cart)

The official **Seekmodo** connector for **Zen Cart 2.1.0, 2.1.1, 2.2.1, 2.2.2, and 2.2.3**. It provides cloud-assisted product search, typeahead, recommendations, catalog indexing, click attribution, and analytics while keeping native Zen Cart search available as the fallback. The same package includes **Seekmodo AI Chatbot v1.1.15** for optional shopper chat, centralized live-agent takeover, and ticket mail.

> Looking for the SaaS product? Visit **<https://seekmodo.com>**.

## Plugins Library trust boundary

This build is designed for the Zen Cart Plugins Library encapsulated-plugin rules:

- runtime code stays inside `zc_plugins`;
- no core-file edits and no installer writes to catalog root, admin includes, e-mail template directories, sibling `admin*` directories, `.well-known`, or `/etc/cron.d`;
- no self-updater, downloaded replacement code, remote settings channel, or background release-manifest polling;
- public endpoints are routed through Zen Cart's encapsulated `index.php` init system; direct execution of endpoint PHP files under `zc_plugins` returns 403;
- CLI index/maintenance scripts are plugin-local and refuse direct web execution;
- shopper telemetry is privacy-minimised with tenant-scoped pseudonymous session/network tokens and coarse user-agent classes;
- the chat widget shows a privacy notice before chat content is sent to the configured AI/provider and support systems.

Seekmodo is a service connector: after explicit merchant pairing, product catalog data and shopper search queries are sent to the configured Seekmodo tenant so the service can provide search. Pairing and catalog sync also send a narrow service registration containing the exact inbox/index-trigger endpoint URLs, plugin versions, inbox capabilities, and catalog-push completion state; the build does not send merchant settings, server-environment inventory, or promotion state, and it does not pull remote settings back into the store. Merchants should disclose that processing in their store privacy policy.

## Requirements

| Component | Supported versions |
|---|---|
| Seekmodo search connector | Zen Cart 2.1.0 and 2.1.1 (PHP 8.3), 2.2.1 and 2.2.2 (PHP 8.3–8.5), 2.2.3 (PHP 8.3–8.6) |
| Seekmodo AI Chatbot | Zen Cart 2.1.0 and 2.1.1 (PHP 8.3), 2.2.1 and 2.2.2 (PHP 8.3–8.5), 2.2.3 (PHP 8.3–8.6) |
| PHP extensions | `curl`, `openssl`, `mysqli`, `sodium`; APCu/OPcache recommended |
| Service | A paired Seekmodo tenant; cloud features require an active service plan |

The declared versions are the ones each release passes on the Numinix Zen Cart plugin testbed. The PHP ranges are the officially supported combinations that remain in PHP security support at release time. Zen Cart 1.5.7, 1.5.8, and 2.0.x are no longer declared because the testbed does not cover them.

## Install

Zen Cart's Plugin Manager does **not** upload zip files. Copy the plugin files onto the store first, then install them in admin.

1. Back up the store files and database.
2. Download the complete package from the Zen Cart Plugins Library or seekmodo.com and unzip it locally (or unzip it in a temporary directory on the server).
3. Copy the package's `zc_plugins/Seekmodo` and `zc_plugins/SeekmodoAiChatbot` directories into the store's `zc_plugins` directory. Preserve the versioned directory names, for example `zc_plugins/Seekmodo/v1.6.0/` and `zc_plugins/SeekmodoAiChatbot/v1.1.15/`.
4. In Zen Cart admin, open **Modules → Plugin Manager**. There is no **Upload New Plugin** button; the copied directories should already appear in the plugin list.
5. Select **Seekmodo** and click **Install**. The installer seeds local configuration with `NUMINIX_SEEKMODO_MODE=off` and does not copy files outside `zc_plugins`.
6. Optionally select **Seekmodo AI Chatbot** and click **Install** if you plan to use chat or ticket mail. Staff chat and ticket management live in the centralized Seekmodo inbox at `admin.seekmodo.com/inbox`; the store admin does not include local Chats or Tickets conversation consoles.
7. Open **Tools → Connect to Seekmodo**, click **Pair with Seekmodo**, and approve the tenant on seekmodo.com. The explicit pairing writes the tenant id and HMAC secret, registers the exact inbox/index-trigger service endpoints with that paired tenant, starts an initial catalog push, and currently activates enforce mode so the integration can be tested immediately. You can change the mode locally at any time.
8. Verify storefront search, the Installation Setup checks, and the Indexing & Sync status.

Detailed merchant-facing install, privacy, cron, upgrade, uninstall, troubleshooting, and support instructions are rendered as the package's `README.html`. Source copies are in the [connector documentation](https://github.com/numinix/seekmodo-zen-cart-connector/tree/main/docs) and [connector-docs/zen-cart.yaml](https://github.com/numinix/seekmodo-zen-cart-connector/blob/main/connector-docs/zen-cart.yaml).

## Modes

| Mode | Behaviour |
|---|---|
| `off` | Bypass Seekmodo cloud search and use native Zen Cart search. The optional Enhanced native replacement is off by default; a merchant who explicitly enables it has chosen plugin-ranked database results instead of stock native results. |
| `active` | Connector-managed mode: begin in shadow, promote to enforce when healthy, and demote on sustained failures. |
| `shadow` | Call the service for observation but show stock native results unless Enhanced native has been explicitly enabled. |
| `enforce` | Use Seekmodo as primary with native fallback when unavailable. |

## Indexing

The explicit pairing flow starts an initial catalog push and registers the store's exact encapsulated service endpoints. Seekmodo can then invoke the signed encapsulated endpoint `index.php?seekmodo_endpoint=index-trigger` for scheduled full/delta indexing, including catalogs installed in a subdirectory. The plugin never writes system cron entries.

Merchants who prefer their own scheduler may create cron entries manually. Example, adjusted for the installed version and store path:

```cron
11 3 * * * cd /path/to/store && /usr/bin/php zc_plugins/Seekmodo/v1.6.0/catalog/numinix_seekmodo_push_catalog.php >> logs/numinix_seekmodo_indexer.log 2>&1
*/15 * * * * cd /path/to/store && /usr/bin/php zc_plugins/Seekmodo/v1.6.0/catalog/numinix_seekmodo_index_delta.php >> logs/numinix_seekmodo_delta.log 2>&1
```

## Upgrade and uninstall

Upgrade only through complete packages. There is no in-plugin self-updater. To upgrade, copy the new versioned directories into `zc_plugins` and use the normal **Upgrade** action in **Modules → Plugin Manager**. Hosts or agencies that deploy the whole store with git/rsync may explicitly enable `NUMINIX_SEEKMODO_AUTO_ACTIVATE`; then versions already present on disk are activated through the same scripted installer. The setting is off by default and never downloads code. The first v1.4.1 rollout still needs one manual Plugin Manager upgrade because older active versions do not contain the activator; after that bootstrap, later managed deployments can activate automatically. Managed deploys must keep the currently active version tree alongside the new tree until activation completes.

Upgrading from a version before v1.4.0 switches **Enhanced native** off once; turn it on again under **Tools → Connect to Seekmodo → Settings** if you use it. Upgrading the chatbot from a version before v1.1.6 clears the verified mark and customer link from existing chats, except tickets opened by email. Upgrading to v1.1.15 removes the local Chats/Tickets admin page registrations and their admin-profile permissions.

To uninstall, uninstall **Seekmodo AI Chatbot** first and then **Seekmodo** in Plugin Manager. The uninstallers remove plugin-owned configuration, admin pages, chat tables, caches, runtime artifacts, and marker-verified legacy external files. Then remove `zc_plugins/Seekmodo/` and `zc_plugins/SeekmodoAiChatbot/` if you do not intend to reinstall; Zen Cart does not delete the copied package tree itself. Manually remove any cron entries or rewrite rules you created.

## Support

- Zen Cart support thread: <https://www.zen-cart.com/threads/207211>
- Public docs: <https://seekmodo.com/docs>
- Issues: <https://github.com/numinix/seekmodo-zen-cart-connector/issues>
- Email: `support@seekmodo.com`
- Security disclosures: `security@seekmodo.com`

## License

This plugin is published by **Numinix Technology Inc.** under the GPL v2 license inherited from Zen Cart. See the package's `license.txt` for the full terms.
