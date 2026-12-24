# Troubleshooting

A flowchart-shaped reference for the most common issues. If your
problem isn't covered here, please file an issue at
<https://github.com/numinix/seekmodo-zen-cart-connector/issues> with
the `<docroot>/logs/numinix_seekmodo.log` excerpt and the output of
**Tools → Connect to Seekmodo** (which renders a diagnostic block).

---

## "I installed the plugin but storefront search behaves the same"

This is normal. The plugin defaults to `MODE=off` with Enhanced native
disabled. Until you change the merchant-local mode in Zen Cart (for
example from **Tools → Connect to Seekmodo** after pairing), the
gateway search swap-points are inert and you keep seeing stock native
Zen Cart behaviour.

Quick check:

```sql
SELECT configuration_key, configuration_value
FROM   configuration
WHERE  configuration_key LIKE 'NUMINIX_SEEKMODO_%';
```

You should see the connector's `NUMINIX_SEEKMODO_*` rows, with
`NUMINIX_SEEKMODO_MODE = 'off'` until you change it. If those rows are
missing, the Scripted Installer didn't finish — re-run the install from
Plugin Manager.

## "I am on Learning / shadow and search still looks like Zen Cart"

That is expected. **Learning** maps to internal mode `shadow`:
Seekmodo still receives queries for telemetry and comparison, but the
HTML results page stays stock native Zen Cart unless Enhanced native
has been explicitly enabled. Shoppers will not see Seekmodo cloud
ranking until you switch the merchant-local Mode to **Active** in Zen
Cart.

Before flipping to Active, complete the day-two checklist in
[`INSTALL.md`](INSTALL.md#5-day-two-checklist-catalog-languages-tuning)
(catalog index, languages, synonyms / pins). Suggest dropdown chrome
can already follow the shopper language while the SERP is still
native. Public HTML docs:
<https://seekmodo.com/docs/zen-cart/install#day-two> and
<https://seekmodo.com/docs/zen-cart/troubleshooting#learning-shadow>.

## "I clicked Connect to Seekmodo and got an error"

The most common causes, in order of likelihood:

### Clock skew

The HMAC envelope rejects requests where the storefront's clock is
more than 5 minutes off from the gateway's. Run `date -u` on your
Zen Cart host and compare to `https://mcp.seekmodo.com/v1/health`'s
`server_time` field. Anything outside ~30 seconds is concerning;
anything outside 5 minutes will outright fail.

Fix: ensure NTP / chrony is configured and active.

### CORS / cookies

The pair flow opens `seekmodo.com/connect` in your existing browser
session. If you're behind a corporate VPN or proxy that strips the
SameSite=Lax session cookie on the redirect back, the round-trip can
fail silently with "expected callback never received".

Fix: try the pairing in a clean browser profile.

### Pair callback returns storefront HTML (still "Not connected")

seekmodo.com may show pairing as complete while Zen Cart admin still
reads **Not connected**. This happens when the encapsulated
pair-callback route isn't answering — Zen Cart serves the homepage
with HTTP 200, our servers treat that as success, but credentials
never reach the `configuration` table.

**Confirm:**

```bash
curl -s -X POST "https://<host><catalog-path>/index.php?seekmodo_endpoint=pair-callback" \
  -H "Content-Type: application/json" -d "{}"
```

A JSON error envelope = dispatcher is live. Homepage HTML = the plugin
isn't installed/enabled, or a custom rewrite strips the query string.

**Also watch for** `Class "Numinix\Seekmodo\Pairing" not found` or
`seekmodo_plugin_init_missing` — that means the dispatcher route is
live but the plugin's catalog init did not load (common on Zen Cart
1.5.7 when `zc_plugins` auto_loaders never merged; re-running Plugin
Manager **Install/Upgrade** fixes it).

**Fix:** follow [`INSTALL.md`](INSTALL.md) §2a — re-run Plugin
Manager **Install/Upgrade** so the plugin row is registered and the
endpoint dispatcher is active, then pair again from
**Tools → Connect to Seekmodo**. Do not copy endpoint PHP into the
catalog root — v1.3.115+ never needs that.

### Outbound connectivity

Your Zen Cart host must be able to reach `https://mcp.seekmodo.com`
on port 443. If your shared host blocks outbound HTTPS to addresses
not on an allow-list, ask your provider to add `mcp.seekmodo.com`.

Test from the host:

```bash
curl -fsS https://mcp.seekmodo.com/v1/health | head -c 200
```

Should print a JSON `"ok":true,...` snippet.

## "The pair worked but admin.seekmodo.com says the storefront is silent"

This means seekmodo.com isn't seeing telemetry — the storefront isn't
sending search/click events to the gateway. Causes:

### `MODE` is still `off`

Check `configuration.NUMINIX_SEEKMODO_MODE`. Until it's `active`,
`shadow`, or `enforce`, the swap-points are inert.

### Bot-check is filtering you out

Verify with `is_bot=0` filter on your test traffic. If your test
laptop is on a datacenter IP range or the UA looks bot-ish, the
gateway flags the events but the analytics dashboard hides them by
default.

### Local cache is stale

`<docroot>/cache/numinix_seekmodo_remote_config.cache` should be
refreshed every 5 minutes when `MODE != off`. If it's older than 15
minutes, RemoteConfig::pull() is failing silently. Set
`NUMINIX_SEEKMODO_DEBUG=true` in `configuration` and look for
`remote_config_pull` lines in `<docroot>/logs/numinix_seekmodo.log`.

## "Connector admin says 'gateway unreachable' but mcp.seekmodo.com is up"

The most common cause for a lying *gateway unreachable* banner is
**the storefront PHP runtime is missing APCu** (or has it loaded
but with `apc.enabled=0`). The connector caches the gateway
snapshot in APCu for 5 minutes; without that cache, every admin
page render and every storefront search burst makes a fresh
gateway call. On a slow shared host, the resulting fan-out blows
through the storefront's outbound concurrency budget and the
*synchronous* gateway call that powers the admin status block
times out — even though the gateway itself is healthy.

How to confirm you're seeing this:

1. Open **Tools → Connect to Seekmodo** in the Zen Cart admin.
   The *Diagnostics* section (v1.0.19+) lists each PHP extension
   with a colour-coded badge.
2. The APCu row will show **degraded** with a yellow bullet and
   an inline hint that begins with *"Without APCu the connector
   reaches the gateway on every admin page render…"*.
3. The page also renders an explicit yellow warning banner above
   the snapshot block when APCu is missing — you can't miss it.

Fix:

- **cPanel / EasyApache 4**: WHM → Software → EasyApache 4 →
  Customize → PHP Extensions → enable `php-pecl-apcu` for the
  PHP version powering the storefront, then **Provision**. Then
  WHM → Service Configuration → PHP-FPM → restart, or restart
  the matching Apache PHP-FPM pool from the same screen.
  Verify with `/usr/local/cpanel/3rdparty/bin/php -m | grep apcu`.
  Confirm with `php -i | grep -E '^apc\\.(enabled|enable_cli)'`
  — both should be `On`.
- **Debian / Ubuntu**: `apt-get install -y php8.1-apcu` (adjust
  `8.1` to your runtime), then `phpenmod apcu`, then restart the
  matching `php-fpm` and web server. Confirm with
  `php -m | grep apcu`.
- **Managed / shared host**: paste the ticket template from
  [`INSTALL.md` § 0](INSTALL.md#0-recommended-php-extensions) into
  your provider's support form. Most managed hosts will turn APCu
  on the same business day.

After APCu is loaded, the next admin-page render picks up the cache
on its own — no plugin reinstall needed.

If APCu is loaded and the banner is still firing, check the
storefront's outbound connectivity (see
[Outbound connectivity](#outbound-connectivity) above) and
[`https://status.seekmodo.com`](https://status.seekmodo.com)
before assuming a connector bug.

## "Search is returning nothing where it used to return results"

Almost always the gateway's circuit breaker is open and the storefront
fell through to native Zen Cart `LIKE` — but it's `MODE=enforce` and
you removed the native fallback wiring during a custom theme port.

```bash
grep 'circuit_breaker' <docroot>/logs/numinix_seekmodo.log | tail
```

If you see `circuit_breaker_open`, the gateway is failing your store's
calls. Causes:

- DNS / IPv6 flake (the connector forces IPv4 since v1.0.1 — make
  sure you're on v1.0.1+).
- Gateway 5xx rate spike (check <https://status.seekmodo.com>).
- Tenant rate limit exceeded (see admin.seekmodo.com → Billing).

Set `MODE=shadow` while you investigate — with Enhanced native disabled
(the default), that returns stock native results to shoppers immediately
while still letting you compare gateway behaviour.

## "Plugin Manager shows the old version after I copied the new package"

Zen Cart stages the new version directory alongside the old one but doesn't
auto-promote. Click the **Update** action on the Seekmodo row, then
reload the Plugin Manager page.

On a managed git/rsync deployment where the operator has explicitly set
`NUMINIX_SEEKMODO_AUTO_ACTIVATE=true`, storefront traffic should activate
the already-local new tree automatically. If that does not happen, check
the PHP error log for `automatic activation` failures and confirm the
setting is `true`; merchant zip installs intentionally default it to
`false`. The first v1.4.1 rollout is the exception: v1.4.0 and older do
not contain the activator, so v1.4.1 itself must be activated once via
Plugin Manager before it can manage later deployments. Also confirm the
deployment did not delete the currently active version tree when adding
the new one; Zen Cart cannot load the activator from a missing active
tree, so the previous tree must remain until activation completes.

If the Update action is missing, you've hit the Plugin Manager's
"two installed versions" condition: uninstall the old version first,
then install the new one.

## "The indexer cron isn't running"

The plugin doesn't write system cron entries. By default Seekmodo invokes
the signed encapsulated index trigger on the tenant schedule; a manual
cron is optional.

If you rely on the Seekmodo-scheduled indexer (default), verify the
encapsulated trigger answers:

```bash
curl -s -X POST "https://<host><catalog-path>/index.php?seekmodo_endpoint=index-trigger" \
  -H "Content-Type: application/json" -d "{}"
```

A JSON response (even an auth error) means the route is reachable. If
you prefer your own scheduler, add a cron line that runs the CLI script
inside the current version tree —
`php zc_plugins/Seekmodo/v<X.Y.Z>/catalog/numinix_seekmodo_push_catalog.php`
— and update the version segment after each plugin upgrade. The plugin
never writes to `/etc/cron.d` itself; if an old
`/etc/cron.d/numinix-seekmodo-<tenant>` file exists it was created by
a pre-remediation version and can be removed.

## "I see `_text_match:desc, in_stock:desc, _eval(...):asc` errors"

You're hitting the Typesense 0.25 three-sort-clause cap on a query
where the gateway's reranker tried to add a fourth comparator. This
was fixed in the gateway with a workaround for Typesense 0.25; if you
still see it, you're either on a stale gateway version (check
`https://mcp.seekmodo.com/v1/health` and report it) or you've
configured a `sort_by` override that exceeds the cap directly. Drop
one clause from `NUMINIX_TYPESENSE_KEYWORD_SORT_BY` /
`NUMINIX_TYPESENSE_BROWSE_SORT_BY` and the error clears.

## Logs to gather when filing an issue

1. `<docroot>/logs/numinix_seekmodo.log` — last ~200 lines.
2. The `Tools → Connect to Seekmodo` page's diagnostic block (it has
   a copy-to-clipboard button).
3. Output of `php -v` and `php -m | grep -E 'apcu|curl|openssl'`.
4. Your plugin version (Plugin Manager).
5. Whether the issue reproduces with `MODE=shadow` (which proves the
   gateway is reachable but is misbehaving in `enforce`).

Email these to `support@seekmodo.com` or paste them into a GitHub
issue. Don't include the value of `NUMINIX_SEEKMODO_SHARED_SECRET`.
