# Seekmodo AI Chatbot for Zen Cart — changelog

## v1.1.15 — 2027-01-01

### Removed

- The local Zen Cart Chats and Tickets admin consoles and the dashboard ticket widget are removed. Staff manage shopper conversations, live takeover, assignment, and tickets in the centralized Seekmodo inbox at `admin.seekmodo.com/inbox`. Upgrading removes the two admin menu pages and their admin-profile permissions. Support Ticket Mail remains because it configures the store mailbox that forwards customer email into that workflow.

### Fixed

- The paired connector again publishes the exact encapsulated inbox endpoint, capabilities, and plugin version the centralized Seekmodo inbox needs, including stores installed in a catalog subdirectory. The registration is one-way and does not include merchant settings or server-environment inventory.
- When a shopper has picked a vehicle, chat product search uses the same fitment filter as storefront search and rechecks returned products in the store. Direct catalog lookups, sitemap results, and linked product recommendations are checked the same way, so chat no longer offers a part made for another vehicle, including when the local catalog search is used as a fallback.
- Chat status checks and messages once again keep the shopper's Zen Cart session alive while the chat is open, without saving over login, cart, or order changes made by another page.
- A slow first chat answer that arrives just after login no longer sends the browser back to the pre-login session; on Zen Cart 2.1.1 and 2.2.3 it no longer empties that session's cart.
- If a chat resumes after the stored session has expired, the request's language and currency are still available for support-ticket email. Shopper-owned state such as the cart and login still comes only from the stored session.
- The MCP fee helper closes the session when no usable cart is present.
- Answers about store policies link the store's actual policy page when the local knowledge backup answers. A link that names a retrieved page is anchored to that page instead of an invented address.
- A correct answer that mentions contacting the store no longer counts as a chatbot failure. Policy answers no longer end with an irrelevant request to verify email or open a ticket only because the policy itself says to contact the store.
- Support-ticket and verification email works from the encapsulated chat/inbox API endpoints when the store uses Zen Cart mail. Those endpoints run before Zen Cart loads its email-template language values; the mailer now loads them itself instead of failing before the message is sent.

## v1.1.14 — 2026-12-29

### Fixed

- **Upgrading or uninstalling now removes every file that chatbot v1.1.1 copied into the store.** Three were left behind: two email templates with another shop's name, which Zen Cart used for the store's support emails, and an old customer portal script. A template you made your own is kept. The same cleanup also runs on a new install.
- **A chat request in the background no longer undoes what the shopper just did.** When one overlapped another page load, it could bring back the cart of an order that had just been placed, send the shopper to the home page instead of the order confirmation, or drop a product that had just been added.
- Questions about returns and refunds are answered from the store's own return policy. The chatbot could give the steps for cancelling an order instead, or miss the policy when the question named a type of product.
- Order questions in the chat are answered with the store's own name for the order status.
- The chatbot leaves out a store tool whose `identity` setting has a mistake, and a store's own order lookup always needs a login.
- Uninstalling also removes the permissions that admin profiles had for the plugins' pages.
- A message with invalid characters is no longer blank in reply emails.

## v1.1.13 — 2026-12-28

### Added

- The chatbot uses tools that the store registers with Numinix MCP and marks for shoppers, without any change to this plugin. Needs Numinix MCP 1.0.18. See `docs/CUSTOM_MCP.md`.

### Changed

- The rules and tools that only fitted one gift store are gone. That store now supplies them itself.

### Fixed

- **Security fix.** Update as soon as you can.

## v1.1.12 — 2026-12-27

### Fixed

- **Security fix.** Update as soon as you can.

## v1.1.11 — 2026-12-27

### Fixed

- **Security fix.** Update as soon as you can.

## v1.1.10 — 2026-12-27

- Security fix. Update as soon as you can.

## v1.1.9 — 2026-12-26

- Fixed: installing no longer stops with MySQL error 1366 on a store whose settings tables are latin1 and whose MySQL runs in strict mode. Some setting descriptions held an arrow character that latin1 cannot store.

## v1.1.8 — 2026-12-26

- Added: the chatbot answers from the pages of the store's own website. Seekmodo reads the site every night, and each shopper message now brings the matching passages, with their page links, to the assistant. This needs no setup. When Seekmodo has no page for the question, the folder that Rebuild KB fills is used as before.
- Changed: the built-in rules fit any kind of shop. They told every store's assistant about engraving, gift wrap and photo uploads, and named policy topics most stores do not have. The assistant now sees only the topics the store's own MCP publishes; a gift store keeps its photo and gift wrap rules.
- Changed: the default Additional Prompt Rules are three short rules. **Upgrading replaces the old default rules unless the merchant edited them.** Edited rules stay as they are.
- Fixed: the assistant no longer says a store does not offer something only because a search found nothing.
- Fixed: the assistant no longer quotes the price of another product. When Seekmodo found no match, the store's own search ran without the product name and returned the newest products.
- Fixed: the assistant no longer offers products without photo upload as products that support it.
- Fixed: a price without a currency uses the store's default currency. It was shown as British pounds.
- Fixed: the assistant no longer makes up opening hours the store does not publish.
- Fixed: a question that names an ecommerce platform no longer gets unrelated products. A built-in list of platform names forced a product search.
- Fixed: the chat no longer asks a guest to verify an email address for a support ticket on a store without a support email address.

## v1.1.7 — 2026-12-25

- Fixed: the list of past chats and tickets no longer stops for every shopper on a busy store. Requests without a chat ID were counted as one shopper, so a store refused them after 3,600 a day. They now count per IP address.
- Fixed: the store no longer stops with a PHP fatal error (`Interface "Numinix\Mcp\Tool" not found`) when the Numinix MCP plugin's files are on the server but the plugin is not active.
- Changed: the widget asks for past chats and tickets when its panel opens, not on every page view.

## v1.1.6 — 2026-12-25

- Security: an email address a shopper only typed is no longer stored as verified or linked to the customer account it belongs to. An address counts as verified only after the shopper enters the emailed code, or when it is the signed-in account's own address. A different address replaces the old one without keeping its verified mark or customer link. Chat transcripts are emailed only to verified addresses, and a shopper's chat list shows only chats with a verified address.
- **Upgrade note:** upgrading clears the verified mark and customer link from all existing chats, except tickets opened by email. Older versions stored typed and proven addresses the same way, so the rows cannot be told apart. The chats and addresses stay in the inbox.
- Fixed: array values in the address of a posted admin page no longer write PHP warnings.
- Fixed: a request that saves the same chat twice reads the stored chat again, instead of stopping with a duplicate-entry database error.
- Fixed: chat and ticket emails show the store's own name. The templates carried another store's name, logo and tagline.
- Fixed: the cron commands on the Settings and Support Ticket Mail pages name the installed version, and the color pickers are visible.
- Fixed: Rebuild KB and the scheduled commands for ticket mail, automatic archiving and post-chat analysis work again. They stopped with a PHP fatal error (`Trait "Zencart\Traits\NotifierManager" not found`) because they did not register Zen Cart's class autoloader.
- Fixed: Rebuild KB no longer writes a PHP warning for Zen Cart's Ask a Question page, or stores that page's "Call for price" wording in place of its normal text. Press Rebuild KB once after upgrading.
- Fixed: settings, mail passwords, staff replies and notes that contain `&`, `<`, `>` or `"` are kept as typed. They were stored and sent HTML-encoded, and text settings were encoded once more on every save. Values saved by an older version stay as they are until you enter them again.
- Fixed: when a code cannot be sent or verified, the chat's contact form shows a message written for the shopper.
- Fixed: the chat window keeps the newest message in view when the ticket or email panel opens, no longer asks for an email address after the ticket is open, and does not repeat the "no one is available" message. The staff console's live-reply hint follows whether the shopper is online.
- Fixed: Rebuild KB finds the PHP command line when the store runs under PHP-FPM or CGI.
- Fixed: the storefront chat button is a real button with a label, so it works from the keyboard and with screen readers.
- The manifest declares `minZcVersion` 2.1.0.

## v1.1.5 — 2026-12-24

- Fixed: hostile array values in public chat endpoint JSON, widget routing input, inbox API action parsing, and admin page request input are treated as empty or invalid instead of causing PHP array-to-string warnings. Settings, Chats, Tickets, and Mail admin forms now use scalar-only request helpers.
- Fixed: the chat endpoint no longer returns exception context or internal exception text to shoppers; failures use stable public error codes.
- Fixed: cloud inbox payload parsing uses scalar-only conversion before ticket actions, so malformed payloads cannot create PHP warnings in ticket dispatch.

## v1.1.4 — 2026-12-20

- Fixed: saving a define page that is one part of a larger page refreshed a storefront URL that does not exist, so the real page's chat knowledge waited for the nightly crawl. `define_<x>.php` was always sent as `main_page=<x>`, but stores split pages into several define files (numinix.com's About Us loads `define_about_us_about_numinix.php`, `define_about_us_meet_our_team.php`, and `define_about_us_why_choose_us.php`). The refresh now uses the page named after the file when it exists; otherwise the page whose module or `tpl_<page>_default.php` template names the file, directly or through a `FILENAME_` constant; otherwise the longest page name the file name starts with. Pages from encapsulated plugins count. A file no storefront page shows is not sent, and the nightly crawl covers it. Found by Codex review of the numinix.com v1.1.3 upgrade.

## v1.1.3 — 2026-12-20

- Chat knowledge refresh: EZ-Page add, edit, delete, and status toggle, and Define Pages Editor saves, send the page's storefront URL to Seekmodo's `knowledge.refresh` tool so chat sees the change without waiting for the nightly crawl. EZ-Page saves use Zen Cart's `NOTIFY_ADMIN_EZPAGES_UPDATE_LANG_INSERT` / `_UPDATE` notifiers; deletes, status toggles, and define-page saves have no core notifier and are recognised from the admin POST. URLs come from `zen_catalog_href_link()` (SEO-URL modules apply). The call runs after the save, once the admin redirect has been sent and the connection closed (`fastcgi_finish_request()` on PHP-FPM, `litespeed_finish_request()` on LiteSpeed, `Connection: close` with `Content-Length` on mod_php and other SAPIs), so a slow gateway never delays the save; failures go to the PHP error log, and HTTP 409 (chat knowledge crawl not active) is silent.
- Fixed: installing the chatbot logged two PHP warnings on Zen Cart 2.2.2 (`Constant FILENAME_SEEKMODO_AI_CHATBOT_SETTINGS already defined`, and the same for `..._CHATS`), because the plugin's admin `extra_datafiles` defines those constants before the plugin's root `filenames.php` defines them again. `filenames.php` now guards every define. Found by the Numinix Zen Cart plugin testbed.
- Fixed: on Zen Cart 2.2 the chatbot settings page stopped with a PHP fatal error (`Undefined constant "BOX_TOOLS_SEEKMODO_AI_CHATBOT_SETTINGS"`) and the Tools menu showed raw constant names, because Zen Cart 2.2 does not load an encapsulated plugin's legacy `define()` language files. The settings page now requires its language file like the chats, mail, and tickets pages, and `admin/includes/languages/english/extra_definitions/lang.seekmodo_ai_chatbot.php` carries the menu labels. Found by the Numinix Zen Cart plugin testbed.
- Fixed: the Settings, Chat, Tickets, and Mail admin pages logged Zen Cart 2.2's "This page requires updates for the next Zen Cart version" deprecation because they built their own HTML head; they now load core `admin_html_head.php`.
- Fixed: every chatbot HTTP call (LLM adapters, MCP client, Seekmodo search, tickets, and knowledge refresh) logged PHP 8.5's `curl_close()` deprecation; it is now called only on PHP 7.x.
- Manifest `zcVersions` now declare Zen Cart 2.1.0, 2.2.1, and 2.2.2 (`v210`, `v221`, `v222`), the versions this release passes on the Numinix Zen Cart plugin testbed; 1.5.8 and 2.0.x are no longer declared.

## v1.1.2 — 2026-12-14

### Zen Cart Plugins Library remediation

- Encapsulated chat, inbox-api, and portal-token endpoints inside `zc_plugins` through Zen Cart's init system; direct plugin-file web execution returns 403.
- Removed installer writes to catalog root, admin includes, sibling `admin*` directories, e-mail template directories, and `admin/index_dashboard.php`; upgrades/uninstall clean marker-verified legacy copies without touching merchant replacements or unrelated sites.
- Removed mutation/disablement of the unrelated legacy OpenaiGptChatbot plugin.
- Added complete uninstall cleanup for plugin configuration, admin pages, transcript/dedupe tables, chat session caches, rate-limit state, KB caches, and uploaded widget icons.
- Hardened the public chat endpoint with bounded JSON, action allowlists, session ownership rotation, per-IP/session/global rate limits, and Retry-After responses.
- Covered inbox HMAC signatures with timestamps and replay protection.
- Fixed Markdown/HTML escaping in admin chat consoles so shopper messages cannot execute script in an admin browser.
- Added a storefront privacy notice before chat content is sent to the configured AI/provider and removed Google Fonts / passive third-party asset loads.
- Minimised product-search telemetry and chat transcript mirroring: no raw customer id in mirror payloads; e-mail is included only after shopper verification; IP/user-agent/session values are pseudonymous or coarse classes.
- Removed hidden Numinix-host-only tools and brand-specific prompt behavior.
- Restored PHP 7.4-compatible syntax and fixed installer method compatibility with supported Zen Cart cores.

## v1.1.1 — 2026-11-21

- Tickets admin page sends the action with every proxy call.
- Proxy allows attachment_get, participants_add/remove, and macros_list.
- Ticket-resolved FAQ learning and inbox open_from_session improvements.
- Catalog-fit prompt improvements and store-context handling.
- Widget agent icon, colors, live-agent inbox, ticket mail, and Shopify-style launcher behavior from earlier releases.
