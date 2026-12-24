# Version-cut checklist (Zen Cart connector)

Short practical gates before copying `zc_plugins/Seekmodo/vX.Y.Z` → the next patch/minor version or tagging a release.

## Do not ship while a behavioral fix is open

- Do **not** cut / publish the next version while a behavioral fix PR for the current latest tree is still open or unmerged.
- Land the fix on the latest tree first (or cut the new version **from** the fixed tree after merge).

## Diff critical suggest paths

When copying a new version tree from the previous one, diff at least:

- `catalog/includes/functions/numinix_seekmodo_typeahead_lib.php` — image helpers (`numinix_seekmodo_is_no_picture_url`, `numinix_seekmodo_is_placeholder_suggest_image_url`, `numinix_seekmodo_prefer_catalog_over_placeholder_suggest_image`, `numinix_seekmodo_suggest_product_image_url*`)
- `catalog/includes/classes/observers/NuminixSeekmodoSuggestObserver.php` — hydrate / `no_picture` / template-spacer skip JS

Confirm `no_picture.(gif|png|jpg|webp)` is still treated as a miss and never wins over catalog `products_image`. Confirm template spacer `x.gif` / `includes/templates/` is also a miss and does not clobber a working gateway thumb.

## Run the no_picture regression smoke

```bash
php tests/test_no_picture_suggest_thumbs.php
php tests/test_suggest_dirslash_htaccess.php
php tests/test_endpoints_no_request_method_mutation.php
```

The smokes discover the highest `zc_plugins/Seekmodo/v*` tree automatically. Run them before tagging / releasing. The DirectorySlash htaccess smoke guards the proxy-first `/v1/suggest` POST path (empty dropdown when Apache 301s away the body).

## Fix belongs in connector main

Never land KIP / demo-only overlays for this class of bug. The fix ships in `numinix/seekmodo-zen-cart-connector` so every tenant gets it.

## Post-release verify

On a host with empty or missing local `/images` (or missing Image Handler thumbs) but real catalog originals:

1. Hit suggest / `seekmodo_action=images` for products that have `products_image`.
2. Expect catalog original URLs (or empty string) — **never** `no_picture.gif` (or other `no_picture.*`) when a catalog image exists.
