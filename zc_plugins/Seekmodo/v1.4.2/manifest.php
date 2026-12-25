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
    'pluginVersion' => 'v1.4.2',
    'pluginName' => 'Seekmodo',
    'pluginDescription' => 'AI product search, typeahead, recommendations, vehicle fitment, Ask AI, and Shopper Chat for Zen Cart. Configurable from the Zen Cart admin with guided installation checks and one-click pairing via Admin &rarr; Tools &rarr; <b>Connect to Seekmodo</b>. Falls back to native Zen Cart search if the platform is unreachable.',
    'pluginAuthor' => 'Numinix',
    'pluginId' => 2441, // zen-cart.com downloads.php?do=file&id=2441
    'minZcVersion' => '2.1.0',
    'zcVersions' => ['v210', 'v211', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.4.2 (2026-12-25): Fixes the blank Connect to Seekmodo page. Sort by honors a choice that matches the store default. Settings messages say they were saved in this store. Array values sent to the Connect page no longer write PHP warnings. Bundles Seekmodo AI Chatbot v1.1.6, a security fix: an email address typed in chat is no longer treated as verified, and the upgrade clears the verified mark and customer link from stored chats.',
    'github_repo' => 'https://github.com/numinix/seekmodo-zen-cart-connector',
    'pluginGroups' => [],
];
