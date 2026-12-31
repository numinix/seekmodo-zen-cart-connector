# Installing the Seekmodo Zen Cart connector

This is the operator-facing install guide. It assumes:

- You have a Seekmodo subscription at <https://seekmodo.com>.
- Your storefront is on **Zen Cart 2.1.0, 2.1.1, 2.2.1, 2.2.2, or
  2.2.3**, the versions the connector is tested and declared for (see
  [`PLATFORM_NOTES.md`](PLATFORM_NOTES.md) for older cores).
- You have admin access to your Zen Cart store.

If you're upgrading from an existing install, skip to
[`UPGRADE.md`](UPGRADE.md). If something goes sideways, see
[`TROUBLESHOOTING.md`](TROUBLESHOOTING.md).

> **Download size sanity check:** the signed release zip from
> `seekmodo.com/plugins` is typically **~800–900 KB** and expands to
> **~3 MB** of plugin files under `zc_plugins/Seekmodo/v<X.Y.Z>/` and
> `zc_plugins/SeekmodoAiChatbot/v<chatbot-version>/`.
> If you see **tens of megabytes** after unzip, you likely extracted
> into your whole storefront tree or grabbed the wrong archive.

---

## 0. Recommended PHP extensions

The connector self-checks the PHP environment and surfaces the
result on **Tools → Connect to Seekmodo** (under *Diagnostics*),
once paired. None of these are install-time gates — the plugin
loads on PHP 7.4+ regardless — but each one matters for steady-state
behaviour. Skim this list before install so the diagnostics panel is
boring on day 1.

| Extension | Required? | Why it matters |
|---|---|---|
| `sodium` | **Required** | Pairing uses ed25519 to verify the Seekmodo callback. Missing sodium fails pairing outright. |
| `apcu` (with `apc.enabled=1`) | Strongly recommended | The connector caches short-lived gateway/browser tokens and circuit-breaker state in APCu. Without it, every storefront request repeats work — admin pages lag and transient gateway flicker becomes visible on the connector admin page even when the gateway is fine. |
| `opcache` (`opcache.enable=1`) | Strongly recommended | Standard PHP perf, not specific to Seekmodo. PHP reparses every request without it; the connector ships ~2k lines of code that don't need re-tokenizing on every page render. |
| `curl` | Required | Connector uses curl for outbound calls to `mcp.seekmodo.com`. |
| `openssl` | Required | TLS for the curl calls; also belt-and-braces for `random_bytes()` on hosts where libsodium's PRNG isn't available. |
| `mysqli` | Required | Zen Cart's standard DB driver. Already installed on any Zen Cart 1.5.8+ host. |
| `intl` (provides IDN) | Optional | Used to canonicalize internationalized storefront hostnames before sending them to the gateway's locked-domain check. Pure-ASCII shops don't need it. |

Quick check from the host:

```bash
php -v                                # need >= 7.4
php -m | grep -E 'sodium|apcu|opcache|curl|openssl|mysqli|intl'
```

If `apcu` is missing on **cPanel / EasyApache 4**:

```bash
yum install -y ea-php81-php-pecl-apcu     # adjust ea-phpXX to your runtime
```

If `apcu` is missing on **Debian / Ubuntu**:

```bash
apt-get install -y php8.1-apcu            # adjust 8.1 to your runtime
phpenmod apcu
systemctl restart php8.1-fpm apache2      # or nginx
```

If you're on **managed hosting** without shell access, paste this
ticket into your provider's support form (replace the version):

> Subject: please enable the apcu PHP extension
>
> Hello — our Zen Cart storefront uses the Seekmodo connector,
> which expects APCu to be loaded with `apc.enabled=1` (and
> `apc.enable_cli=1` if cron tasks call PHP directly). Could
> you install the `php-pecl-apcu` package for our PHP runtime
> and confirm `php -m | grep apcu` shows the extension loaded?
> Thanks.

After install, refresh **Tools → Connect to Seekmodo**; the APCu
row in the *Diagnostics* table should flip from yellow to green.

The same checks render on **Tools → Connect to Seekmodo →
Diagnostics**; the Plugins Library build does not report server
environment details to Seekmodo.

## 1. Download the plugin

Always download the **signed** zip from the
[Zen Cart plugin page](https://seekmodo.com/plugins/zen-cart)
(that page always shows the current release). For scripting, read
`platforms.zen_cart.latest` from
<https://seekmodo.com/plugins/manifest.json>:

```bash
# Replace VERSION with platforms.zen_cart.latest from manifest.json
VERSION=1.3.29
curl -fLO "https://seekmodo.com/plugins/seekmodo-zen-cart-v${VERSION}.zip"
curl -fLO "https://seekmodo.com/plugins/seekmodo-zen-cart-v${VERSION}.zip.sha256"
sha256sum -c "seekmodo-zen-cart-v${VERSION}.zip.sha256"
# expected: seekmodo-zen-cart-v${VERSION}.zip: OK
```

> **Don't grab the zip from a third-party mirror.** Numinix.com
> publishes a mirror with a separate signing chain; any other source
> is unverified. Prefer the Seekmodo.com download when the two
> disagree.

## 2. Copy the files and install through Zen Cart's Plugin Manager

Zen Cart's Plugin Manager does **not** upload zip files. Copy the
plugin tree onto the store first, then use Plugin Manager to register
it.

1. Unzip the downloaded package locally or in a temporary directory on
   the server.
2. Copy the package's `zc_plugins/Seekmodo/` and
   `zc_plugins/SeekmodoAiChatbot/` directories into the store's
   `zc_plugins/` directory. Preserve the versioned directory names
   (`zc_plugins/Seekmodo/v<X.Y.Z>/` and
   `zc_plugins/SeekmodoAiChatbot/v<chatbot-version>/`).
3. Log in to your Zen Cart admin (`/admin` or your renamed admin path).
4. Go to **Modules → Plugin Manager** (not **Tools**). There is no
   **Upload New Plugin** button; the copied plugin versions should
   already appear in the list.
5. Find the row labelled **Seekmodo** and click **Install**.
6. Approve the install confirmation. The Scripted Installer will:
   - Create the `Seekmodo Search` configuration group.
   - Seed `NUMINIX_SEEKMODO_*` configuration rows with safe defaults,
     including `MODE=off` and Enhanced native disabled.
   - Hide the configuration group from the admin sidebar by default
     — once paired, merchandising settings live on `admin.seekmodo.com`
     while connector mode stays a Zen Cart configuration value.
7. If you plan to use chat or ticket mail, install **Seekmodo AI
   Chatbot** from the same Plugin Manager list.

After install, the row should read `Seekmodo v<latest> — Installed`
(for example `Seekmodo v1.6.0 — Installed`).

> **Copying alone is not enough.** The plugin's storefront endpoints
> are not active until you click **Install** (first time) or
> **Update / Upgrade** (existing row) in Plugin Manager.

## 2a. Encapsulated endpoints, supported cores, and subdirectory catalogs

### How the endpoints work (v1.3.115+)

All public endpoint PHP stays inside the plugin tree. Nothing is
copied into the catalog root, the admin folder, or anywhere outside
`zc_plugins/`. Storefront requests are routed through Zen Cart's own
`index.php` front controller, with click-beacon fields captured at init
breakpoint 95 and endpoint dispatch at init breakpoint 179:

```text
https://<your-storefront-host><DIR_WS_CATALOG>index.php?seekmodo_endpoint=<name>
```

| `seekmodo_endpoint` | Purpose |
|---|---|
| `pair-callback` | **Required for Connect to Seekmodo** |
| `suggest` | Typeahead / suggest shim |
| `rich-suggest` | Same-origin rich suggest proxy |
| `click` | Click telemetry |
| `recommend` | Recommendation widgets |
| `forget-me` | Shopper forget-me |
| `index-trigger` | Seekmodo-scheduled full and delta pushes |

CLI maintenance scripts (`numinix_seekmodo_push_catalog.php`,
`numinix_seekmodo_index_delta.php`, `numinix_seekmodo_reconcile_cron.php`)
also live inside `zc_plugins/Seekmodo/v<X.Y.Z>/catalog/` and refuse to
run over HTTP. Run them from cron/CLI with the versioned path; after an
upgrade, update the version segment in your cron line (or use the
Seekmodo-scheduled trigger endpoint, which needs no cron at all).

### When this section applies

- **Every supported Zen Cart core** (2.1.0, 2.1.1, 2.2.1, 2.2.2, and
  2.2.3). All of them load active plugins from `zc_plugins`; older
  cores' search-hook differences are handled inside the observer (see
  [`PLATFORM_NOTES.md`](PLATFORM_NOTES.md)).
- You copied `zc_plugins/Seekmodo/` by **FTP, git, or rsync** instead
  of using Plugin Manager end-to-end — Plugin Manager's **Install**
  click is still required to register the plugin row and seed
  configuration.
- Your catalog lives in a **subdirectory** (e.g.
  `https://www.example.com/shop/`). That layout is fine — you do
  **not** put `/shop/` in the Seekmodo store-domain setting; pairing
  uses Zen Cart's `HTTPS_CATALOG_SERVER` + `DIR_WS_CATALOG`
  automatically, and the endpoint URLs above include `DIR_WS_CATALOG`.

### Recovery

If the plugin row is missing or inactive:

1. Download the latest signed zip from `seekmodo.com/plugins`.
2. Unzip it and copy the new `zc_plugins/Seekmodo/v<X.Y.Z>/` directory
   (and `zc_plugins/SeekmodoAiChatbot/` when using chat) into the
   store's `zc_plugins/` directory.
3. Open **Modules → Plugin Manager**. On the **Seekmodo** row, click
   **Install** (new) or **Update / Upgrade** (existing).
4. Run the verification curl below — it must return **JSON**, not
   your storefront homepage HTML.
5. Go to **Tools → Connect to Seekmodo** and pair again.

```sql
SELECT unique_key, version, status FROM plugin_control WHERE unique_key = 'Seekmodo';
-- expect status = 1 and version = v<X.Y.Z>
```

### Verify the endpoint dispatcher before pairing

From any machine that can reach your storefront:

```bash
curl -s -X POST "https://www.example.com/shop/index.php?seekmodo_endpoint=pair-callback" \
  -H "Content-Type: application/json" -d "{}"
```

| Response | Meaning |
|---|---|
| JSON error envelope (e.g. `{"ok":false,...}`) | Dispatcher is live — proceed to §3 |
| Full storefront HTML (homepage) | Plugin not installed/enabled, or a rewrite strips the query — check Plugin Manager status |
| HTTP 404 | Plugin not installed, or `index.php` not routed for that path |

After pairing succeeds, confirm credentials landed:

```sql
SELECT configuration_key, configuration_value
FROM   configuration
WHERE  configuration_key IN (
  'NUMINIX_SEEKMODO_TENANT_ID',
  'NUMINIX_SEEKMODO_SHARED_SECRET'
);
```

## 3. Pair the storefront with your Seekmodo tenant

This is the one-click flow that round-trips your tenant ID and HMAC
secret without any copy-paste.

1. In Zen Cart admin, go to **Tools → Connect to Seekmodo** (added by
   the plugin's `admin/numinix_seekmodo_connect.php` page).
2. Click **Pair with Seekmodo**. The page redirects you to
   `https://seekmodo.com/connect?install_token=...&callback=...` with
   a one-time token.
3. Sign in to seekmodo.com (if you're not already), pick the tenant to
   bind to, and approve.
4. Seekmodo posts a signed payload back to your storefront's
   pair-callback endpoint
   (`index.php?seekmodo_endpoint=pair-callback`), which the plugin
   verifies against the public JWKS at
   `https://seekmodo.com/.well-known/jwks.json`.
5. On success, the plugin populates `NUMINIX_SEEKMODO_TENANT_ID` and
   `NUMINIX_SEEKMODO_SHARED_SECRET` in your Zen Cart database. It also
   sends a narrow one-way service registration to that paired tenant:
   the exact inbox/index-trigger endpoint URLs (including a catalog
   subdirectory), plugin versions, inbox capabilities, and catalog-push
   completion state. It does not send merchant settings,
   server-environment inventory, or promotion state, and it does not
   pull remote settings back into the store. The page shows a green
   "Paired" banner.

If anything fails, you'll see the cause inline — the most common is a
clock skew of more than 5 minutes between your Zen Cart host and the
gateway. NTP is your friend.

> Going manual? You can still set the two constants by hand from
> **Admin → Configuration → Seekmodo Search** if you've made the
> group visible. The pairing flow is preferred because it avoids
> exposing the secret in your terminal history.

## 4. Flip from `off` to Learning or Active

Mode is a merchant-local setting: open **Admin → Configuration →
Seekmodo Search** and set `NUMINIX_SEEKMODO_MODE` to `shadow`
(Learning) or `active`. It takes effect immediately — the Plugins
Library build does not accept remote mode changes.

| Zen Cart value | Meaning | What it does |
|---|---|---|
| `off` | Disabled | Bypass — stock native Zen Cart search only; no gateway calls. The optional Enhanced native replacement is off by default; explicitly enabling it chooses plugin-ranked database results instead. |
| `shadow` | Learning | Safe soak: Seekmodo runs in the background for telemetry / comparison, but **shoppers still see stock native Zen Cart results** unless Enhanced native has been explicitly enabled. Use this while you tune synonyms, pins, and catalog coverage. |
| `active` | Active (recommended) | Seekmodo powers storefront search. Auto-promotes shadow → enforce based on observed gateway health; auto-demotes on sustained failures. |

**If you are on Learning / shadow and search "looks wrong":** that is
expected — unless Enhanced native has been explicitly enabled, the
SERP is still stock native Zen Cart. Flip Mode to **Active** when you
are ready for shoppers to see Seekmodo ranking. You can switch back to
Learning any time without reinstalling.

On a brand-new install, `Active` self-promotes from `shadow` to
`enforce` after about 50 successful storefront searches with the
gateway healthy. You can watch the promotion in
`<docroot>/logs/numinix_seekmodo.log` if `NUMINIX_SEEKMODO_DEBUG=true`.

## 5. Day-two checklist (catalog, languages, tuning)

After pairing, most merchant work happens in
<https://admin.seekmodo.com>, not in Zen Cart configuration screens.

1. **Index the catalog.** Set `NUMINIX_SEEKMODO_MODE` to `active`
   (or `shadow`) in Zen Cart configuration. In Zen Cart admin open
   **Tools → Connect to Seekmodo** and click **Run Full Reindex** under **Indexing & Sync**.
   Watch `logs/numinix_seekmodo_indexer.log`. CLI remains available
   from the plugin tree:
   `php zc_plugins/Seekmodo/v<X.Y.Z>/catalog/numinix_seekmodo_push_catalog.php --ack-quota`
   (or set `NUMINIX_SEEKMODO_PHP_BINARY` to your CLI path if the
   host hides `php` from FPM). Empty or stale indexes look like
   "search is broken" even when the connector is healthy — wrong
   near-matches (e.g. *Durban Dew* for *Frisian Dew*) usually mean the
   catalog was never fully pushed.
2. **Confirm languages.** Suggest labels follow the shopper's Zen Cart
   language (English / German / `deutsch` / Spanish / French packs
   ship in recent plugin releases). Catalog text is indexed from the
   store's default language unless you use Regions on a higher plan —
   keep German as the Zen Cart default if that should be the primary
   indexed language.
3. **Tune relevance without code.** In admin: synonyms, pins,
   redirects, banners, and deboosts. Changes apply on the next
   gateway snapshot pull (usually within a few minutes).
4. **Watch Analytics.** *Top queries*, *Zero results*, and *Top
   clicked products* tell you what to fix before (and after) leaving
   Learning.

The public HTML version of this guide lives at
<https://seekmodo.com/docs/zen-cart/install>.

## 6. Verify

Three checks. Two manual, one scripted.

### 6a. Plugin Manager smoke

**Admin → Plugin Manager**: row reads the version you installed (for
example `Seekmodo v1.3.29 — Installed`).

### 6b. Storefront smoke

Search for a known product on the storefront. Tail
`<docroot>/logs/numinix_seekmodo.log` while running the search:

```
2026-05-30T18:14:07Z  search backend=gateway  mode=enforce  ms=84  hits=12  status=200
```

In Learning / `shadow` you should still see gateway log lines, but
the HTML SERP stays native. In Active / `enforce` expect
`backend=gateway`. If the line says `backend=native` or doesn't
appear at all, see [`TROUBLESHOOTING.md`](TROUBLESHOOTING.md).

### 6c. Gateway-side telemetry

Sign in to <https://admin.seekmodo.com>, open **Analytics → Top
queries**, and confirm your test search appears. Click events arrive
within ~5 seconds.

## 7. Recurring maintenance

There isn't much. Search ranking is evaluated by the service when a
shopper searches, while connector mode and local settings remain in Zen
Cart; the circuit breaker handles transient gateway issues
automatically.

You do not need a cron for indexing. Seekmodo calls the encapsulated
index-trigger endpoint (`index.php?seekmodo_endpoint=index-trigger`)
on your configured indexer schedule to run the full catalog push, and
every 15 minutes to run the delta indexer. Admin →
Tools → Connect to Seekmodo → **Catalog Sync Schedule** shows the last
full push and the last trigger. If Seekmodo cannot reach the store for
26 hours, that row turns yellow; the fallback is a cron entry that runs
the CLI script inside the current version tree, e.g.
`php zc_plugins/Seekmodo/v<X.Y.Z>/catalog/numinix_seekmodo_push_catalog.php`.
Because the path is versioned, update the version segment in your cron
line after each plugin upgrade.

When a new release ships, you'll receive an email from
`releases@seekmodo.com`. Copy the new versioned plugin directories
into `zc_plugins` and use **Modules → Plugin Manager** to upgrade —
the Scripted Installer detects the existing version and upgrades
cleanly, preserving config rows. Prefer
<https://seekmodo.com/plugins/zen-cart> for the signed package.
Detail in [`UPGRADE.md`](UPGRADE.md).
