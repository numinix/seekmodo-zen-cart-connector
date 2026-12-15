# Configuring the Seekmodo Zen Cart connector

The plugin operates from a small set of `NUMINIX_SEEKMODO_*` constants
held in Zen Cart's `configuration` table. This file documents every
constant — what it does and when you'd want to change it.

> **TL;DR.** Every constant below is **merchant-local**: set it in
> **Admin → Configuration → Seekmodo Search** (or via the Connect
> page). The Plugins Library build never accepts configuration pushed
> from a remote service, and the gateway cannot rewrite your settings.

---

## Authority model

Each constant's canonical value lives in your own Zen Cart database.
Changes take effect on the next request — there is no polling loop,
no remote snapshot, and no cache file that can go stale.

Merchandising configuration (synonyms, pins, redirects, banners,
deboosts, curated suggestions) is edited on
<https://admin.seekmodo.com> and served by the gateway at request
time. That data never mutates the local `configuration` rows.

## Connection constants

| Constant | Default | Description |
|---|---|---|
| `NUMINIX_SEEKMODO_URL` | `https://mcp.seekmodo.com` | Gateway base URL. Override only if you've stood up a private gateway. |
| `NUMINIX_SEEKMODO_TENANT_ID` | _empty_ | Per-store ID. Auto-populated by the **Connect to Seekmodo** flow. Treat as semi-secret. |
| `NUMINIX_SEEKMODO_SHARED_SECRET` | _empty_ | 64-hex HMAC key paired with the tenant. Auto-populated by the pair flow. **Treat as a secret.** |

If you re-pair the storefront (e.g. after rotating the secret on
seekmodo.com), the **Connect to Seekmodo** page overwrites both
constants atomically.

## Mode constants

| Constant | Default | Description |
|---|---|---|
| `NUMINIX_SEEKMODO_MODE` | `off` | `off` \| `active` \| `shadow` \| `enforce`. Set in Zen Cart admin. |
| `NUMINIX_SEEKMODO_DEFAULT_MODE` | `off` | The mode the connector falls through to when `MODE` is unset/invalid. |
| `NUMINIX_SEEKMODO_AUTO_PROMOTE` | `true` | When `true`, `active` mode auto-promotes from `shadow` to `enforce` after observing 50 healthy gateway responses. |
| `NUMINIX_SEEKMODO_AUTO_STATE` | _(runtime)_ | Internal FSM state for `active` mode. Do not edit by hand. |
| `NUMINIX_SEEKMODO_AUTO_STATE_SINCE` | _(runtime)_ | Timestamp paired with `AUTO_STATE`. |
| `NUMINIX_SEEKMODO_AUTO_HISTORY` | _(runtime)_ | Rolling promotion/demotion history. |

The four modes:

| Mode | Storefront behaviour | Telemetry behaviour |
|---|---|---|
| `off` | Direct Typesense (or `LIKE`). | Local-only. |
| `shadow` | Direct Typesense; gateway also called for diff. | Mirrored to both sinks. |
| `enforce` | Gateway primary; native fallback only on circuit-breaker open / gateway null. | Mirrored to both sinks. |
| `active` | State machine; promotes / demotes based on gateway health. | Mirrored to both sinks. |

## Performance / network constants

| Constant | Default | Description |
|---|---|---|
| `NUMINIX_SEEKMODO_TIMEOUT_MS` | `250` | Per-request hot-path budget. Requests over `2 *` this open the circuit breaker. |
| `NUMINIX_SEEKMODO_SEARCH_TIMEOUT_MS` | `1500` | Search/suggest hot-path budget (overrides `TIMEOUT_MS` when set). |
| `NUMINIX_SEEKMODO_INDEX_TIMEOUT_MS` | `30000` | Bulk index push budget. |
| `NUMINIX_SEEKMODO_INDEX_BATCH` | `500` | Documents per `/v1/index` chunk during a catalog push. |
| `NUMINIX_SEEKMODO_DEBUG` | `false` | When `true`, the connector writes verbose lines to `<docroot>/logs/numinix_seekmodo.log`. |

The default 250 ms timeout is intentionally aggressive — a slower
Seekmodo response wouldn't beat your storefront's native Typesense or
`LIKE` path anyway, and the circuit breaker would open. If you've
provisioned a private gateway with higher tail latency, raise this in
Zen Cart configuration.

## Indexer schedule

| Constant | Default | Description |
|---|---|---|
| `NUMINIX_SEEKMODO_INDEXER_SCHEDULE` | `daily` | One of `hourly`, `every_4h`, `every_12h`, `daily`, `manual`. Surfaces on the Connect page's **Catalog Sync Schedule** card and is what Seekmodo uses when it calls the signed index-trigger endpoint. |

Seekmodo invokes the encapsulated `index.php?seekmodo_endpoint=
index-trigger` route on this schedule, so no cron is required. If you
prefer your own scheduler (or Seekmodo cannot reach the store), run the
plugin-local CLI scripts — see [`INSTALL.md`](INSTALL.md) §7. The
CLI-only helper `catalog/tools/render_indexer_cron.php` inside the
plugin tree can render a cron line for you; it never writes to
`/etc/cron.d` itself.

## Suggest widget

| Constant | Default | Description |
|---|---|---|
| `NUMINIX_SEEKMODO_SUGGEST_ENABLED` | `true` | Inject the storefront suggest widget. |
| `NUMINIX_SEEKMODO_SUGGEST_USE_LEGACY` | `false` | `false` = subscribed split-rail `<seekmodo-suggest>` widget. `true` = v1.0.20 flat dropdown. Installer/upgrade resets leftover `true`. |
| `NUMINIX_SEEKMODO_TYPEAHEAD_USE_SEARCH` | `false` | Route typeahead through the full search pipeline instead of the suggest endpoint. |

## Other storefront constants

| Constant | Default | Description |
|---|---|---|
| `NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED` | `true` | Render recommendation widgets where the template hooks them. |
| `NUMINIX_SEEKMODO_LOCKED_DOMAIN` | _empty_ | Storefront host the tenant is locked to (populated at pairing). |
| `NUMINIX_SEEKMODO_ALLOWED_STOREFRONT_HOSTS` | _empty_ | Comma-separated extra storefront hosts allowed to serve the plugin. |
| `NUMINIX_SEEKMODO_SKU_BOOST_ENABLED` | `false` | Enable the SKU-boost ranking helper. |
| `NUMINIX_SEEKMODO_SKU_BOOST_TRIGGER_REGEX` | _empty_ | Regex that decides which queries get the SKU boost. |
| `NUMINIX_SEEKMODO_CATEGORY_REDIRECT_*` | defaults | Category-redirect ranking helpers (enable/min similarity/winner gap). |
| `NUMINIX_SEEKMODO_INSTALL_TOKEN*` | _(runtime)_ | One-time pairing install token + expiry. Cleared after pairing. |
| `NUMINIX_SEEKMODO_UI_CONFIG` | _(runtime)_ | Cached admin-UI payload. Managed by the Connect page. |

## Where to look when in doubt

1. **Admin → Configuration → Seekmodo Search** in your Zen Cart admin
   (visible only when the configuration group's `visible` column is
   `1`; toggle from the database if the group is hidden).
2. **Tools → Connect to Seekmodo → Diagnostics** — renders the live
   values, pairing state, and endpoint reachability.
3. [`TROUBLESHOOTING.md`](TROUBLESHOOTING.md) for the common "looks
   wrong" scenarios.
