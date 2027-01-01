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
    'pluginVersion' => 'v1.1.15',
    'pluginName' => 'Seekmodo AI Chatbot',
    'pluginDescription' => 'AI chatbot with centralized Seekmodo live-agent inbox and ticketing, multi-provider merchant-controlled LLM access (OpenAI, Claude, or Deepseek), catalog search, and optional store MCP tools. Ships in the Seekmodo connector package and requires merchant configuration before use.',
    'pluginAuthor' => 'Numinix / Seekmodo',
    'pluginId' => 0, // Bundled component; no separate zen-cart.com listing.
    'minZcVersion' => '2.1.0',
    'zcVersions' => ['v210', 'v211', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.1.15 (2027-01-01): Staff chat and ticket management moves to the centralized Seekmodo inbox, removing the local Zen Cart conversation consoles and adding exact inbox endpoint registration. Chat status checks and messages keep the shopper session alive again, and a slow first answer can no longer undo a login.',
    'github_repo' => 'https://github.com/numinix/seekmodo-zen-cart-connector',
    'pluginGroups' => [],
];
