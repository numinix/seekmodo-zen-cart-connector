<?php
/**
 * Seekmodo Search connector manifest.
 *
 * Routes Zen Cart storefront search, catalog indexing, suggestions, and
 * privacy-minimised analytics through the Seekmodo service after the
 * merchant pairs the store. Operational mode and connector settings are
 * merchant-local Zen Cart configuration values; this Plugins Library
 * build contains no self-updater, remote settings channel, or installer
 * writes outside zc_plugins.
 *
 * Native Zen Cart search remains available as the fallback whenever the
 * connector is off, unpaired, or the service cannot be reached.
 */
return [
    'pluginVersion' => 'v1.4.1',
    'pluginName' => 'Seekmodo',
    'pluginDescription' => 'AI product search, typeahead, recommendations, vehicle fitment, Ask AI, and Shopper Chat for Zen Cart. Configurable from the Zen Cart admin with guided installation checks and one-click pairing via Admin &rarr; Tools &rarr; <b>Connect to Seekmodo</b>. Falls back to native Zen Cart search if the platform is unreachable.',
    'pluginAuthor' => 'Numinix',
    'pluginId' => 2441, // zen-cart.com downloads.php?do=file&id=2441
    'zcVersions' => ['v210', 'v211', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.4.1 (2026-12-24): Adds an opt-in managed-deployment activation path for connector and bundled-chatbot versions already present on disk. The setting remains off by default, uses Zen Cart\'s scripted installer, and is intended for git-synced storefronts where deploying files is the approved upgrade action. Bundles Seekmodo AI Chatbot v1.1.5.',
    'github_repo' => 'https://github.com/numinix/seekmodo-zen-cart-connector',
    'pluginGroups' => [],
];
