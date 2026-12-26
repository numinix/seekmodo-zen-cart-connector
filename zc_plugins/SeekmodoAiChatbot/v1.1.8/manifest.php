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
    'pluginVersion' => 'v1.1.8',
    'pluginName' => 'Seekmodo AI Chatbot',
    'pluginDescription' => 'AI chatbot with live agent takeover, ticketing/inbox, multi-provider merchant-controlled LLM access (OpenAI, Claude, or Deepseek), catalog search, and optional store MCP tools. Ships in the Seekmodo connector package and requires merchant configuration before use.',
    'pluginAuthor' => 'Numinix / Seekmodo',
    'pluginId' => 0, // Bundled component; no separate zen-cart.com listing.
    'minZcVersion' => '2.1.0',
    'zcVersions' => ['v210', 'v211', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.1.8 (unreleased): The chatbot answers from the pages of the store\'s own website, which Seekmodo reads every night, and its built-in rules fit any kind of shop. Upgrading replaces the old default Additional Prompt Rules unless the merchant edited them.',
    'github_repo' => 'https://github.com/numinix/seekmodo-zen-cart-connector',
    'pluginGroups' => [],
];
