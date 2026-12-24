# Upgrading the Seekmodo Zen Cart connector

The plugin's Scripted Installer handles version-to-version upgrades
cleanly: existing configuration rows are preserved, the new code path
ships alongside the old, and Plugin Manager flips the active version
to the new one once the install completes.

This file is the operator-facing change journal — what to expect, what
might bite, and how to roll back. The full per-version detail lives in
each version directory's `CHANGELOG.md`.

---

## Routine path: copy the complete package + Scripted Installer

**The supported update path on every claimed Zen Cart version is to
copy the complete package into `zc_plugins` and then use
Modules → Plugin Manager.** Zen Cart 2.x Plugin Manager has no upload
button. As of v1.3.115 the in-plugin auto-updater is removed from the
Plugins Library build: the plugin does not poll a release manifest,
does not download replacement code, and does not verify or apply
self-updates. Upgrades are always merchant-initiated through Zen
Cart's own Plugin Manager after the new files are copied onto the
store.

### Managed git-synced deployments (v1.4.1+)

The default remains the merchant-initiated Plugin Manager path above.
A host or agency that deploys the store itself with git/rsync can
explicitly set `NUMINIX_SEEKMODO_AUTO_ACTIVATE=true` in the store's
Zen Cart configuration. Only then, when a newer connector or bundled
chatbot version is already present on disk, the connector activates it
through the same scripted installer Plugin Manager uses. It does not
download code, poll a release manifest, or activate anything that was
not already deployed in `zc_plugins`; the file deploy remains the
approval boundary. Merchants installing the Plugins Library zip should
leave this setting `false`.

**One-time bootstrap:** the activator runs from the currently active
connector code, so a store upgrading from v1.4.0 or older cannot use it
to activate v1.4.1 itself. Activate v1.4.1 once through Plugin Manager.
Because the Seekmodo configuration group is hidden from the admin menu,
the managed operator can then enable future managed activation directly
in the store database:

```sql
UPDATE configuration
   SET configuration_value = 'true'
 WHERE configuration_key = 'NUMINIX_SEEKMODO_AUTO_ACTIVATE';
```

(Adjust the table name when the store uses a `DB_PREFIX`.)

After that one-time bootstrap, copying a newer versioned tree into
`zc_plugins` is sufficient; normal storefront traffic activates at most
one due plugin per request (connector first, then the bundled chatbot).
Managed deployments must add the new tree **alongside** the currently
active tree. Do not let rsync/git delete the active version before
activation: Zen Cart loads the activator from that active tree, so
deleting it first recreates the same activation deadlock. Prune the
previous version only after Plugin Manager or `plugin_control` shows
the new version active.

1. **Download** the new zip + sha256 sidecar from
   `seekmodo.com/plugins/` (or the Zen Cart Plugins Library listing).
   Verify with `sha256sum -c`.
2. Unzip the package and copy the new version directory
   (`zc_plugins/Seekmodo/v<X.Y.Z>/`, plus the new
   `zc_plugins/SeekmodoAiChatbot/` version when chat is installed)
   into the store's `zc_plugins/` directory alongside the old one.
3. Open **Modules → Plugin Manager**. The plugin row now shows
   **Update** as an action. Click it.
4. The Scripted Installer:
   - Reads the existing `NUMINIX_SEEKMODO_*` rows and preserves their
     values.
   - Adds any new rows the version introduces.
   - Removes files that older installers copied outside `zc_plugins`
     when they still carry the plugin's own markers (catalog-root
     `numinix_seekmodo_*.php` shims, `v1/` artifacts, legacy admin
     drops). Files the merchant or another plugin replaced are left
     untouched.
   - Updates `plugin_control.version` to the new value.
   - Bumps the active code path to the new directory.
5. Storefront traffic continues serving without restart.

> **Leftovers from the in-plugin updater era.** Versions before
> v1.3.115 offered an **Apply update** page, `.backup-<ver>` sibling
> directories, a daily `numinix_seekmodo_check_updates.php` cron, and
> a vendored `admin/release-signing.pub`. The v1.3.115+ installer
> removes plugin-marker-verified leftovers of those features on
> upgrade; any cron entries or rewrites you added yourself should be
> removed manually (see [`INSTALL.md`](INSTALL.md) §7 for the cron
> shape that still applies).

## Recovery path: `tools/install_redline_connector.py`

The Numinix-side operator script in the seekmodo monorepo
(`tools/install_redline_connector.py`) is the **bootstrap** /
**recovery** path — used when the tenant docroot has been wiped
(e.g. tenant repo `rsync --delete` clobbered the plugin tree, or
a fresh hosting provisioning needs the plugin laid down before the
admin page is reachable).  It is no longer the routine update path
as of v1.0.7; per
[`PROVISIONING.md`](https://github.com/numinix/seekmodo/blob/main/PROVISIONING.md)
§4 step 8 it stays as the recovery path only.

## Version notes

### v1.3.115

- **Plugins Library remediation.** All runtime code stays under
  `zc_plugins`; public endpoints dispatch through
  `index.php?seekmodo_endpoint=<name>`; installer no longer copies
  files into the catalog root, admin folders, e-mail template
  directories, `.well-known`, or `/etc/cron.d`, and no longer edits
  `admin/index_dashboard.php`. In-plugin self-update, remote settings
  pull, server-environment reporting, the dormant bot-check client,
  and hosted Google Fonts / brand assets are removed.
- **Privacy-minimised telemetry** (pseudonymous session/IP/customer/
  order tokens), signed click nonces, authenticated forget-me,
  inbox HMAC replay protection, chat rate limiting, and hardened
  admin Markdown rendering.
- **PHP 7.4+ throughout both plugins** (chatbot `executeUpgrade`
  signature fixed for Zen Cart 1.5.8+/2.0).

### v1.0.7

- **In-plugin auto-update** (Sprint 4 PR 2-4).  Tools menu now
  exposes a **Seekmodo Updates** page (sibling of *Connect to
  Seekmodo*) with a Check-for-updates button + one-click **Apply
  update** + per-backup **Roll back** action.  The page pulls
  `seekmodo.com/plugins/manifest.json`, compares the published
  version against the local install, and verifies the ed25519
  signature against the bundled public key.
- **Daily update-check cron.**  `tools/install_redline_connector.py`
  in the seekmodo monorepo now prints a daily cron line alongside
  the existing indexer cron.  The cron sets the
  `NUMINIX_SEEKMODO_UPDATE_NOTICE` sentinel which the admin shell
  reads to render a top-bar update banner.
- **Vendored release-signing public key** at
  `admin/release-signing.pub`.  Defence-in-depth: an attacker who
  hijacks `seekmodo.com` still cannot forge a manifest the plugin
  trusts.

**Bite watch:** if the Updates page reports "untrusted manifest —
manual upgrade required", the manifest's `sig_kid` doesn't match
the bundled public key.  This is intentional — a key rotation
needs to ship with a new connector release that bundles the new
public key, then admins re-install via Plugin Manager.  Apply +
Rollback won't bypass this gate.

### v1.0.6

- **Bot-check backend selector (W6c, P1-14 Phase B).**
  `RemoteConfig::writeThrough()` now mirrors **eight** keys from
  the gateway's `tenant.snapshot` payload (was seven), adding
  `bot_check_backend` → `NUMINIX_BOT_CHECK_BACKEND` (`legacy` |
  `gateway`, default `legacy`).  Operators flip this from
  `admin.seekmodo.com` once Phase B shadow validation passes.
- **Vendored bot-check client** at
  `catalog/includes/functions/numinix_bot_check_client.php`.
  Routes classify / nonce.issue / nonce.verify either at
  `bot-check.numinix.com` (legacy) or at the gateway's
  `BotCheck\*` tools when `NUMINIX_BOT_CHECK_BACKEND=gateway`.

**Bite watch:** v1.0.6 ships behaviour identical to v1.0.5 by
default (`legacy`).  The opt-in to `gateway` is a separate operator
action via `admin.seekmodo.com`, so an in-place file deploy does
NOT change classify behaviour.

### v1.0.5

- New constants `NUMINIX_SEEKMODO_DEFAULT_MODE` (default `active`) and
  `NUMINIX_SEEKMODO_INDEXER_SCHEDULE` (default `daily`). Both are
  seeded by the installer and are gateway-authoritative.
- `RemoteConfig::writeThrough()` mirrors them from `tenant.snapshot`.
- New helper `tools/render_indexer_cron.php` for managed-mode installs.

**Bite watch:** if you'd previously hand-tuned the `MODE` row to
`shadow` or `enforce` and never touched seekmodo.com's mode setting,
the v1.0.5 upgrade is still safe — `MODE` continues to override
`DEFAULT_MODE`. The new constant only matters when `MODE` is unset
(empty), which on existing installs it isn't.

### v1.0.4

- LTR P6 conversion-event helpers added. Storefront templates that
  call `numinix_seekmodo_mirror_add_to_cart` / `_purchase` from Zen
  Cart's notifier hooks start producing graded relevance labels.
- New `numinix_seekmodo_current_search_event()` accessor returns the
  most recent `(search_event_id, filter_by, filters, keyword)` tuple
  for the current request.

**Bite watch:** if you have custom storefront code calling
`numinix_seekmodo_mirror_impression()` directly, prefer the new
`numinix_seekmodo_mirror_serp_impression()` for SERP renders — it
threads the `search_event_id` automatically.

### v1.0.3

- Storefront tuning forwarded to gateway (typo / drop / query_by).
- Generic filter pass-through via runtime filter-mapping registry.
- Type-ahead through the gateway with surface-tagged click mirroring.

**Bite watch:** if your storefront uses non-standard URL params for
filters (e.g. `?type=…` instead of `?p_type=…`), register them at
boot — see [`FILTERS.md`](FILTERS.md). Without registration the
gateway sees no filter and your sidebar is effectively a no-op.

### v1.0.2

- Forwards shopper session / UA / IP so the bot-check classifier runs
  on every `/v1/search`. No operator action required.

### v1.0.1

- Pagination fix (cursor through every gateway page rather than just
  the first 10). No operator action required.

### v1.0.0

- Initial release.

## Migrating from `NuminixSeekmodo` (legacy unique_key)

Before May 2026 the plugin's `unique_key` was `NuminixSeekmodo` and
its source directory was `zc_plugins/NuminixSeekmodo/`. The May 2026
rename to `Seekmodo` was breaking — Plugin Manager treats unique_keys
as opaque IDs, so the `NuminixSeekmodo` row needs to go.

If you're upgrading **across** that rename:

1. Run the install flow for the new `Seekmodo` plugin as above.
2. The Scripted Installer detects the legacy `NuminixSeekmodo`
   `plugin_control` row and removes it (after archiving the legacy
   directory to `zc_plugins/NuminixSeekmodo.legacy-<ts>/`).
3. The configuration group's title is renamed from `Numinix Seekmodo`
   to `Seekmodo Search`. Existing constants (which already use the
   `NUMINIX_SEEKMODO_` prefix) are left as-is.
4. Verify by running `tools/probe_redline_seekmodo.py --env=<env>`
   from your seekmodo monorepo checkout (operator-only tool).

If you're scripting this against a multi-store deployment, Numinix's
`tools/install_redline_connector.py` (in the seekmodo monorepo) is the
canonical reference for the migration SQL. It's idempotent.
