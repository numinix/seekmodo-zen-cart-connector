<?php
/**
 * Seekmodo AI Chatbot for Zen Cart.
 *
 * Bundled with the Seekmodo Zen Cart connector package. The chatbot is
 * versioned independently and has no separate Zen Cart Plugins Library
 * listing, so pluginId intentionally remains 0 (the search connector
 * carries listing ID 2441 for the package).
 */
return [
    'pluginVersion' => 'v1.1.2',
    'pluginName' => 'Seekmodo AI Chatbot',
    'pluginDescription' => 'AI chatbot with live agent takeover, ticketing/inbox, multi-provider merchant-controlled LLM access (OpenAI, Claude, or Deepseek), catalog search, and optional store MCP tools. Ships in the Seekmodo connector package and requires merchant configuration before use.',
    'pluginAuthor' => 'Numinix / Seekmodo',
    'pluginId' => 0, // Bundled component; no separate zen-cart.com listing.
    'zcVersions' => ['v158', 'v200'],
    'changelog' => 'v1.1.2 (2026-12-14): Zen Cart Plugins Library remediation. Encapsulated public endpoints inside zc_plugins, removed installer writes to catalog/admin/email paths and sibling admin directories, removed legacy plugin mutation and dashboard core edits, added complete uninstall cleanup for settings/tables/cache, hardened chat endpoint abuse controls and inbox replay protection, fixed Markdown XSS escaping, added storefront privacy notice, minimised identifiers sent to Seekmodo services, removed hidden host-specific tool behavior, and restored PHP 7.4-compatible syntax.',
    'github_repo' => 'https://github.com/numinix/seekmodo-zen-cart-connector',
    'pluginGroups' => [],
];
