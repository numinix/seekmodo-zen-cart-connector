<?php
/**
 * Seekmodo Search connector ???????? manifest.
 *
 * Routes Zen Cart's storefront search, indexer cron, and click beacon
 * through the Seekmodo platform at https://mcp.seekmodo.com. Settings
 * live on the tenant site at https://admin.seekmodo.com ???????? this plugin
 * is intentionally thin and pulls its operational policy down from the
 * gateway each request.
 *
 * The plugin is mode-aware (off / active / shadow / enforce) and
 * degrades gracefully ???????? if the gateway is unreachable while in
 * `enforce` mode, the storefront falls back to the native Zen Cart
 * `LIKE` search per the graceful-degradation contract in the Seekmodo
 * project plan. The default `active` mode hands control to an
 * internal state machine that auto-promotes shadow????????enforce based on
 * observed gateway health and auto-demotes on sustained failures, so
 * operators don't have to flip modes manually.
 */
return [
    'pluginVersion' => 'v1.3.108',
    'pluginName' => 'Seekmodo',
    'pluginDescription' => 'AI product search, typeahead, recommendations, vehicle fitment, Ask AI, and Shopper Chat for Zen Cart. 100% customizable from the Zen Cart admin (Seekmodo Concept 4 UI) with live Desktop/Mobile previews, guided installation checks, and one-click pairing via Admin &rarr; Tools &rarr; <b>Connect to Seekmodo</b>. Falls back to native Zen Cart search if the platform is unreachable.',
    'pluginAuthor' => 'Numinix',
    'pluginId' => 2441, // zen-cart.com downloads.php?do=file&id=2441
    'zcVersions' => ['v157', 'v158', 'v200'],
    'changelog' => 'v1.3.108 (2026-11-28): Redesigned Zen Cart admin UI for SM-169 Concept 4 parity across all 11 screens (Overview, Analytics, Settings, Search & Ranking, Typeahead, Recommendations, Ask AI & Chat, Vehicle Fitment, Merchandising, Installation Setup, Indexing & Sync) with live Desktop/Mobile previews, Restore default, and legacy Chat Inbox/Tickets cleanup. See CHANGELOG.md.',
    'github_repo' => 'https://github.com/numinix/seekmodo-zen-cart-connector',
    'pluginGroups' => [],
];
