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
    'pluginVersion' => 'v1.3.115',
    'pluginName' => 'Seekmodo',
    'pluginDescription' => 'AI product search, typeahead, recommendations, vehicle fitment, Ask AI, and Shopper Chat for Zen Cart. Configurable from the Zen Cart admin with guided installation checks and one-click pairing via Admin &rarr; Tools &rarr; <b>Connect to Seekmodo</b>. Falls back to native Zen Cart search if the platform is unreachable.',
    'pluginAuthor' => 'Numinix',
    'pluginId' => 2441, // zen-cart.com downloads.php?do=file&id=2441
    'zcVersions' => ['v157', 'v158', 'v200'],
    'changelog' => 'v1.3.115 (2026-12-14): Zen Cart Plugins Library remediation. Encapsulated storefront endpoints inside zc_plugins, removed installer writes to catalog/admin/email/system paths, removed self-update and remote settings channels, hardened unauthenticated endpoint abuse and chat XSS/cost controls, minimised shopper identifiers in telemetry, removed remote fonts/assets, added complete uninstall cleanup, restored PHP 7.4 compatibility, corrected stock notifier usage including the Zen Cart 1.5.7 search fallback, and added regression coverage. Bundles Seekmodo AI Chatbot v1.1.2.',
    'github_repo' => 'https://github.com/numinix/seekmodo-zen-cart-connector',
    'pluginGroups' => [],
];
