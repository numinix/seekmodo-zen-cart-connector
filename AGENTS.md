# AGENTS.md — Seekmodo Zen Cart connector

Rules for AI agents and operators working in this repository.

## Production release gate (Jeff approval)

Do **not** tag a release, run `tools/build_release.py` for production
publish, merge a release auto-PR that updates the live download, or
otherwise ship a merchant-facing Zen Cart connector build without Jeff
explicitly approving in the current chat (e.g. "ship it", "deploy",
"go live", "approve release").

Temp branches, commits, and open PRs are fine. If Jeff only asked to
implement or fix, stop after the PR / local package and wait.

Also enforced globally via the Cursor user rule
`connector-release-approval.mdc`.

## Version cuts

Before copying a new `zc_plugins/Seekmodo/vX.Y.Z` tree or tagging a release, follow [docs/version-cut.md](docs/version-cut.md) (includes the `no_picture` suggest-thumb regression smoke).

## Publishing a release to seekmodo.com

Every connector release that merchants download from
<https://seekmodo.com/plugins/zen-cart> must update **all** of the
following. Skipping any step leaves the public download page stale.

### 1. Connector code + changelog (this repo)

- [ ] Bump `pluginVersion` in `zc_plugins/Seekmodo/vX.Y.Z/manifest.php` when the **plugin code** changes.
- [ ] Add an entry to [`CHANGELOG.md`](CHANGELOG.md) and
      `zc_plugins/Seekmodo/vX.Y.Z/CHANGELOG.md`.
- [ ] Update [`connector-docs/zen-cart.yaml`](connector-docs/zen-cart.yaml) if install/usage steps changed.

### 2. Build the signed zip

From this repo root (requires Node.js, Python + PyYAML, Composer, and
the operator release-signing key):

```bash
python tools/build_release.py \
  --manifest-path ../seekmodo/services/marketing-site/public/plugins/manifest.json
```

For a **docs-only repack** at the same plugin version (README.html /
license.txt / packaging — no PHP changes):

```bash
python tools/build_release.py \
  --skip-key-vendor \
  --manifest-path ../seekmodo/services/marketing-site/public/plugins/manifest.json
```

Use `--skip-docs` only in emergencies. Never ship without production
signing (`signed_with` must not be `dev-ephemeral`).

### 3. Marketing-site changelog (seekmodo monorepo)

**Required.** The download page changelog is **not** generated from
this repo. After every publish, update the `VERSION_HISTORY` array in:

`seekmodo/services/marketing-site/app/(marketing)/plugins/zen-cart/page.tsx`

Add a row for the released version (newest first) with date + a
one-paragraph merchant-facing summary distilled from `CHANGELOG.md`.
The page reads `manifest.json` for the download button but **hardcodes**
version history — if you skip this step, seekmodo.com shows an outdated
changelog even when the zip is current.

Also sync [`seekmodo/services/marketing-site/content/support-kb/site-plugins-zen-cart.md`](../seekmodo/services/marketing-site/content/support-kb/site-plugins-zen-cart.md) when the download URL or install steps change.

### 4. Deploy

Commit the zip + sidecars + `manifest.json` + marketing-site page
changes to `numinix/seekmodo` `main`. The seek-api01 push webhook
redeploys marketing-site (~2 minutes).

Alternatively: `python tools/build_release.py --auto-pr` opens an
auto-merging PR into `numinix/seekmodo` (still requires step 3 for
`VERSION_HISTORY` in a follow-up commit if not done in the same PR).

## Publishing a release to Numinix.com

Merchants can also download from **Numinix.com** (product
`Seekmodo for Zen Cart`, `products_id=2044`). Numinix packages its own
zip via `Numinix\PluginRelease\Releaser` — separate from the signed
seekmodo.com artefact.

### When to run

Run this only after the full release matrices for **both** zctest
contracts pass on the exact origin default-branch commit, the signed
merchant bundle has been built from that same clean commit, the connector
tag is on GitHub (`git push origin vX.Y.Z`), and seekmodo.com publish
(steps 1–4 above) is complete.

The matrix artifacts are component packages: the Seekmodo artifact does
not contain the chatbot tree, and the chatbot artifact does not contain
the connector tree. Before publishing, prove that the merchant-facing
bundle contains both matrix-tested plugin trees byte-for-byte. The
component `.zip.evidence.json` sidecars must sit beside the component
zips:

```bash
python tools/verify_release_bundle.py \
  --bundle dist/seekmodo-zen-cart-vX.Y.Z.zip \
  --component Seekmodo=C:/path/to/Seekmodo-vX.Y.Z-<commit>.zip \
  --component SeekmodoAiChatbot=C:/path/to/SeekmodoAiChatbot-vA.B.C-<commit>.zip
```

That writes `dist/seekmodo-zen-cart-vX.Y.Z.zip.evidence.json`. Then use
the evidence-gated Numinix publisher, dry-run first:

```bash
python tools/publish_numinix_release.py --tag vX.Y.Z \
  --matrix-summary C:/path/to/<connector-matrix>/matrix-summary.json \
  --chatbot-matrix-summary C:/path/to/<chatbot-matrix>/matrix-summary.json \
  --artifact dist/seekmodo-zen-cart-vX.Y.Z.zip \
  --skip-zencart-com --dry-run

python tools/publish_numinix_release.py --tag vX.Y.Z \
  --matrix-summary C:/path/to/<connector-matrix>/matrix-summary.json \
  --chatbot-matrix-summary C:/path/to/<chatbot-matrix>/matrix-summary.json \
  --artifact dist/seekmodo-zen-cart-vX.Y.Z.zip \
  --skip-zencart-com
```

The publisher fails closed unless both matrix evidence sets are eligible
for the same commit and same contiguous Zen Cart claim, the bundle
evidence ties the exact zip to both component matrix artifact hashes,
the origin default-branch HEAD is the evidenced commit, and any existing
remote tag peels exactly to that commit. `--skip-zencart-com` is
required: the exact artifact is synchronized and submitted after the
Numinix release instead of letting the legacy broad drain upload a
server-normalized zip.

Dry-run first. `description` in that payload is the Numinix download
blurb **and** the zen-cart.com changelog. It must be the full
`CHANGELOG.md` section for that version (every Changed / Added / Fixed
bullet), not `Release X.Y.Z`.

The script builds that text itself. It refuses a missing heading, an
empty section, and an explicit `--description "Release X.Y.Z"`.
Subsection headings stay `###` (for example `### Changed`). An older
parser treated the first `###` as the end of the section, sent nothing,
and Numinix stored `Release X.Y.Z` — that is what 1.3.92 published.
Do not pass a one-line placeholder to get past the check.

The one-paragraph summary in seekmodo.com `VERSION_HISTORY` (step 3)
is a different page. It does not fill the Numinix or zen-cart.com notes.

This calls `release_plugin` on `https://www.numinix.com/mcp/`, which
clones `numinix/seekmodo-zen-cart-connector`, uses or creates the git
tag, archives into `free_download_manager/`, inserts a
`free_download_manager` row, and updates `products_model`.

If product `2044` has **Zen Cart.com Plugin ID** `2441` set, Releaser
also queues a zen-cart.com Plugins Library update. Do not drain that
row with the broad legacy queue drain for a normal release. First read
the exact `download_filename` from the release result/history and correct
the Numinix download with the testbed's
`tools/sync_exact_release_artifact.py` (when the product deliberately uses
its legacy noncanonical download name, verify that name and pass
`--allow-noncanonical-remote-name`); then dry-run and submit exactly
that one queue row with the testbed's
`tools/submit_exact_marketplace_release.py`, passing the verified merchant
bundle as `--artifact` and the evidence-derived version list. The broad
drain is manual recovery tooling only after every pending row has been
intentionally reviewed.

### Zen Cart.com Plugins Library

- **First listing is always manual** (Submit New Plugin on zen-cart.com).
- After moderator activation, set **Admin → Catalog → product → Zen Cart.com Plugin ID**
  to the numeric `id=` from `downloads.php?do=file&id=NNNN` (Seekmodo = `2441`).
- Subsequent releases auto-queue updates only when that field is set.
- Normal release submission is the targeted exact-artifact flow in the
  zc-plugin-testbed `tools/submit_exact_marketplace_release.py` wrapper.
  The broad command
  `python numinix.com-local/scripts/publish_zencart_com_release.py --drain-numinix-queue`
  is manual recovery tooling only: it submits **only the latest pending
  version per product**, ACKs older pending rows as `skipped`, and can
  upload a server-normalized zip rather than the exact matrix-bound
  merchant bundle.
- Inventory / backfill helpers:
  `inventory-zencart-com-plugins.py`, `backfill-zencart-com-plugin-ids.sql`

Ensure `manifest.php` `'pluginId' => 2441` so store Plugin Managers can
detect updates after the listing is live.

### Auth

Set `NUMINIX_MCP_BEARER` or rely on
`numinix.com-local/config/server-access.local.json` →
`mcp_plugin_release.bearer_token`.

### Initial product setup (one-time)

Scripts live in `numinix.com-local/scripts/`:

- `setup-seekmodo-zen-cart-product.php` — product row, categories,
  attributes, git_url
- `fix-seekmodo-zen-cart-attributes.php` — repair helper if attribute
  clone fails

Product image: `images/seekmodo-for-zen-cart.png` (from
seekmodo.com plugin banner assets).

Categories / filter facets: Free Zen Cart Plugins (182), Zen Cart
Search Modules (197), Zen Cart Plugins (219), plus Platform / Plugin
Type display attributes for category listing filters.

Optional **$130 one-time installation** uses Installation option 22
(`attributes_price_onetime=130` on value “Installation”, default
“I will install myself”).

## Where to look first

| Task | Path |
|------|------|
| Install guide (source) | [`docs/INSTALL.md`](docs/INSTALL.md) |
| Zip documentation template | [`../seekmodo/packages/connector-docs/`](../seekmodo/packages/connector-docs/) |
| Download manifest | [`../seekmodo/services/marketing-site/public/plugins/manifest.json`](../seekmodo/services/marketing-site/public/plugins/manifest.json) |
| Public changelog UI | [`../seekmodo/services/marketing-site/app/(marketing)/plugins/zen-cart/page.tsx`](../seekmodo/services/marketing-site/app/(marketing)/plugins/zen-cart/page.tsx) |
