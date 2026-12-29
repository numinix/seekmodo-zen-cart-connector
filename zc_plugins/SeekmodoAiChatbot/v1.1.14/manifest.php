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
    'pluginVersion' => 'v1.1.14',
    'pluginName' => 'Seekmodo AI Chatbot',
    'pluginDescription' => 'AI chatbot with live agent takeover, ticketing/inbox, multi-provider merchant-controlled LLM access (OpenAI, Claude, or Deepseek), catalog search, and optional store MCP tools. Ships in the Seekmodo connector package and requires merchant configuration before use.',
    'pluginAuthor' => 'Numinix / Seekmodo',
    'pluginId' => 0, // Bundled component; no separate zen-cart.com listing.
    'minZcVersion' => '2.1.0',
    'zcVersions' => ['v210', 'v211', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.1.14 (2026-12-29): Old files that chatbot v1.1.1 copied into the store are now all removed, on upgrade, uninstall and a new install.',
    'github_repo' => 'https://github.com/numinix/seekmodo-zen-cart-connector',
    'pluginGroups' => [],
];
