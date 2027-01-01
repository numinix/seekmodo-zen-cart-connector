# Seekmodo for Zen Cart - top-level changelog

## Unreleased

## v1.6.0 — 2027-01-01

Bundles **Seekmodo AI Chatbot v1.1.15**.

### Added

- **Vehicle search for parts stores.** Shoppers pick a year, make and model, and suggestions and search results show only the parts that fit, plus parts that fit every vehicle. They can remove the vehicle or search all products at any time. Switch it on under Vehicle Fitment on the Connect to Seekmodo page. The picker appears once your product-to-vehicle list is loaded in Seekmodo.
- **VIN lookup.** Shoppers can enter a VIN instead. It is off by default, because the VIN is sent to NHTSA, the US vehicle safety agency, to find the year, make and model.

### Changed

- **The centralized Seekmodo inbox can find the store's exact endpoints.** Pairing, opening Connect to Seekmodo, refreshing service status, or completing catalog sync registers only the exact inbox/index-trigger endpoint URLs, plugin versions, inbox capabilities, and catalog-push completion state with the paired tenant. This preserves catalog-in-subdirectory installs without sending merchant settings, server-environment inventory, or promotion state, and the store still never pulls remote settings.
- **Search results pages load faster.** The store now asks Seekmodo only for the product details it uses, compressed, and keeps one connection open while a page loads. The gain is largest for searches that match more than 250 products. Results and their order are unchanged.
- **Shadow mode no longer slows down long results.** A search that matched more than 250 products waited for every page, although only the first one is compared.
- **The Vehicle Fitment page shows real counts.** It always showed 0 products with fitment. It now counts them in the store, with the number of vehicles.

### Removed

- **The chatbot's local Chats and Tickets admin consoles are removed.** Staff manage shopper conversations, live takeover, assignment, and tickets in the centralized Seekmodo inbox at `admin.seekmodo.com/inbox`. Upgrading removes those two Zen Cart admin menu pages and their admin-profile permissions, along with the old dashboard ticket widget. The Support Ticket Mail settings page remains because it configures the store mailbox that forwards customer email into the centralized workflow.

### Fixed

- **The vehicle picker keeps overlapping year ranges distinct.** It reads the year start and end fields Seekmodo returns, so range options are selectable and choosing the longer range no longer selects the shorter one.
- **Chat follows the vehicle the shopper picked.** When vehicle fitment is on, chat product search uses the same fitment filter as storefront search and rechecks returned products in the store. Direct product lookups, sitemap results, and linked product recommendations are checked the same way, so chat does not offer a part made for another vehicle.
- **Chat stays connected when the shopper stays on one page.** Chat status checks and messages again keep the Zen Cart session alive, without saving over a login, cart, or order change made by another page.
- **A slow search suggestion or first chat answer can no longer undo a login.** When its response arrives after the login response, it does not send the browser back to the pre-login session or empty that session's cart.
- **A chat resumed after a break keeps the request's language and currency.** Support-ticket email no longer runs without them when the stored session has expired.
- **Restock order sync is accepted for signed-in customers.** The store sent the shorter shopper-correlation token where Seekmodo requires a separate opaque customer key, so the order batch was rejected. Guest orders still send no customer key.
- **Policy answers link the store's actual policy page even when the local knowledge backup answers.** The backup previously carried the policy text without the page address, and the chat now corrects a wrong invented page address when the answer names that policy page.
- **A correct answer that mentions contacting the store no longer turns into a ticket request.** The chat treated any "contact us" wording as a failure, so a policy answer could end with an irrelevant request to verify email or open a ticket.
- **Support-ticket and verification email works from the chat and central-inbox API endpoints when the store uses Zen Cart mail.** Those endpoints now run after Zen Cart has loaded the language and template values core mail needs, instead of failing before the message is sent.

## v1.5.7 — 2026-12-29

Bundles **Seekmodo AI Chatbot v1.1.14**.

### Fixed

- **Upgrading or uninstalling now removes every file that chatbot v1.1.1 copied into the store.** Three were left behind: two email templates with another shop's name, which Zen Cart used for the store's support emails, and an old customer portal script. A template you made your own is kept. The same cleanup also runs on a new install.
- The same goes for the `v1/suggest` folder that connector v1.3.92 to v1.3.100 made in the store.
- **A chat or search request in the background no longer undoes what the shopper just did.** When one overlapped another page load, it could bring back the cart of an order that had just been placed, send the shopper to the home page instead of the order confirmation, or drop a product that had just been added.
- Questions about returns and refunds are answered from the store's own return policy. The chatbot could give the steps for cancelling an order instead, or miss the policy when the question named a type of product.
- Order questions in the chat are answered with the store's own name for the order status.
- The chatbot leaves out a store tool whose `identity` setting has a mistake, and a store's own order lookup always needs a login.
- Uninstalling also removes the permissions that admin profiles had for the plugins' pages.
- A message with invalid characters is no longer blank in reply emails.

## v1.5.6 — 2026-12-28

Bundles **Seekmodo AI Chatbot v1.1.13**.

### Changed

- **Stores can add their own chatbot tools through Numinix MCP 1.0.18.** The chatbot no longer carries order tools and rules that only fitted one gift store. See `docs/CUSTOM_MCP.md` in the chatbot folder.

### Fixed

- **Security fix in the bundled chatbot.** Every store that uses the chat should update as soon as it can.

## v1.5.5 — 2026-12-27

Bundles **Seekmodo AI Chatbot v1.1.12**.

### Fixed

- **Security fix in the bundled chatbot.** Every store that uses the chat should update as soon as it can. Search is unchanged.

## v1.5.4 — 2026-12-27

Bundles **Seekmodo AI Chatbot v1.1.11**.

### Fixed

- **Security fix in the bundled chatbot.** Every store that uses the chat should update as soon as it can. Search is unchanged.

## v1.5.3 — 2026-12-27

Bundles **Seekmodo AI Chatbot v1.1.10**.

### Fixed

- **Security fix in the bundled chatbot.** Every store that uses the chat should update as soon as it can. Search is unchanged.

## v1.5.2 — 2026-12-26

Bundles **Seekmodo AI Chatbot v1.1.9**.

### Fixed

- **A first install no longer stops on older databases.** On a store whose settings tables are latin1 and whose MySQL runs in strict mode, installing stopped with MySQL error 1366, because some setting descriptions held an arrow character that latin1 cannot store. Both plugins now write only characters those tables can hold. Stores that already run Seekmodo are not affected.

## v1.5.1 — 2026-12-26

Bundles **Seekmodo AI Chatbot v1.1.8**.

### Fixed

- **Keyword redirects set in Seekmodo now work.** A search that matches a redirect rule opens the rule's page, such as "mug" opening the Mugs category. Before, the lookup always failed without a visible error, and the shopper saw the store's own search results. Redirects run only when Seekmodo serves the results, not in shadow mode, and add no request to an ordinary search. A merchant's rule wins over an automatic category match.

### Changed

- **The chatbot answers from the store's own website (chatbot v1.1.8).** Each shopper message brings the matching pages to the assistant, and its built-in rules fit any kind of shop. Upgrading replaces the old default Additional Prompt Rules unless the merchant edited them. See the chatbot's changelog.

## v1.5.0 — 2026-12-25

Bundles **Seekmodo AI Chatbot v1.1.7**.

### Added

- **Search banners, result filters and a no-results message on the search results page.** What the merchant sets in Seekmodo now shows on the results page without editing theme files: banners above the products, filters with counts, and the merchant's own message when a search finds nothing. Filters are ordinary links, so they work without JavaScript, can be bookmarked, and keep working through paging and sorting. A theme can choose the position with an empty element such as `<div id="seekmodo-filters"></div>`. Needs a gateway that supports it; with an older gateway, or in off or shadow mode, the page does not change. See `docs/SEARCH_DISPLAY.md`.

### Fixed

- **Theme filters no longer show another search's cached results.** For up to five minutes, `?keyword=shirt&brand=12` could show the unfiltered result for "shirt", or the reverse, because the cache ignored filters registered with `numinix_seekmodo_register_filter_mapping()`.
- **The chat's list of past chats and tickets no longer stops for every shopper on a busy store (chatbot v1.1.7).** The widget asked for that list on every page view without a chat ID, and the rate limiter counted all of those requests as one shopper, so a store refused them after 3,600 a day. They now count per IP address, and the widget asks only when its panel opens.
- **The store no longer stops when Numinix MCP is on the server but not active (chatbot v1.1.7).** The chatbot loaded part of the inactive plugin from disk, which ended every storefront page in a PHP fatal error.

## v1.4.2 — 2026-12-25

Bundles **Seekmodo AI Chatbot v1.1.6**, which contains a security fix. Upgrade both plugins.

### Security

- **An email address typed in chat is no longer treated as proof of identity (chatbot v1.1.6).** When a guest asked for a person, the chat was stored with the typed address marked verified and, if the address belonged to a customer, linked to that customer's account. An address now counts as verified only after the shopper enters the emailed code, or when it is the signed-in account's own address. **The chatbot upgrade clears the verified mark and customer link from all existing chats**, except tickets opened by email, because the stored rows do not show which ones were proven. Those chats stay in the inbox; staff can email a shopper again after the shopper confirms the address or signs in.

### Fixed

- **The Connect to Seekmodo page draws again.** The Overview stopped with a script error on a feature tile that has no local setting, which left the page blank and hid the pairing form.
- **"Sort by" honors a choice that matches the store's default listing order.** With the default set to 3, picking "Price - low to high" showed relevance order. "Recommended" still returns to relevance order when it is the default.
- **Settings messages say where the settings are.** The Connect page said settings were synced to the Seekmodo Gateway when they were saved only in the store.
- **Array values sent to the Connect page no longer write PHP warnings.** They are refused, and a stored setting of the wrong type falls back to its default.
- The Connect page has a doctype and language, and settings that only change the live preview are labelled "Preview only".
- The Connect page keeps its save and error messages on screen, the Search Mode menu opens, and the sidebar is styled.
- Chat and ticket emails show the store's own name instead of another store's branding, and the chatbot's cron commands name the installed version (chatbot v1.1.6).
- A chat request that saves twice no longer stops with a duplicate-entry database error (chatbot v1.1.6).
- Rebuild KB and the chatbot's scheduled commands run again, Rebuild KB stores the normal Ask a Question text, saved chatbot settings and staff replies keep ampersands, angle brackets and quotes as typed, and the chat's contact form explains a failed code to the shopper (chatbot v1.1.6).

### Changed

- Both manifests declare `minZcVersion` 2.1.0.

## v1.4.1 — 2026-12-24

Bundles **Seekmodo AI Chatbot v1.1.5**.

### Added

- **Managed git-synced storefronts can opt into automatic activation of already-local plugin versions.** Zen Cart normally requires a Plugin Manager click before a newly copied `zc_plugins/Seekmodo/vX.Y.Z` tree becomes active. Merchant-uploaded installs keep that default; when `NUMINIX_SEEKMODO_AUTO_ACTIVATE` is explicitly enabled, the connector detects the newest connector or bundled-chatbot tree already present on disk and activates one due plugin per request through the same scripted-installer path Plugin Manager uses. Activation is serialized with a database lock, re-checks `plugin_control` after the lock, seeds Zen Cart 2.2 scan metadata, and throttles installer failures instead of retrying on every page load. This closes the durable gap for managed storefronts whose git/rsync deploy updates plugin files without an admin click. The first v1.4.1 rollout still requires one manual Plugin Manager upgrade because older active versions do not contain the activator; after that bootstrap, later managed deployments can activate automatically as long as the currently active version tree remains on disk until activation completes.

## v1.4.0 — 2026-12-24

Bundles **Seekmodo AI Chatbot v1.1.5**.

### Fixed

- **Zen Cart 2.2.3 catalog pushes complete.** The catalog push, delta indexer, and restock push no longer assign `null` to Zen Cart 2.2.3's typed query-result resource after freeing a result, so the first page of products no longer ends in a fatal error.
- **Search pages start with the doctype again.** The click-reporting beacon is emitted only at the footer instead of header hooks that run before template output, avoiding quirks-mode rendering and `headers already sent` warnings on paired stores.
- **Public array probes cannot force log writes.** Request, JSON, and cookie values read by the connector and bundled chatbot are converted only after scalar checks. Invalid pair-callback probes are refused without writing attacker-triggered entries to the store error log.
- **APCu-less promotion state stays out of logs.** On hosts without APCu, visitor-influenced auto-promotion counters are stored under the connector cache instead of Zen Cart's logs directory, and uninstall cleanup still removes them.
- **APCu runtime state is installation-local.** Gateway outage/circuit-breaker state, first-push throttles, promotion counters, signed endpoint replay claims, browser-token caches, rate limits, and local result/rule caches now include a filesystem/database installation hash. One storefront in a shared PHP-FPM pool can no longer pause search, suppress pushes, or leak cached local data into another storefront that uses the same pool.
- **Mode `off` uses stock native search by default.** Enhanced Native is now off in the shipped default configuration, upgrades from pre-v1.4.0 reset the old seeded-on value once, and the Connect page explains that explicitly enabling it chooses plugin-ranked database results.
- **Zen Cart 2.2 search sorting responds to the shopper.** Non-default `disp_order` choices from the 2.2.x Sort by menu reuse the ORDER BY Zen Cart built for that choice in both gateway and Enhanced Native result sets; the default/reset choice keeps relevance ranking.
- **Relevance links stay within connector-supplied results.** `sort=relevance` is exposed only when the plugin actually replaced the search results, so stock native pages no longer change ordering between page 1 and page 2 on stores with legacy two-character default-sort settings.
- **Admin menu translations can load.** The Tools menu registration no longer predefines the English `Connect to Seekmodo` label before Zen Cart's language phase, allowing the packaged German, French, and Spanish labels to appear.
- **Release packaging fails closed on an incomplete zip.** The build validates that the bundled chatbot, rendered README, license, and substituted documentation version are present before checksums or signatures are produced.
- **Category redirects preserve the storefront origin.** Redirects keep a nonstandard port and use a raw `cPath` query string instead of a double-encoded `&amp;` entity.
- **Shopper-facing chat failures are generic.** The chat endpoint no longer exposes exception context or internal exception text in JSON responses.
- **Admin hardening matches the encapsulated build.** Connect-page AJAX and billing dismissal require valid security tokens, the unreachable self-upgrade form is removed, and the admin JavaScript reads the boot object and root element the page actually emits.

### Changed

- **Version numbering moves to v1.4.0.** This keeps update notices ahead of every published v1.3.x release on Zen Cart versions whose Plugin Manager compares versions as text.
- **Supported Zen Cart versions include the security releases.** Manifests now declare Zen Cart 2.1.0, 2.1.1, 2.2.1, 2.2.2, and 2.2.3.
- **Install documentation matches Zen Cart 2.x.** The readme and packaged merchant documentation instruct merchants to copy `zc_plugins` onto the store and open **Modules → Plugin Manager**, rather than naming a nonexistent upload button or the Tools menu. The readme now links the chosen Zen Cart support thread, omits internal development/release instructions, and enumerates the supported versions explicitly instead of implying unsupported Zen Cart 2.2.0.

## v1.3.118 — 2026-12-22

Bundles **Seekmodo AI Chatbot v1.1.4**.

### Fixed

- **Search pagination keeps local eligibility and counts together.** On stores whose search integration applies local exclusions before building an ordered `products_id IN (...)` query, the observer now treats that storefront SQL as authoritative instead of rebuilding the page from the raw gateway envelope. Discontinued, hidden, category-filtered, and attribute-filtered products can no longer inflate the result count or repeat or shift rows on later pages, and an intentional empty local intersection stays empty.
- **Relevance survives Zen Cart's default-sort injection.** A `FIELD(p.products_id, ...)` ordering captured from a hand-integrated search is recognized as relevance rather than as a shopper column sort, newly generated SERP links carry `sort=relevance` when no shopper sort was chosen, and legacy Redline `sort=20a` pagination remains relevance.
- **Explicit sorts are deterministic.** Shopper-selected column and custom sorts still reorder only the eligible result set, and price, name, date, and popularity ordering now ends in a unique `p.products_id` tie-breaker in both gateway and Enhanced Native paths.
- **Admin cloud links keep their absolute URL.** Chat Inbox, Tickets, Analytics, and Billing links now point at `https://admin.seekmodo.com` instead of relative storefront-admin paths when the connector uses the default gateway.

### Changed

- **Declared Zen Cart versions include the 2026-12-20 security releases.** The contracts and manifests now declare Zen Cart 2.2.3, 2.2.2, 2.2.1, 2.1.1, and 2.1.0, matching the current plugin-testbed support axis.

## v1.3.117 — 2026-12-20

Bundles **Seekmodo AI Chatbot v1.1.4**.

### Fixed

- **Saving one part of a split define page refreshes the right page.** Stores often split a page across several define files, such as an About Us page made of three `define_about_us_*.php` sections. Saving one of them in the Define Pages Editor asked Seekmodo to re-crawl `main_page=about_us_about_numinix`, a page that does not exist, so chat kept the old text until the nightly crawl. The refresh now finds the page that shows the file: the page it is named after, else the page whose module or template loads it, else the longest page name it starts with. Files no storefront page shows are left to the nightly crawl.

## v1.3.116 — 2026-12-20

Bundles **Seekmodo AI Chatbot v1.1.3**.

### Added

- **Chat sees EZ-Page and define-page edits right away.** Adding, editing, deleting, or toggling the status of an EZ-Page, or saving a page in the Define Pages Editor (shipping info, privacy, conditions, page 2–4, and the other public define pages), asks Seekmodo's `knowledge.refresh` tool to re-crawl that storefront page into the store's chat knowledge, instead of waiting for the nightly sitemap crawl. A deleted page's re-crawl removes it from chat knowledge. URLs come from Zen Cart's own catalog link helpers, so SEO-URL modules apply. The request is sent after the save completes and the admin redirect has been delivered (on PHP-FPM, LiteSpeed, and mod_php hosts alike), so a slow gateway never delays the save, and a failure is logged to the PHP error log and never blocks the save. Stores whose chat knowledge crawl is not active get a silent no-op.

### Changed

- **Declared Zen Cart versions now match the plugin testbed.** Both plugins' manifests declare Zen Cart 2.1.0, 2.2.1, and 2.2.2 (`v210`, `v221`, `v222`), the versions this release passes on the Numinix Zen Cart plugin testbed (contracts in `zctest/`). Zen Cart 1.5.7, 1.5.8, and 2.0.x are no longer declared because the testbed does not cover them; their compatibility code is unchanged.

### Fixed

- **Seekmodo AI Chatbot installs without PHP warnings.** Installing the chatbot on Zen Cart 2.2.2 logged `Constant FILENAME_SEEKMODO_AI_CHATBOT_SETTINGS already defined` (and the same for `..._CHATS`), because two plugin files defined the same admin page constants. Every define is now guarded.
- **Seekmodo AI Chatbot admin pages open on Zen Cart 2.2.** Opening Tools → Seekmodo AI Chatbot on Zen Cart 2.2 stopped with a PHP fatal error (`Undefined constant "BOX_TOOLS_SEEKMODO_AI_CHATBOT_SETTINGS"`), and the chatbot's Tools menu entries showed raw constant names, because Zen Cart 2.2 does not load an encapsulated plugin's legacy `define()` language files. The settings page now loads its own language file like the other chatbot pages, and the menu labels also ship in the `lang.*.php` format.
- **No Zen Cart 2.2 deprecation warnings on the chatbot admin pages.** The Settings, Chat, Tickets, and Mail pages built their own HTML head, so Zen Cart 2.2 logged "This page requires updates for the next Zen Cart version" on each; they now load Zen Cart's `admin_html_head.php` like the Connect to Seekmodo page.
- **No PHP 8.5 deprecation warnings from gateway calls.** `curl_close()` is deprecated in PHP 8.5 (it has done nothing since PHP 8.0), and every Seekmodo and chatbot HTTP call logged it, including the new knowledge refresh. It is now called only on PHP 7.x.

## v1.3.115 — 2026-12-14

### Zen Cart Plugins Library remediation

This release is a packaging, security, privacy, and compatibility remediation of the v1.3.111 Plugins Library review. It also bundles **Seekmodo AI Chatbot v1.1.2**.

### Added

- **Signed-in shoppers send banded profile signals for segments and offers (SM-223).** `shopper_context` now carries `customer_group`, `order_count`, `last_order_band`, `ltv_band`, and `country`. Values are banded rather than exact, and names, e-mails, and addresses are never sent. A store can add its own signals via `numinix_seekmodo_shopper_profile_extra()`. Skipped for Do-Not-Personalize and anonymous shoppers.

### Changed

- **All runtime code stays inside `zc_plugins`.** Storefront endpoints are now encapsulated Zen Cart init-system endpoints routed through `index.php`; the installer no longer copies endpoint files into the store root, admin folders, e-mail template folders, sibling `admin*` directories, `.well-known`, or `/etc/cron.d`, and no longer edits `admin/index_dashboard.php`.
- **Merchant-local configuration.** The Plugins Library build has no self-updater, does not download release manifests or replacement code, does not pull or accept remote settings snapshots, and does not send server-environment inventory to Seekmodo. Connector mode and UI settings are configured in Zen Cart.
- **Privacy-minimised telemetry.** Search, suggest, click, recommendation, and event payloads use tenant-scoped pseudonymous session/IP tokens and coarse user-agent classes rather than raw IP addresses, browser strings, or session ids. Referer query strings and fragments are stripped. Chat transcript mirroring no longer sends Zen Cart's sequential customer id, and e-mail is sent only after explicit shopper verification.
- **Storefront chat disclosure.** The chat widget now tells shoppers before the first message that chat content may be processed by the configured AI/provider and merchant support systems.
- **Safer indexing.** Indexer and maintenance scripts remain inside `zc_plugins` and refuse direct web execution. Seekmodo's signed index-trigger endpoint can still start catalog sync after pairing; merchants who prefer their own scheduler can configure cron manually.
- **Complete uninstall behavior.** Uninstall removes plugin-owned configuration keys/groups/admin pages, chat transcript tables, plugin caches, runtime artifacts, and marker-verified files left behind by pre-remediation installers. Unknown or merchant-replaced files are left untouched.
- **Chat email replies go through Seekmodo Tickets on paired stores.** An email reply from the chatbot's Chats page, or through the MCP `inbox_reply` tool, turns the chat into a Seekmodo ticket (or reuses its existing ticket) and sends the reply from that ticket, with the same sender and reply address as other ticket email. Portal shopper replies go onto the ticket when possible, falling back to the store SMTP notice if Seekmodo cannot be reached. Unpaired stores keep sending through their own mailbox.

### Fixed

- **Purchase telemetry posts the canonical events contract.** Click, impression, add-to-cart, and purchase mirrors use `event_type` / `product_id` inside the `events[]` envelope. Purchase lines send quantity, effective discounted unit price (including one-time charges), order currency, pseudonymised order id, and line-item metadata; zero-priced lines stay present. Ported from PR #197.

- **Installer/runtime compatibility.** Removed PHP 8-only syntax and installer signature incompatibilities so the connector supports PHP 7.4+ where the underlying Zen Cart version does; the chatbot manifests and source are BOM-free and lint cleanly.
- **Core notifier compatibility.** Cart telemetry listens to stock `NOTIFIER_CART_ADD_CART_END` (not the nonexistent `NOTIFY_*` spelling), the chat widget uses stock `NOTIFY_FOOTER_END`, and Zen Cart 1.5.7 search is handled through `NOTIFY_SEARCH_ORDERBY_STRING` before pagination because 1.5.7 lacks `NOTIFY_SEARCH_RESULTS`.
- **Unauthenticated endpoint abuse.** Removed public quota-stamping, bound forget-me/erasure requests to the authenticated shopper or a signed shopper-owned token, signed click nonces, enforced pair-token expiry, covered inbox signatures against replay, and added multi-dimensional chat rate limits.
- **Admin chat Markdown XSS.** Message rendering now escapes quote/attribute breakouts and unsafe links in both PHP and JavaScript renderers.
- **Passive third-party asset loads.** Removed Google Fonts and made Seekmodo branding opt-in/off by default; the suggest bundle no longer requests a remote logo by default.
- **Hidden host-specific behavior.** Removed Numinix-only conditional chat tools and brand-specific prompt behavior.
- **Cross-plugin/service isolation.** Removed pairing-time mutation of the legacy Ajax Auto Search Suggest setting, removed the hidden interception of that plugin's `ajax_search.php` endpoint, and removed the dormant standalone bot-check client from the shipping tree.
- **Packaging/provenance.** Corrected plugin versions, manifests, repository metadata, encoding, uninstall documentation, and package exclusions.

### Compatibility notes

- Seekmodo search supports Zen Cart 1.5.7, 1.5.8, and 2.0.x within those cores' supported PHP ranges (PHP 7.4+ for the connector). Seekmodo AI Chatbot supports Zen Cart 1.5.8 and 2.0.x.
- Upgrading from pre-v1.3.115 removes marker-verified legacy external files. If you manually installed cron entries that point at old catalog-root scripts, replace them with the current plugin-local commands documented in the install guide or use the signed Seekmodo index trigger.
- A deliberate migration exception remains for shopper-initiated erasure: the forget-me request sends both the new pseudonymous customer identity and the legacy numeric customer identity so data written by pre-remediation versions can be found and deleted. Ordinary telemetry does not send the raw numeric customer id.

## v1.3.114 — 2026-12-08

### Fixed
- **Suggest clicks are credited to the right search again.** v1.3.111 cached `/v1/suggest` answers for 5 minutes, shared across shoppers on the server and kept in the browser's `localStorage`. A cached answer replayed the first shopper's `meta.search_event_id`, so later shoppers' clicks trained ranking against someone else's search. It also hid each shopper's own recent searches, and on multi-language stores a browser cache hit could show links from the language the shopper had just left. Both caches are removed: every suggest request reaches the gateway, as before v1.3.111.
- **Connector updates now activate the new version.** After an update from the Seekmodo Updates or Connect page, the next admin page load was meant to run the new version's installer, but it looked for an installer class that does not exist, so Plugin Manager kept the old version active. The admin now runs Zen Cart's Plugin Manager upgrade for the version the update installed (and for the version a rollback restored), which runs its installer and makes it the active version.
- **The bundled Seekmodo AI Chatbot is activated after an update.** When an update installs a chatbot version newer than the active one, the admin upgrades the chatbot through Plugin Manager on the next page load (and the connector on the page after, since Zen Cart loads one plugin installer per request). A rollback that removes the active chatbot version moves it back to the newest version on disk. Stores without the chatbot are left alone. A failed upgrade is logged to the PHP error log and not retried until the next admin login.
## v1.3.113 — 2026-12-08

### Added
- **Seekmodo schedules catalog pushes, so stores need no cron.** The new catalog-root endpoint `numinix_seekmodo_index_trigger.php` accepts signed requests from the Seekmodo gateway (tenant HMAC, 5-minute timestamp window) and starts the full catalog push on the tenant's indexer schedule, or the delta indexer every 15 minutes, in the background. The store publishes the endpoint in its config snapshot only on the host that may index, so staging copies are never triggered. Runs of the same script no longer overlap on hosts with `flock`. The Seekmodo **Manual full reindex** button now starts the push on Zen Cart stores instead of only opening the quota window.
- **Catalog Sync Schedule health row.** Admin → Tools → Connect to Seekmodo shows the last full push and whether Seekmodo or a store cron runs it, and turns yellow when the last full push is more than 26 hours old, with the fallback cron lines when Seekmodo has not reached the store.

### Fixed
- **Cron lines no longer break when the plugin updates.** The catalog-root `numinix_seekmodo_push_catalog.php`, `numinix_seekmodo_index_delta.php` and `numinix_seekmodo_reconcile_cron.php` were full copies that looked for the store four folders above themselves, so run from the root they exited with code 2 and indexed nothing. They now run the newest installed `zc_plugins/Seekmodo/v*` copy, and the cron lines the plugin suggests name these root scripts instead of a version folder.
- **The plugin stops asking for a cron Seekmodo already covers.** While Seekmodo has triggered a push in the last 26 hours, the cron reconciler removes its own `/etc/cron.d` file and clears the cron notice. The notice now saves on stores without a `NUMINIX_SEEKMODO_CRON_NOTICE` row (previously nothing was stored) and drops the user column that cPanel cron jobs reject.

## v1.3.112 — 2026-12-08

### Fixed
- **Connector updates now install the bundled Seekmodo AI Chatbot.** The Seekmodo Updates page used to install only the `Seekmodo/` folder from the release zip, so stores kept running whatever chatbot they first installed and never got chat fixes. On stores that already have `zc_plugins/SeekmodoAiChatbot/`, an update now installs the chatbot versions in the zip, refreshes the store-root chat endpoints that are plain copies of an earlier chatbot (custom loaders are left alone), keeps a copy of the previous chatbot next to the connector backup, and rollback restores it. Stores without the chatbot are left as they are. This takes effect for updates applied from v1.3.112 or later.

## v1.3.111 — 2026-12-08

### Changed
- **Server-side gateway calls skip the Cloudflare proxy.** When the gateway URL is the production `https://mcp.seekmodo.com`, search, suggest, index, events, config snapshot, admin API, restock and gateway bot-check calls go to `https://direct.mcp.seekmodo.com` (same origin; 40-80ms instead of 150ms-3.8s per call through the proxy). Browser-facing URLs, MCP discovery, CSP and the stored gateway URL keep `mcp.seekmodo.com`. Custom gateway URLs are unchanged.
- **Suggest answers are cached for 5 minutes.** The same-origin `/v1/suggest` proxy shares the gateway answer across shoppers (APCu, or the file cache when APCu is missing), and the storefront keeps answers in `localStorage` (up to 60 queries). The cache key ignores session, user agent, IP and referer. Answers with recent searches, bot-flagged answers and empty answers are never stored.

### Fixed
- **Seekmodo AI Chatbot status polls no longer return 404 before a chat exists.** An open chat panel polls `chat_status` every 10 seconds, and a new chat has no saved row until the shopper's first message, so each poll returned `404 chat_not_found` (about 18,000 a day on one busy store). `chat_status` now answers `200 {"chat_found":false}` for a session with no chat, and the widget skips polls until the shopper has sent a message. Resumed chats load as before.
- **Legacy Ajax Auto Search Suggest no longer fatals under Seekmodo (NX-6103).** When Seekmodo is enabled, `ajax/ajax_search.php` short-circuits to `[]` instead of requiring the broken ZC 2.x search language bootstrap. Pairing also turns `AJAX_SEARCH_ENABLED` off when that Numinix plugin config row exists.
- **A slow gateway answer no longer forces native search for 5 minutes.** A search or suggest timeout still counts as one circuit-breaker failure but no longer sets the 5-minute origin-outage flag. Only connection failures, no response and 5xx do.

## v1.3.110 — 2026-12-02

### Fixed
- **Suggest wide overlay collapsed inside narrow search forms after theme style tokens.** Re-pin when position:fixed overlay styles are missing (`applyAnchor` cache hit), clear the anchor on disconnect, and pin during the loading skeleton.


### Added
- **Private forward threads in Seekmodo Tickets (admin).** Bundled AI Chatbot Tickets UI can open and continue Freshdesk-style forward threads (`forward_create` / `forward_reply`). Third-party recipients stay off the customer timeline.
- **Seekmodo AI Chatbot ticket-resolved FAQ learning.** Nightly `post_chat_analysis.php` only enqueues resolved tickets that had a bot-failure answer followed by a human admin reply; `PostChatAnalyzer` returns one `kb_fact` FAQ or a permanent skip. Inbox `open_from_session` opens a handed_off ticket when the assistant cannot answer. Requires Numinix MCP analysis.job source `ticket_resolved`.

### Changed
- **Seekmodo AI Chatbot catalog fit** — system prompt takes voice, currency, and order-help options from store context and the tools listed for the session (no hardcoded UK gift-shop engraving list). Numinix.com/.ca get digital order, license, and Zammad ticket helpers.

### Fixed
- **Storefront page loads no longer wait on the chatbot session.** Chat list, status, and reply requests release the Zen Cart PHP session before the Seekmodo call. A fee added to the cart reopens the session only for that update.

## v1.3.109 — 2026-11-30

### Added
- **Support for third-party Zen Cart `hideCategories` plugin.** Full catalog push (`numinix_seekmodo_push_catalog.php`), delta doc builder (`numinix_seekmodo_catalog_doc_lib.php`), and real-time indexer observer (`NuminixSeekmodoIndexerObserver.php`) safely detect `{prefix}hide_categories` (`visibility_status`) and exclude `visibility_status >= 2` (direct-link-only hidden category) products from Seekmodo search without erroring on stores without the plugin.

### Fixed
- **SM-173 / SM-177 Admin UI & Gateway sync hardening.** Switched connector config sync to `POST /v1/tenant.connector_config.set` (gateway-before-local write with `detail.field_errors` + `detail.reason` surfacing), preserved Cloud `chat_launcher` fields via fresh `pull()` and only sent `chat_launcher` when `chat.accent_color` is edited, keyed one-time gateway seeding (`NUMINIX_SEEKMODO_GATEWAY_SEEDED`) by `tenant_id`, fixed Merchandising rule-store `rule_id`/`payload`/`scope_value`/banner `position` handling, and labeled preview-only storefront controls.

## v1.3.108 — 2026-11-28

### Added
- **Redesigned Zen Cart Admin UI (SM-173 / SM-169 Concept 4 Parity).** Replaced the read-only snapshot screen with a full 11-screen Seekmodo Concept 4 admin workspace (`224px` sidebar, white surfaces, `#111827` charcoal, `#10B981` emerald, `#06B6D4` aqua, `SectionCard` layout):
  - **Workspace:** Overview, Analytics (`7d`/`30d`/`90d`), Settings
  - **Search & Discovery:** Search & Ranking (SERP), Typeahead / Suggest (with 5-layout visual picker), Recommendations (per-placement controls), Ask AI & Shopper Chat, Vehicle Fitment (YMM/VIN), Merchandising (Synonyms, Pins, Deboosts, Redirects, Banners)
  - **QA Hardening & SM-177 Switch-Over (SM-173):** Container-query grid stacking + scrollable tables, full Merchandising CRUD (gateway-aligned schemas for synonyms, pins, deboosts, redirects, banners), PRG + throttled `reindex_trigger` & `snapshot_refresh`, unified `defaultUiConfig()` schema + server-side validation, tenant-scoped `POST /v1/tenant.connector_config.set` sync (SM-177), storefront `default_sort` (`units_sold_lifetime:desc`), `typo_tolerance`, `show_branding`, `blocks()`, `custom_css` consumption, real `doc_count` catalog health check, and full purchase line-total (`unit_price * qty + onetime_charges`) telemetry.
  - **Manage:** Guided Installation Setup (PHP runtime, gateway pairing, storefront shims, Search Mode rollout) and Indexing & Sync
- **Live Desktop / Mobile (`350px`) previews & `Restore default`.** SERP, Typeahead, Recommendations, and Ask AI & Chat include live sandboxed `srcdoc` iframe previews and per-section `Restore default`.
- **In-admin config persistence & Gateway sync (`Numinix\Seekmodo\AdminApi`).** Persists UI/widget settings to `NUMINIX_SEEKMODO_UI_CONFIG`, syncs core `NUMINIX_SEEKMODO_*` configuration rows, and pushes gateway-owned settings via `POST /v1/tenant.connector_config.set` (SM-177) when paired.

### Changed
- **Centralized Chat Inbox & Tickets cleanup.** Removed legacy embedded Chat Inbox / Tickets admin page registrations on install/upgrade; retained storefront Ask AI & Shopper Chat widget configuration with quick-launch links to the centralized Seekmodo Chat Inbox and Seekmodo Tickets on `admin.seekmodo.com`.

## v1.3.107 — 2026-11-21

### Fixed
- **Seekmodo Tickets admin page sends the action with every call.** The shared ticket UI calls `request(action, body)`; the Zen Cart page glue (Tools → Seekmodo Tickets) only posted its first argument, so the proxy received a bare string and answered `bad_json`. The glue now merges the action into the body and still accepts a full payload object.

### Added
- **More ticket actions through the bundled AI Chatbot Tickets proxy.** `attachment_get` (download a ticket attachment), `participants_add` / `participants_remove` (CC people on a ticket) and `macros_list` (read saved replies) are now allowed. Tenant settings, macro editing, suppressions, quarantine, merge and bulk update stay in admin.seekmodo.com.

## v1.3.106 — 2026-11-20

### Changed
- **Gateway origin outage (Phase 1).** Transport errors and 5xx from mcp
  mark a 5-minute APCu outage flag so subsequent storefront calls skip the
  dead-gateway wait and fall back to native search immediately. Cleared on
  the next successful gateway response.

## v1.3.105 — 2026-11-19

### Fixed
- **Proxy-first suggest empty dropdown on LiteSpeed/EA-PHP.** Catalog `/v1/suggest` reads the SDK JSON body before the CSRF `POST→GET` rewrite. Flipping the method first emptied `php://input`, so the widget got an empty envelope while `?q=` still worked.
- **Cloudflare Speculation Rules (soft):** do not mint or clear the `sm_pid`
  Set-Cookie on `Sec-Purpose: prefetch` / `Purpose: prefetch`. CF returns
  `Cf-Speculation-Refused` (often a 503) when a prefetch response sets
  cookies. Zen Cart core `cookie_test` may still set cookies on some hosts.

## v1.3.104 — 2026-11-11

### Added
- **SSR SERP prefetch UX (Phase 3).** Autoboot `<seekmodo-suggest>` sets `prefetch-serp`. Advanced-search SERP requests with `Sec-Purpose: prefetch` (or `Purpose: prefetch`) skip gateway search, search-event stash, and SERP click beacons until the shopper actually views the page.

## v1.3.103 - 2026-11-11

### Fixed
- **Chat scroll stick-to-bottom.** Admin live console polls and storefront
  widget transcript refreshes no longer force the scrollbar to the bottom
  while someone is reading older messages. Auto-scroll only when near the
  latest turn (or when opening / sending).

## v1.3.102 - 2026-11-10

### Fixed
- **Chat endpoints survive deployment cleanup.** Enabled storefront startup repairs missing public chat, Inbox, and portal-token endpoints from the installed chatbot package. Existing deployment-tracked loaders are preserved.
- **Encapsulated chat bootstrap.** Resolve the correct catalog root when a public loader delegates to the installed plugin endpoint.

### Tests
- Cover endpoint removal and recovery, tracked-loader preservation, missing-source reporting, and UTF-8 greeting rendering.

## v1.3.101 - 2026-11-04 (proxy-first suggest file shim)

- **Empty suggest dropdown on Apache.** The SDK POSTs `{gateway}/v1/suggest` with no trailing slash. Shipping that path as a `suggest/` directory made Apache DirectorySlash / ErrorDocument 301 the request; browsers drop the JSON body and the widget paints an empty panel even though gateway suggest still works. Installer + `sync_catalog_shims.php` now deploy `v1/suggest.php` (and an extensionless `v1/suggest` copy), rewrite both slash forms to the file, and move any legacy `v1/suggest/` directory aside.

## v1.3.100 — 2026-11-04

### Fixed
- **Plugin Manager upgrade fatal on Zen Cart cores that ship `ScriptedInstallHelpers`.** Overriding `getConfigurationKeyDetails()`, `addConfigurationKey()`, and `deleteConfigurationKeys()` as `protected` violated PHP visibility rules when the trait declares them `public` (`Access level … must be public`). Those helpers are now `public` so Upgrade can load the installer.

## v1.3.99 — 2026-11-04

### Fixed
- **Proxy-first suggest on Apache no longer returns empty panels.** The SDK POSTs `{gateway}/v1/suggest` (no trailing slash). With Apache `DirectorySlash On`, that 301s to `/v1/suggest/` and browsers drop the JSON body, so the shim returns a 200 empty envelope and the dropdown looks dead even though gateway suggest still works. Installer + `sync_catalog_shims.php` now deploy `v1/.htaccess` and `v1/suggest/.htaccess` (`DirectorySlash Off` + rewrite to `index.php`) alongside the shim.

## v1.3.98 — 2026-11-03

### Tests

- Cover the post-pair catalog push fork and the guard that skips `catalog.prune` when a batch reports `failed > 0`.

## v1.3.97 — 2026-11-02

### Fixed
- Manifest parse error: literal `\n` between `pluginDescription` and `pluginAuthor` broke Plugin Manager installs.
- ScriptedInstaller method signatures aligned with Zen Cart 1.5.8+/2.x typed `ScriptedInstallHelpers` (`doInstall(): ?bool`, `getConfigurationKeyDetails(): array|bool`, `executeInstallerSelectQuery(): bool|queryFactoryResult`, looser `executeInstallerDbPerform` parameter types).
- Bundled Seekmodo AI Chatbot installer `doUpgrade($oldVersion = null): ?bool` for the same host compatibility.

## v1.3.96 - 2026-11-02 (AI Chatbot bundled)

### Added
- **Seekmodo AI Chatbot ships in the same zip** as Seekmodo search (`zc_plugins/SeekmodoAiChatbot`). One marketplace download; install both rows in Plugin Manager.
- **Chat launcher sync** — `tenant.snapshot` `chat_launcher` writes `SEEKMODO_AI_CHATBOT_LAUNCHER_JSON` (color, flair, one-time auto-open).
- **Email-to-ticket policy** — snapshot `inbox_create_unmatched` writes the chatbot config flag. Inbox discovery publishes create, mail status, and shopper actions. Mailbox passwords stay on the store.
- **Restock sync.** `numinix_seekmodo_push_restock.php` sends on-hand quantities and recent order lines to Seekmodo so the admin Restock page can suggest a reorder quantity. Customer ids are hashed. Cancelled and voided orders are left out. Quantities above one billion, the usual unlimited-stock sentinel, are capped so the snapshot still uploads.

### Fixed
- **Suggestions recover after a browser token expires (gateway-direct mode).** On a 401 the bundled SDK asked for a new token, but the page-level cache returned the same one while the shopper's clock still trusted it, so every keystroke stayed on 401s. The retry now bypasses that cache and calls `seekmodo:refresh`. The default proxy mode has no browser token and is unaffected.
- **Add-to-cart quantity on Numinix product URLs.** Cart telemetry no longer stores the products_id as the quantity when `NOTIFIER_CART_ADD_CART_END` leads with an empty argument and the SEO URL already carries `products_id`.
- **Shoppers no longer see the yellow suggest CORS notice.** A failed suggest request closes the dropdown. Store admin and the Seekmodo tenant admin opt in with `show-cors-notice="admin"` on the widget, or `<meta name="seekmodo:show-cors-notice" content="admin">`.

### Changed
- **Listing / Plugin Manager copy** names AI chatbot, live chat, and ticketing alongside search.

## v1.3.95 - 2026-10-24 (Suggestion price chips)

### Changed
- **Suggestion price chips match the products on screen.** A band such as $0–$20 is not offered when every suggestion is more expensive. Choosing a chip stays in the panel, and the chips follow the prices that were returned.

## v1.3.94 - 2026-09-30 (Spaced inch form)

### Fixed
- **Spaced `in` is searched with the other inch forms.** A six-inch query also matches catalog text written as `6 in`.

## v1.3.93 - 2026-09-30 (Unit abbreviations)

### Changed
- **Enhanced Native treats a number plus a unit abbreviation as the same measurement.** `6"`, `6 in`, `6-inch`, and `6 inches` match each other. Feet, yards, and metric units work the same way. A six-inch item does not match a six-foot query.

## v1.3.92 - 2026-09-29 (Suggest proxy-first default)

### Changed
- **Suggest is same-origin proxy-first by default.** Storefront metas
  emit stub `seekmodo:token=proxy-local` and `seekmodo:gateway` at the
  catalog origin so the SDK POSTs `/v1/suggest` (new catalog shim
  `v1/suggest/index.php`, deployed by ScriptedInstaller +
  `tools/sync_catalog_shims.php`). HMAC to mcp stays server-side —
  avoids browser CORS / adblock yellow notices.
- **Gateway-direct opt-in:** define
  `NUMINIX_SEEKMODO_SUGGEST_GATEWAY_DIRECT` as true to restore
  `seekmodo:refresh` + mcp gateway metas.

### Added
- **Publish shopper Store Context** — when `tenant.snapshot` includes a
  non-empty `chat_store_context`, write it through to
  `SEEKMODO_AI_CHATBOT_STORE_CONTEXT` so Seekmodo AI Chatbot picks up
  the one-time Seekmodo LLM draft (and later merchant edits) without
  wiping a local catalog seed while the gateway field is still empty.

### Fixed
- **CSP drop-in is idempotent** — `INSTALL/csp_seekmodo.php` only
  appends `mcp.seekmodo.com` / `*.seekmodo.com` when missing, so
  re-including the file (or stacking copies under
  `extra_csp_policies/`) cannot bloat the CSP header. Does not affect
  stores that use a custom DB-backed CSP (e.g. Keep It Personal).

## v1.3.91 - 2026-09-29 (SERP sort header label)

### Fixed
- **SERP sort header shows Relevanz only when relevance is active** —
  the Relevance menu injector no longer prepends Relevanz/Relevance
  into pagination or header language/currency menus that merely
  preserve a single `sort=2a` (or similar) in every link. Only real
  sort menus (2+ distinct `sort=` option values) get the Relevance
  choice, and the active-sort toggle rewrite is scoped to those
  menus. After choosing Artikelname / Product Name, the theme label
  stays visible and Relevanz no longer leaks into the listing header
  or top bar. Ticket #615985 (Cannapot).

## v1.3.90 - 2026-09-28 (cloud Inbox publish)

### Added
- **Cloud Inbox discovery** — when Seekmodo AI Chatbot is installed,
  `tenant.snapshot` push includes an `inbox` block (`api_url`,
  optional `mcp_url`, `plugin_version`, `capabilities`) so
  admin.seekmodo.com can HMAC-proxy the Chat Inbox. Transcripts,
  email, and BYOK stay on the store.

## v1.3.89 - 2026-09-28 (SERP shopper sort)

### Fixed
- **SERP sorting with Seekmodo enabled** — shopper `sort=` choices
  (name / price / model / date and asc/desc) re-order the Seekmodo
  result set instead of staying locked to relevance. Captures sort at
  advanced-search header start (before Zen Cart injects the store
  default) and reuses the theme's native `ORDER BY` so custom column
  mappings stay correct. Enhanced Native SERPs honor the same codes.
  Ticket #615985 (Cannapot).

## v1.3.88 - 2026-09-25 (pair opens in a new tab)

### Changed
- **Connect / Re-pair opens seekmodo.com in a new tab** (`formtarget=_blank`)
  so Zen Cart admin stays available. Close the Seekmodo tab when pairing
  finishes (same pattern as BigCommerce and Shopify).
## v1.3.87 - 2026-09-24 (over-quota PreferLocal after period reset)

### Fixed
- **Over-quota PreferLocal after period reset** — Zen Cart no longer
  leaves cloud Suggest stuck on Enhanced Native after the billing
  period rolls. `shouldPreferLocalSuggest()` clears a sticky whose
  stored `resets_at` is already past; `applyBillingSnapshot()` soft-
  probes `/v1/suggest` for an active `over_quota` sticky (WordPress
  ConfigPullCron parity) instead of refusing to clear; over_quota
  unpaid rechecks run every 5 minutes instead of daily. Do not stamp
  PreferLocal from a 402 envelope whose `resets_at` is already past.

## v1.3.86 - 2026-09-07 (broken suggest image recache)

- Images hydrate with `mark_dirty=1` queues catalog dirty ids for Typesense
  `image_url` re-push; set `images-hydrate-url` on suggest; drain gateway
  `pending_image_refresh_ids` on snapshot pull.
- Fix pending-image drain so it runs after cron reconcile (not only when
  reconcile throws).

## v1.3.85 - 2026-09-07 (recommendation hover stacking)

### Fixed
- Recommendations strip CSS/JS: horizontal scroll on a viewport wrapper with
  reserved bottom padding so theme product-card hover expansions are not
  clipped by following page sections (reviews, etc.).

## v1.3.84 - 2026-09-03 (multilingual Suggest locale filter)

- WordPress parity for multilingual storefronts: stamp `filter_by:
  lang:=<iso>` on suggest/search passthrough when more than one language
  is installed; wire client-side `i18n_filter` fetch hook so locale
  switches update suggest results and labels (ticket #615048).

## v1.3.83 - 2026-09-03 (add-to-cart telemetry caps)

- Mirror add-to-cart only on likely shopper cart actions (skip passive
  GET document views); 15-minute session+product dedupe, 30 ATC/session/day,
  120 ATC/IP/hour so cart-restore loops and scrapers cannot flood gateway
  conversion funnels.

## v1.3.82 - 2026-09-03 (Unified Suggest UI on EN / over-quota)

- Stop forcing legacy typeahead when unpaid/over_quota sticky.
- Keep `<seekmodo-suggest>` with `prefer-local` + same-origin EN fill.
- Enrich EN local rows (`image_url`) and emit `rows` from suggest shim.
- Vendor `@seekmodo/web-components` 0.4.7.

## v1.3.81 - 2026-09-02 (Suggest unpaid chrome + SERP total clamp)

- Unpaid / over-quota Suggest keeps the Seekmodo-styled box: do not
  destroy `<seekmodo-suggest>` on empty; merge typeahead-fallback on 402.
- Raise SERP pagination total to `count($productIds)` when Typesense
  `found` understates the listing IN-list (avoids "40 of 34" last-page
  overflow with infinite-scroll themes).

## v1.3.80 - 2026-08-31 (language-aware Suggest View all)

- Prefer `numinix_seekmodo_href_link_raw` for Suggest View all SERP URLs;
  detect /french, /fr, etc. path prefixes when catalog root is "/".
- Fix JS View all fallbacks that hardcoded unprefixed /index.php?....

## v1.3.79 - 2026-08-31 (suggest chrome i18n + WC bundle)

- Refresh vendored suggest web-components bundle; extend Suggest chrome
  i18n packs (`category_filter`, `related`, `try`, `page`, `article`,
  `tool`, `tools`) for EN/DE/ES/FR.

## v1.3.78 - 2026-08-29 (EN + live stock demote OOS)

- Enhanced Native default/popularity ORDER BY demotes out-of-stock
  first; gateway-sized live stock flags refine with
  `zen_get_products_stock` so attribute/master SKUs match storefront
  SOLD OUT (Cannapot indica SERP).

## v1.3.77 - 2026-08-27 (multilingual lang stamp)

- Stamp ISO 639-1 `lang` on indexed catalog docs and forward storefront language code on search/suggest/shopper_context so the gateway can filter multilingual results.

This file tracks what is in the **latest** released zip. The full
per-version detail lives next to the source under
zc_plugins/Seekmodo/v<X.Y.Z>/CHANGELOG.md.

## v1.3.76 - 2026-08-26 (typeahead product click PDP fallback)

- Product rows in `<seekmodo-suggest>` without a gateway `url` now
  navigate to the storefront PDP via `products_id` instead of falling
  through to a keyword SERP (RED-1880 Redline "upper hose").

## v1.3.75 - 2026-08-18 (SERP/suggest count parity)

- Sync legacy $es_products_id_2 total when Seekmodo rewrites SERP
  results so custom listing modules do not clobber the gateway count.
- Omit storefront NUMINIX_TYPESENSE_QUERY_BY on gateway SERP so
  found matches suggest (Redline-style 50 vs 52 divergence).

## v1.3.74 - 2026-08-18 (seekmodo_nocache write-through)

- `?seekmodo_nocache=1` still bypasses the cache read for a fresh
  gateway ranking, but now write-throughs the successful SERP /
  typeahead envelope so View All and later pages do not keep serving a
  stale TTL entry.

## v1.3.73 - 2026-08-17 (categories_id=0 no longer empties gateway SERPs)

- Zen Cart advanced search posts `categories_id=0` for "all categories".
  That was becoming Typesense `category_id:=0`, so `/v1/search` returned
  zero hits and the SERP fell back to store default sort while suggest still
  showed relevance-ranked results. Treat `categories_id=0` / `cPath=0` as
  unbound; search cache bumped to `sm_search_v4`; empty result envelopes are
  no longer cached.
## v1.3.72 - 2026-08-17 (Broad SERPs no longer OOM on live-stock hydration)

- SERP live-stock ranking no longer hydrates full catalog documents
  (including HTML descriptions) for every gateway hit. STRIN "guitar"
  (~10k results) was exhausting 1GB and returning HTTP 500.

## v1.3.71 - 2026-08-17 (Unfiltered SERP no longer clamps price to $0)

- Missing `pfrom`/`pto` are unbound instead of `0`. The previous
  default emitted `price:<=0` and collapsed "guitar" to a handful of
  free products while suggest still showed ~10k results.

## v1.3.70 - 2026-08-17 (Suggest thumbs flash then vanish)

- Hydration no longer paints Zen template spacer `x.gif` over working
  gateway thumbs. Catalog originals and the existing no_picture / Image
  Handler cache-miss path are unchanged.

## v1.3.69 - 2026-08-17 (Default suggest is the subscribed widget)

- Installer default is the split-rail `<seekmodo-suggest>` widget
  (`NUMINIX_SEEKMODO_SUGGEST_USE_LEGACY=false`). Plugin Manager
  upgrade also resets leftover `true` rows from recovery so paired
  stores stop shipping the old flat dropdown.

## v1.3.68 - 2026-08-17 (Typeahead prices show HTML tags)

- Strip Zen Cart `productBasePrice` spans from typeahead / suggest
  prices. The dropdown text-escapes the string, so leaving HTML in
  JSON printed tags like `<span class="productBasePrice">$28.00</span>`.

## v1.3.67 - 2026-08-17 (Catalog push QueryCache leak)

- CLI `push_catalog` no longer accumulates Zen Cart `QueryCache`
  mysqli results across unique keyset pages and per-SKU category
  lookups. Full catalogs (12k+ SKUs with HTML descriptions) finish
  without needing a 2GB `memory_limit`.

## v1.3.66 - 2026-08-15 (SERP click beacon slug-{id}?cPath=)

- **`pidFromHref` accepts product links that carry a breadcrumb
  `?cPath=`**. v1.3.59 rejected any href containing `cPath`, which
  also dropped Numinix listing URLs (`/slug-{id}?cPath=...`) so the
  SERP click beacon never fired. Still rejects `-c-N` and
  trailing-slash category rewrites.

## v1.3.65 - 2026-08-14 (Daily unpaid-recovery recheck)

- **Self-healing sticky denial** - `shouldPreferLocalSuggest()` now
  force-pulls `tenant.snapshot` at most once/day when a
  trial_expired/over_quota/cancelled sticky is set; clears it
  automatically once the gateway's `billing.status` reports `active`,
  so a resubscribe or trial extension restores cloud suggest without
  the merchant needing to click **Refresh snapshot**.

## v1.3.64 - 2026-08-13 (Suggest price-range rail)

- **Klevu QS parity** - split-rail suggest caps keywords/categories at 4
  and adds price-range filters that re-fetch products + categories.
  View all passes vanilla Zen Cart `pfrom`/`pto`; enforce SERP applies
  them as Typesense `price` `filter_by`. Vendors
  `@seekmodo/web-components` 0.3.17.

## v1.3.63 - 2026-08-12 (Suggest no_picture helpers)

- **Testable no_picture guards** - extract pure helpers used by suggest
  image URL resolution so CI/smoke can lock the v1.3.62 thumb behavior
  (catalog original over placeholder; never return `no_picture.*`).

## v1.3.62 - 2026-08-12 (Suggest thumbs ignore no_picture)

- **Ignore Zen no_picture for suggest thumbs** - treat `no_picture.*`
  from `zen_get_products_image()` as a miss and fall through to catalog
  `products_image` originals; never promote the placeholder.

## v1.3.61 - 2026-08-12 (Nonprod locked_domain may index)

- **can_index allows matched nonprod locked domains** - demo/staging tenants locked to demo.example.com can push catalog. Unlocked nonprod hosts stay blocked.

## v1.3.60 - 2026-08-12 (Language-pack BOM breaks suggest metas)

- **UTF-8 BOM mid-head closed head early** - including
  lang.numinix_seekmodo.php during suggest head injection emitted
  U+FEFF, which is not HTML whitespace. The parser closed head
  and moved seekmodo:* metas into body, so
  document.head.querySelector failed with tenant meta required.
  Language packs are BOM-free; pack includes are output-buffered.

## v1.3.59 - 2026-08-12 (SERP click beacon category-id poison)

- **`pidFromHref` rejects category URLs** — bare `-N` tails matched
  Zen Cart `-c-N` category slugs and stamped `categories_id` as
  `product_id` on Klevu / category-redirect SERPs, poisoning LTR
  first-click gates. Accept only `products_id=`, `-p-N`, `-N.html`.

## v1.3.57 - 2026-08-12 (Catalog push duration TypeError)

- **`record_indexer_run()` int cast** — `(int) $ms / 1000` produced a
  float under PHP operator precedence and fatals the `int $durationS`
  parameter after a successful full catalog push. Cast after dividing.

## v1.3.56 - 2026-08-12 (Catalog push OOM fix)

- **Keyset-paginated catalog scan** — `push_catalog` no longer
  `Execute()`s the full active-product JOIN in one shot. Zen Cart's
  query factory buffers every row; HTML descriptions pushed mid-size
  catalogs past the 256MB CLI memory_limit. Pages at the upsert batch
  size (capped at 500).

## v1.3.55 - 2026-08-11 (EN SERP uncap + legacy suggest URLs)

- **Legacy suggest on `/search/*` SERPs** — absolute catalog-root
  endpoint injection; no more relative `/search/numinix_seekmodo_suggest.php`
  404s. Legacy JS cache-bust + raw `&` in product URLs.
- **Enhanced Native SERP** — full COUNT + WHERE listing (no 48-id
  cap); multi-word AND typeahead; Reloaded/SBM `sortby` price/name
  codes honored for vanilla and Reloaded Zen Cart storefronts.

## v1.3.54 - 2026-08-10 (Enhanced Native SERP when unpaid / unpaired)

- **SERP Enhanced Native without the gateway** — unpaired, mode=off, and
  sticky unpaid (`trial_expired` / `over_quota` / cancelled) no longer
  skip the listing rewrite. Multi-field SQL retrieval ranks the SERP
  locally (same contract as Enhanced Native typeahead). Avoids Zen Cart
  native LIKE + default name sort dumping thousands of weak matches.

## v1.3.53 - 2026-08-10 (Suggest branded-theming CSS custom properties)

- **Suggest theming tokens** — rebundled `seekmodo_suggest.bundle.js`
  (`@seekmodo/web-components` 0.4.2). Adds `--seekmodo-suggest-accent`,
  `-header-bg/-color`, `-did-you-mean-bg/-border`, `-badge-bg/-color`,
  `-meta-bg/-color/-count-color`, `-cta-*`, `-dym-swap-*`,
  `-row-accent*`, and `-rail-bg` CSS custom properties so a storefront
  can fully brand the suggest dropdown from its own theme CSS. No
  defaults changed — zero visual change for installs with no
  overrides.

## v1.3.52 - 2026-08-10 (Admin billing notices)

- **Connect soft banner** while paired + sticky unpaid / quota /
  trial_expired / paused — Enhanced Native is fine / free; billing
  link to restore cloud. Soft amber for EN; red for paused.
- **Admin homepage caution** once per admin until dismissed for this
  denial episode; dismissals clear when cloud recovers so a future
  lapse can notify again. No sitewide nag after dismiss while sticky.
- Unpaired Enhanced Native–only installs are never warned.

## v1.3.51 - 2026-08-10 (EN local suggest on unpaid / 402)

- **Enhanced Native suggest when unpaid** — browser `/v1/suggest` HTTP
  402 (`trial_expired` / `over_quota`) no longer leaves a hung
  loading dropdown. Vendored `@seekmodo/web-components` 0.3.15 emits
  `seekmodo-suggest:empty` with `reason=quota`; sticky APCu/session
  gate skips cloud suggest and serves PHP Enhanced Native typeahead
  until a successful metered search/suggest clears it (resubscribe).
  Transient 5xx does not sticky-switch.
## v1.3.50 - 2026-08-09 (SERP default relevance sort)

- **SERP keeps Seekmodo relevance by default** — ignore Zen Cart's
  injected `PRODUCT_LISTING_DEFAULT_SORT_ORDER` (often name / `2a`)
  unless the shopper actually requested `sort=` in the URL.
- Adds a localized **Relevance** option to SERP sort menus
  (`sort=relevance`) so shoppers can return to Seekmodo ranking after
  choosing name/price/date (NS-26042 Cannapot).

## v1.3.49 - 2026-08-09 (SERP listing SQL parity)

- **SERP product grid uses Seekmodo SQL** — rewrite `$GLOBALS['listing_sql']`
  when swapping search results so `product_listing.php` pagination and
  the product grid match the Seekmodo count/order (fixes header "N search
  results" disagreeing with "1 – M of K items" native FULLTEXT listing).

## v1.3.48 - 2026-08-09 (Soft-guard live stock warnings on search)

- Soft-guard `zen_get_products_stock()` so missing `products_quantity`
  no longer floods PHP warnings during advanced search live-stock
  ranking; demote stale Typesense ids with no products row (NS-26042
  Cannapot).

## v1.3.47 - 2026-08-07 (CLI host fallback + suggest/SERP parity)

- **CLI indexer host** - fall back to Zen Cart `HTTPS_SERVER` /
  `HTTP_SERVER` when `HTTPS_CATALOG_SERVER` is unset so crons can
  satisfy the locked-domain index gate (Redline watermark stall).
- **Suggest / SERP parity** - PHP suggest payload now sends
  `serp_passthrough` + `include_products` (and `complete` for
  multi-word queries) so SerpPreview matches SERP products unless
  the SERP is on enhanced-native fallback.

## v1.3.46 - 2026-08-04 (German suggest labels on DE-primary shops)

- German-primary storefronts (`DEFAULT_LANGUAGE=german`) no longer ship
  English suggest chrome ("results for" / "SUGGESTIONS") while ES/FR are
  localized. Init falls back to `DEFAULT_LANGUAGE`; `suggestLabels()`
  reloads the active pack from disk (NS-26042 Cannapot).

## v1.3.45 - 2026-08-04 (Exact-part empty suggest alignment)

- **Suggest empty exact-part alignment** - when the query looks like a
  complete part token (AKS `looksLikeExactPartToken`, incl. `4-6340-20`),
  restrict `<seekmodo-suggest>` to `products,categories` and drop View-all;
  REST suggest shim clears keywords when products are empty (AKS 1.7.6).

## v1.3.44 - 2026-08-03 (Exact SKU filter for hyphenated parts)

- **Exact `model`/`sku` filter for complete part tokens** - AKS
  `looksLikeExactPartToken` parity (incl. all-digit multi-hyphen
  `4-6340-20`). Missing SKU ? zero results instead of a Typesense
  `drop_tokens` popularity dump.

## v1.3.43 - 2026-08-03 (Numeric model / SKU lookup)

- **Bare-digit search uses Typesense `id` + exact `model`/`sku`** -
  avoids non-filterable `products_id:=` (Typesense 400 ? native LIKE
  fallback). Keeps digit `q`. Fixes digit-only model numbers (e.g.
  Redline `4826` / RED-1862).
## v1.3.42 - 2026-08-02 (LTR conversion attribution + cron noise)

- Drop wget/curl/CLI `add_to_cart` / `purchase` mirrors so recurring
  billing crons stop polluting LTR graded labels.
- First-party `sm_ltr` cookie keeps last `search_event_id` (+ product
  map) across login session regenerate for buy-now checkout linkage.

## v1.3.41 - 2026-07-31 (SERP categories_filter_title)

- Define `$categories_filter_title` on advanced search results so
  Winchester Responsive / PHP 8+ themes stop logging
  `Undefined variable $categories_filter_title` (NS-26042 Cannapot).

## v1.3.40 - 2026-07-29 (Tax-inclusive index prices)

- When DISPLAY_PRICE_WITH_TAX=true, catalog Push indexes VAT-inclusive
  selling prices (and active specials) so suggest matches the PDP
  (NS-26042 Cannapot / Austria 13% VAT).

## v1.3.39 - 2026-07-29 (Complete storefront i18n)

- **Suggest chrome** - localize remaining hardcoded strings (did-you-mean
  swap, short view-all, products count pill, redirects). DE powered-by
  uses Unterstuetzt von. Recommendations headings DE/ES/FR. Legacy
  typeahead + CORS notice share suggest labels (NS-26042 Cannapot).

## v1.3.38 - 2026-07-29 (Suggest i18n + admin PHP override)

- **Suggest chrome translations** - `results_for` and `products_pending`
  use the storefront language packs (DE/ES/FR) instead of hardcoded
  English. French keywords header uses "Propositions".
- **Admin Push loads catalog PHP binary override** - Connect ? Push
  includes `/shop/includes/extra_configures/numinix_seekmodo_php_binary.php`
  from the admin SAPI so an existing `/usr/bin/php8.3` override is
  honoured (NS-26042 Cannapot).

## v1.3.37 - 2026-07-29 (Suggest thumb + Push session)

- **Suggest thumbnails** - prefer durable catalog originals over Image
  Handler `/images/cache/` 240px URLs that 403 (NS-26042 Cannapot
  flash-then-broken suggest images). Force reload restores prior src
  on error.
- **CLI Push** - `session_write_close()` after bootstrap to avoid MySQL
  Commands out of sync fatals during catalog push.

## v1.3.36 - 2026-07-28 (Log flood hardening)

- **CGI-safe CLI reject** - admin/catalog cron entry points no longer
  call `fwrite(STDERR)` on the HTTP reject path (undefined-constant
  STDERR floods under cgi-fcgi).
- **Rotated numinix_seekmodo.log** - 32 MiB cap with `.1` rotation so
  shadow telemetry cannot fill the disk.
- **Shadow push accounting** - standalone `push_catalog.php` treats
  shadow-mode `null` as observation-ok instead of a failed batch.

## v1.3.35 - 2026-07-28 (Push catalog open_basedir)

- **Trust NUMINIX_SEEKMODO_PHP_BINARY under open_basedir** - shared hosts
  often block is_file on /opt/cpanel paths while shell can still run that
  CLI. Override is trusted without filesystem checks; EasyApache paths
  are shell-probed when needed. Fixes Push still failing after v1.3.34
  (NS-26042 Cannapot).

## v1.3.34 - 2026-07-28 (Push catalog PHP CLI discovery)

- **Push catalog now on PHP 8.3 / EasyApache** - Connect -> Push catalog
  now resolves CLI PHP on hosts where FPM $PATH is empty and the
  previous candidate list stopped at ea-php82. Also derives CLI from
  PHP_BINARY, supports NUMINIX_SEEKMODO_PHP_BINARY, and passes
  --ack-quota on admin-forked pushes. Fixes
  
o php binary found in $PATH` on PHP 8.3 storefronts (NS-26042).

## v1.3.33 - 2026-07-27 (events referer parity)

- **Shopper-context parity (Rec 3)** - click / impression / conversion
  event builders in 
uminix_seekmodo_events_lib.php now stamp
  HTTP_REFERER onto the event when present (same as search /
  typeahead payloads).

## v1.3.32 - 2026-07-27 (HMAC auth fallback classification)

- **Auth misconfig native fallback** - gateway `auth_fail` /
  `signature_mismatch` 4xx responses are logged as `auth_misconfig`
  with `fallback_reason = auth_misconfig` (storefront still falls back
  to native Zen Cart search via `null` return). Fixes contradictory
  docblocks that claimed signature mismatches must not degrade; pairing
  drift is now documented and classified like AKS connector
  `KIND_AUTH_MISCONFIG`. `rate_limited` / malformed remain `caller_error`.

## v1.3.31 - 2026-07-24 (Connect Push catalog now + cart support_count)

- **Push catalog now** - Tools ? Connect can fork a full catalog push in
  the background so a freshly paired store recovers from an empty
  Seekmodo index without SSH/CLI. Set Mode to Active (or Learning) on
  admin.seekmodo.com, click Refresh snapshot, then Push catalog now.
  Watch `logs/numinix_seekmodo_indexer.log`.
- **Cart cascade** - multi-line carts rank recommendations by
  `support_count` (anchors returning each doc), then score and source
  priority; hard cap 10 anchors per request (`meta.anchor_cap`).
  `rejectColdStartSources` on also_bought for cart and PDP bought.
## v1.3.30 - 2026-07-24 (PDP/cart recommendation cascades)


- **PDP/cart cascades** — `pdp-cascade` and `cart` placements compose
  `also_bought` / `related` / `also_viewed` / `bundle.suggest` with
  cross-section de-dupe and in-cart excludes (AKS
  `RecommendationsAdapter` parity). Observer injects one cascade
  container on product_info and shopping_cart; JS renders multi-section
  strips. See `docs/connectors/recommendations-pdp-cart.md` on seekmodo.

## v1.3.29 - 2026-07-22 (suggest observer docblock parse fix)

- **SuggestObserver parse error** - `suggestLabels()` docblock used
  `languages/*/extra_definitions` inside a `/**` comment, which closed
  the comment early and caused
  `Parse error: unexpected identifier "extra_definitions"` on line 1453
  (storefront HTTP 500). Path now uses `languages/{lang}/extra_definitions`.

## v1.3.28 - 2026-07-20 (delta indexer CLI parse fix)

- **Delta indexer parse error** — `numinix_seekmodo_index_delta.php`
  file-header cron example used `*/15` inside a `/**` docblock, which
  prematurely closed the comment and caused
  `Parse error: syntax error, unexpected token "*"` on line 10.
  Example now uses an equivalent `0,15,30,45` minute list.

## v1.3.27 - 2026-07-19 (multi-language packs EN/DE/ES/FR)

- **Language files** — ships english / german / deutsch / spanish /
  french packs for admin Tools menu labels and suggest dropdown
  chrome. Active language is loaded from the plugin tree at runtime
  (works on Zen Cart 1.5.7 file-only installs). Suggest widget
  receives translated labels automatically from the shopper's
  session language.

## v1.3.26 - 2026-07-15 (exact suggest redirect auto-nav)

- **Exact category / keyword redirects** — vendored
  `@seekmodo/web-components` v0.3.14 restores client auto-nav on
  gateway top-level `redirect` (exact + unambiguous only). Fixes
  regression after the v1.3.25 thumb deploy.

## v1.3.25 - 2026-07-15 (suggest thumb paint race)

- **Suggest thumbnails** — vendored `@seekmodo/web-components` v0.3.13
  paints gateway `image_url` eagerly (no empty placeholders while
  `img-ver` hydration races). Emits `seekmodo-suggest:rendered` after
  DOM paint; observer upgrades to 240px from that event + double-rAF.
  Fixes grey boxes after `pin` → `pint` / clear+retype.

## v1.3.24 - 2026-07-15 (1.5.7 shim bootstrap)

- **Catalog-root shim self-bootstrap** - pair_callback / suggest / click / recommend / forget-me / CLI push scripts load `init_numinix_seekmodo.php` from `zc_plugins/Seekmodo/v*` when Plugin Manager auto_loaders did not merge (fixes `Pairing` class not found and `connector_unavailable` on Zen Cart 1.5.7 file-only installs).
- **Installer shim deploy** - Install/Upgrade copies the eight flat `numinix_seekmodo_*.php` files next to catalog `index.php`.

## v1.3.23 - 2026-07-12 (fleet-health SERP click tracking)

- **Typed product-info notifiers** - listen for `NOTIFY_HEADER_START_SERVICE_PRODUCT_INFO` (and download/document/music/free-shipping variants) so SERP?PDP click mirroring works on Numinix `serviceproductinfoBody` SEO URLs (www.numinix.ca).
- Retains the v1.3.22 SEO slug `pidFromHref` in the SERP sendBeacon (`/product-name-902`).
## v1.3.22 — 2026-07-09 (1.5.7 install docs + slug regex fix)

- **Install docs** — `docs/INSTALL.md` §2a covers Zen Cart 1.5.7, subdirectory catalogs, file-only/rsync installs, catalog-root shim deployment, and pair-callback verification.
- **Slug URL fix** — `NuminixSeekmodoObserver::productsIdFromRequest()` no longer fatals on SEO product URLs.

## v1.3.20 — 2026-07-08 (view-all SERP redirect parity)

- **View-all SERP parity** — `seekmodo_skip_category_redirect=1` now forwards `skip_merchandising_redirect=true` to the gateway so suggest "View all N results" matches the ranked SERP for keyword-redirect terms (KIP `pint`).

## v1.3.19 — 2026-07-07 (Zen Cart 1.5.7 admin + fleet head)

- **1.5.7 Tools menu fix** — self-healing admin page registration via `zen_register_admin_page()` (singular) on ZC 1.5.7; earlier releases only called the 1.5.8+ plural API.
- **`extra_configures` bootstrap** — Connect to Seekmodo + Seekmodo Updates appear after file-only installs without Plugin Manager → Install.
- **`zcVersions`** — manifest now includes `v157` for official 1.5.7 compatibility.
- **Fleet head** — includes KIP v1.3.17—v1.3.18 suggest/SERP live-stock parity.

## v1.3.17 — 2026-07-07 (Zen Cart 1.5.7 admin + manifest)

- **1.5.7 Tools menu fix** — self-healing admin page registration via `zen_register_admin_page()` (singular) on ZC 1.5.7; earlier releases only called the 1.5.8+ plural API.
- **`zcVersions`** — manifest now includes `v157` for official 1.5.7 compatibility.

## v1.3.13 — 2026-07-05 (occasion + sales index fields)

- **Occasion metadata** — `occasion_tags` and `occasion_peak_month` on catalog docs (UK gift-store lexicon from title, description, category breadcrumbs).
- **Sales signal** — `units_sold_lifetime` from `products.products_ordered` for gateway popularity percentile and LTR features.
- **Push catalog** — `numinix_seekmodo_push_catalog.php` reuses `numinix_seekmodo_catalog_doc_from_row()` for parity with delta indexing.

## v1.3.9 — 2026-07-03 (suggest tab-switch thumbnail fix)

- **Suggest tab-switch thumbnails** — vendored `@seekmodo/web-components` v0.3.7
  with eager product thumbs, forced recovery on tab return, and
  `seekmodo-suggest:tab-visible` event; `NuminixSeekmodoSuggestObserver`
  force-repaints hydrated thumbs when `img.src` already matches (Chrome/Windows).
- **Keyword merchandising redirects** — server 302 via
  `numinix_seekmodo_redirect_lib.php` before auto category redirect.

## v1.3.8 — 2026-07-03 (suggest tab-switch thumbnail fix)

- **Suggest tab-switch thumbnails** — vendored `@seekmodo/web-components` v0.3.3
  loads product thumbnails eagerly and reloads any stalled images when the
  browser tab becomes visible again, fixing blank gray thumb slots after
  switching away and back while the suggest dropdown stays open.

## v1.3.7 — 2026-07-03 (suggest high-DPI thumbnail hydration)

- **Suggest image quality** — hydrates all product thumbnails at 240px via
  `zen_get_products_image()` (Image Handler / Numinix optimizer) and replaces
  low-res gateway `image_url` values that looked pixelated in split-rail grids.

## v1.3.6 — 2026-07-03 (suggest session-currency prices)

- **Suggest price currency** — vendored web-components bundle resolves
  `meta.region.currency` instead of defaulting to USD; connector stamps
  `currency` on indexed docs and hydrates session-aware display prices via
  `seekmodo_action=prices` on the suggest shim (multicurrency storefronts).

## v1.3.5 — 2026-07-02 (suggest thumbnail hydration + ZC route fix)

- **Suggest product thumbnails** — `<seekmodo-suggest>` fetches gateway
  `/v1/suggest` in-browser; when indexed docs lack `image_url`, the
  observer hydrates empty thumb slots via
  `numinix_seekmodo_suggest.php?seekmodo_action=images&ids=…` (batch
  lookup from `zen_get_products_image()`).
- **Zen Cart cart-handler collision fix** — shim routes use
  `seekmodo_action=` instead of bare `action=` so `init_cart_handler.php`
  does not 302 to `cookie_usage` or run cart actions before the shim
  handler (regression on any storefront with `DISPLAY_CART`).
- **Optimized thumb URLs** — `numinix_seekmodo_catalog_doc_image_url()`
  no longer prefixes `cache/optimized_images/` paths with `DIR_WS_IMAGES`.
- **Catalog-root shim sync tool** — `tools/sync_catalog_shims.php` copies
  the five HTTP shims from the active plugin version to the catalog root
  after deploy (required because `zc_plugins/.htaccess` blocks direct PHP
  access under the plugin tree).
- **SERP listing SQL helper** — `numinix_seekmodo_build_listing_sql()`
  preserves `products_image` in enforce-mode SERP swaps (v1.3.4 carry-over).

## v1.3.4 — 2026-06-27 (view-all SERP route + suggest vehicle filter)

- **View-all SERP route detection** — suggest `view_all_href` now picks
  `search_result` when the storefront ships that page, otherwise falls back to
  `advanced_search_result` with `search_in_description=1`. Fixes legacy forks
  (KIP-style) where linking to a missing `search_result` 301'd to the homepage.
- **Suggest vehicle filter sync** — autoboot stamps garage/YMM fitment context on
  the suggest web component and refreshes the vendored bundle so gateway queries
  and view-all URLs carry active vehicle filters.

## v1.3.3 — 2026-06-27 (purchase telemetry zero-arg notify fallback)

- **Purchase observer fallback** — when
  `NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS` fires with no
  notifier args (PayPal saved-card recurring on Numinix forks), the observer
  reads line items from the global `$order` and session order id so purchase
  events are not silently dropped.

## v1.3.2 — 2026-06-27 (add-to-cart telemetry on fork cart paths)

- **Add-to-cart observer fix** — `NOTIFIER_CART_ADD_CART_END` now reads the
  products_id and qty the cart notifier passes (same bug class as v1.2.7
  purchase telemetry). Numinix forks that add via `?pid=`, multi-add POST
  arrays, or AJAX wallet paths no longer silently drop add_to_cart events.

## v1.2.9 — 2026-06-24 (search/click session_id parity)

- **PHP session first + stashed search session** — gateway search, SERP clicks,
  and checkout purchases now share the same `session_id` within a visit so
  session-aware linkage and search-attributed revenue rollups work end-to-end.

## v1.2.8 — 2026-06-24 (search-click session attribution)

- **Session id parity** — click, impression, add-to-cart, and purchase events
  now share the same `session_id` resolution as gateway search calls, fixing
  session-aware click linkage and search-attributed revenue rollups when the
  click-log cookie was not yet set.

## v1.2.7 — 2026-06-24 (purchase telemetry on forked checkout)

- **Purchase observer fix** — checkout purchase mirroring now handles Redline /
  Numinix fork notifier arity (single `$order` notify) and cart-style product
  `id` keys, restoring purchase + revenue analytics on enforce storefronts.

## v1.2.5 — 2026-06-23 (mobile split-rail slider fix)

- **Suggest bundle:** Mobile split-rail draggable divider works again — the
  `7.5rem` rail cap is scoped to the static stack only; resize mode uses flex
  growth so both keyword and product panels expand/contract when dragging.

## v1.2.4 — 2026-06-23 (catalog orphan prune + suggest bundle refresh)

- **Catalog orphan prune:** After a successful full push,
  `numinix_seekmodo_push_catalog.php` calls gateway `catalog.prune` with
  the run-start cutoff so hard-deleted SKUs drop out of suggest/typeahead
  without manual Typesense ops. Adds pending-delete queue helpers for
  near-real-time tombstone flushes between full runs.
- **Suggest bundle (@seekmodo/web-components v0.3.0):** Split-rail mobile
  layout with draggable divider (default ~28% keyword rail, scroll for
  overflow). Native `title`/`alt` for product names; rAF-throttled
  dropdown anchor; `bundleSrc()` filemtime cache-bust for Cloudflare.

## v1.2.3 — 2026-06-16 (typeahead search_event_id + SEO SERP clicks)

- **Typeahead LTR linkage:** `/v1/suggest` `meta.search_event_id` threads
  through product-row click beacons (`surface=typeahead`).
- **SERP click attribution:** Product-info clicks resolve `products_id`
  from SEO slug URLs and referer `search_query`/`q`.

## v1.2.2 — 2026-06-23 (SERP click beacon for SEO product URLs)

- **SERP click beacon:** Recognises Numinix-style SEO slugs
  (`/product-name-921`) in addition to `?products_id=` links. Stamps
  rank from the session position-map and tags `surface=results` when
  the clicked SKU is in the Seekmodo swap set.

## v1.2.1 — 2026-06-22 (typeahead product-row click attribution)

- **Suggest click beacon:** `<seekmodo-suggest>` product-row clicks now
  fire a `sendBeacon` to `numinix_seekmodo_click.php` with
  `surface=typeahead` before navigation — parity with WordPress
  connector v0.8.2. Fixes silent LTR click gaps when shoppers pick a
  product directly from the dropdown instead of the full SERP.

## v1.1.7 — 2026-06-20 (CORS-block UX + purchasable indexing)

- **CORS-block UX:** When gateway script loads or suggest fetches are
  blocked by the browser, storefronts show an inline notice where the
  dropdown would appear. Ships `seekmodo_cors_notice.js` before the
  suggest bundle, adds script `onerror` handling, and listens for
  `seekmodo-suggest:cors-blocked`.
- Refreshes the vendored `@seekmodo/web-components` suggest bundle to
  v0.2.2.
- **Purchasable indexing:** `numinix_seekmodo_push_catalog.php` indexes
  `purchasable` alongside `in_stock` (backorder-eligible OOS stays
  purchasable; discontinued / call-for-price SKUs do not).

## v1.1.6 — 2026-06-20 (Enhanced Native layer)

- **Enhanced Native** — connector-owned multi-field SQL search, popularity
  ranking, and local typeahead when the gateway is off or unavailable.
- **Gate split** — `numinix_seekmodo_gateway_enabled()` vs
  `numinix_seekmodo_enhanced_native_enabled()` so unpaired installs still
  get improved search.
- **Hotfix (2026-06-21)** — Enhanced Native `ORDER BY` probes for
  `products_viewed` on `products_description` (Numinix) or `products` (core
  ZC) instead of assuming `p.products_viewed` exists.

## v1.1.3 — 2026-06-17 (in-plugin Update test release)

- Test release to verify the Connect page **Update** button and signed apply path on git-enabled tenants (numinix.com). No functional connector changes beyond version bump.

## v1.1.2 — 2026-06-17 (Connect Update + git auto-sync)

- **Connect page Update button** when a newer signed release is published (same apply path as Seekmodo Updates).
- **`GitSyncTrigger`** runs `cron/sync-to-git.sh` immediately after a successful in-plugin apply on git-enabled hosts; admin UI surfaces sync status. Branch propagation cherry-picks are documented in `zencart_git`.

## v1.1.1 — 2026-06-15 (suggest dropdown widens to 480 px default)

### v1.1.1 fix-pack #3 — 2026-06-15 (category rows -> resolver redirect)

- **Categories block now leads shoppers to category landing pages.**
  The gateway's per-doc breadcrumb walk landed earlier today, so the
  `<seekmodo-suggest>` dropdown now actually shows a Categories
  section on Zen Cart tenants (it had been silently empty before
  because the facet-only path needed `facet=true` on the breadcrumb
  field). When a shopper clicks a category row WITHOUT an explicit
  `row.url`, the inline click handler now passes the leaf name as
  the search keyword WITHOUT the `seekmodo_skip_category_redirect`
  marker -- so the connector's `onAdvancedSearchStart` resolver
  matches the leaf at score 1.00 and 302's to the matching category
  landing page (Klevu / Algolia parity). Keyword-style rows
  (`recent`, `trending`, `keywords`, `did_you_mean`) keep the
  v1.1.1 fix-pack #2 behaviour: skip the resolver and render the
  full SERP. Product rows without a url keep the defensive
  skip-marker so they don't get mis-routed to a category subtree.



- **`<seekmodo-suggest>` bundle refresh.** Vendors
  `@seekmodo/web-components@0.2.1` into
  `zc_plugins/Seekmodo/v1.1.1/catalog/includes/templates/template_default/jscript/seekmodo_suggest.bundle.js`.
  The bundle's default `anchor-min-width` raises from 320 → 480 px so
  catalog-grade product names (`Handy Standard SBC990 Snowmobile
  Lift`, `Redline TR1500 Trailer`) stop truncating at ~15 chars in
  the typeahead dropdown on storefronts where the bound search input
  is the typical ~280 px width.
- **Mobile-safe viewport clamp.** A new runtime clamp caps the
  rendered dropdown width at
  `viewport.right - input.left - 8 px gutter`, so a 360 px mobile
  viewport with a 280 px input at `left=16` renders the dropdown at
  336 px instead of overflowing to 480 px and painting a horizontal
  scrollbar.
- **No PHP / behaviour change.** The vendored SDK pin
  (`numinix/seekmodo-connector ^0.2`) stays at the v1.1.0 version
  and every other catalog-side file is byte-identical to v1.1.0.
- **Plugin Manager swap is non-destructive.** The v1.1.0 row in
  Admin → Plugin Manager remains installed; the operator picks
  v1.1.1 from the dropdown and clicks `Update`. Persistent settings
  (mode, indexer schedule, tenant ID, paired-gateway URL) carry over
  unchanged.

## v1.1.0 — 2026-06-14 (PHP SDK + connector migration, phase 3)

- **Internal refactor — shared SDK extraction.** The shared transport
  / breaker / mode-FSM / pairing / events code lifted out into a new
  Composer package, `numinix/seekmodo-connector` (PSR-4 root
  `Numinix\SeekmodoSdk\`), and is now vendored into the plugin tree
  at build time by `tools/build_release.py`. Same shared code now
  powers the WordPress and AKS connectors too, so a single bug fix
  lands everywhere on the next release.
- **Runtime is unchanged for the storefront.** All v1.0.22 procedural
  swap-points (`numinix_seekmodo_run_search`,
  `numinix_seekmodo_run_typeahead`, `numinix_seekmodo_run_bulk_upsert`,
  `numinix_seekmodo_mirror_*`) work exactly as before; the connector's
  own `Numinix\Seekmodo\Client` / `RemoteConfig` / `Pairing` /
  `AutoPromoter` classes are intentionally still present so the Zen
  Cart-flavoured config readers + option-store writes don't have to
  move in this release. See [MIGRATION.md](MIGRATION.md) for the
  full back-out path.
- **New plugin autoloader prefix.** `init_numinix_seekmodo.php` now
  registers a second PSR-4 prefix (`Numinix\SeekmodoSdk\` →
  `catalog/includes/library/Numinix/SeekmodoSdk/`) so the vendored
  SDK is reachable without touching composer at runtime.
- **No runtime composer dependency.** The plugin zip still installs
  cleanly on a vanilla cPanel Zen Cart host — composer is only used
  by `tools/build_release.py` on the operator's workstation.

## v1.0.22 — 2026-06-14 (in-place refresh #6 — CSP drop-in template)

- **Storefronts with a strict Content-Security-Policy need to allow
  `mcp.seekmodo.com`** or the `<seekmodo-suggest>` widget mints a
  browser token fine (via the same-origin shim) but every follow-up
  POST to `/v1/suggest` is blocked by the browser before it leaves
  the page — the SDK surfaces the block as
  `[seekmodo-suggest] fetch failed Seekmodo network failure: Failed
  to fetch` and the dropdown's `current` envelope stays null, which
  the shopper experiences as "no suggestions at all".

  Reproduced live on `www.numinix.com` and `www.numinix.ca` (both
  carry a hand-built Numinix CSP via `includes/csp_policy_config.php`
  + `includes/extra_csp_policies/`). Stores without a CSP header
  (e.g. `redlinestands.com/catalog/`) are unaffected and need no
  change.

  Fix shipped: drop a single file at
  `includes/extra_csp_policies/csp_seekmodo.php` that appends
  `mcp.seekmodo.com` to `script-src` and `connect-src`, plus the
  `*.seekmodo.com` wildcard on `connect-src` to cover any future
  regional shards. Reference template lives next to the connector
  at `zc_plugins/Seekmodo/v1.0.22/INSTALL/csp_seekmodo.php`;
  operators on Numinix-style CSP storefronts should copy it into
  the storefront's `includes/extra_csp_policies/` (Numinix.com and
  Numinix.ca were patched by hand on 2026-06-14). No DB schema or
  observer change.

## v1.0.22 — 2026-06-14 (in-place refresh #5 — browser-token POST refresh)

- **Suggest dropdown now refreshes its JWT cleanly under the new
  web-component SDK.** The `<seekmodo-suggest>` bundle's
  `SeekmodoClient` POSTs the `seekmodo:refresh` URL on every keystroke
  whose cached token is within 10s of expiry. Our refresh shim
  (`numinix_seekmodo_suggest.php?action=browser-token`) used to accept
  GET fine, but the SDK's POST hit Zen Cart's
  `init_includes/init_sanitize.php` CSRF gate -- pulled in by
  `application_top.php` -- and 302-redirected to `/time-out` before
  the route handler could run. The SDK followed the redirect, found
  /time-out doesn't return JSON, and surfaced the failure as
  `seekmodo:refresh route returned HTTP 404`. The user-visible
  symptom on `numinix.com`, `numinix.ca`, and any other ZC tenant on
  v1.0.22 was that *no suggestions appeared at all* -- the dropdown's
  shadow root stayed empty because `current` never advanced from
  null.
- Fix is a 7-line early guard in the shim: when the request is a
  POST whose `?action=` is `browser-token`, downgrade
  `$_SERVER['REQUEST_METHOD']` to `GET` and clear `$_POST` *before*
  requiring `application_top.php`. The shim never reads the body
  anyway (the action is a `$_GET` lookup) so the downgrade is
  semantically transparent for this route. ZC's CSRF gate then sees
  a GET and skips its token check, the route handler runs, and the
  SDK gets the `{ token, expires_at, session_id }` envelope it
  needed.
- This is the **fifth in-place refresh of v1.0.22**. We deliberately
  keep bumping fix-packs rather than rolling the version because
  zen-cart admins install plugin updates by hand and a fix-pack ships
  as "copy the same v1.0.22 zip on top, no DB migration", whereas a
  version bump triggers their "install plugin" workflow which is
  heavier. Tenant repos (Redline Stands, Numinix.com, Numinix.ca)
  pick this up by syncing the file in their
  `catalog/zc_plugins/Seekmodo/v1.0.22/catalog/` tree.

## v1.0.22 — 2026-06-14 (in-place refresh #4 — row-click navigation)

- **Suggest dropdown clicks now navigate.** The
  `<seekmodo-suggest>` web component is intentionally inert on click:
  it emits a `seekmodo-suggest:row-click` CustomEvent
  (`composed: true`, bubbles to `document`) and leaves the connector
  to decide where to send the shopper. The v1.0.22 universal-suggest
  rollout wired the autoboot script that *attaches* the element but
  forgot the listener that *navigates* on the event, so every click
  on a product row felt completely dead — visually the row
  highlighted, the input briefly stole focus back, then nothing
  happened. (Reported on `redlinestands.com/catalog/`,
  `poco-marine.com`, `numinix.com`, and `numinix.ca`.)
  - `NuminixSeekmodoSuggestObserver::autobootScript()` now appends a
    `document.addEventListener('seekmodo-suggest:row-click', …)`
    handler inside the same IIFE so it has the `CFG` view-all
    template in scope.
  - Behaviour: products / categories with `row.url` navigate to
    that URL. Keyword-style blocks (`recent`, `trending`,
    `keywords`, `did_you_mean`) and products / categories that
    happen to lack `row.url` substitute the row's keyword (or name)
    into `CFG.view_all_href` and navigate to the SERP.
  - Pure additive change to the inline autoboot template — no other
    files touched, no plugin schema or DB change.

## v1.0.22 — 2026-06-14 (in-place refresh — index `image_url`)

- **Catalog pusher now indexes product thumbnails.**
  `numinix_seekmodo_push_catalog.php` previously emitted documents with
  `id / name / model / sku / description / brand / category_id /
  p_type / category_breadcrumbs / price / in_stock / url` — no image
  reference. The `<seekmodo-suggest>` bundle's product-row template
  reads `o.image_url ?? o.image` and renders an empty
  `<div class="thumb">` placeholder when neither is present, which is
  exactly the symptom shoppers saw on `redlinestands.com/catalog/`
  after the v1.0.22 universal-suggest rollout: rich layout, but every
  product row had a blank square where the thumbnail belongs.
  - The SELECT now pulls `p.products_image`, and a new
    `_push_image_url($raw)` helper composes the absolute URL using
    the standard Zen Cart catalog base
    (`HTTPS_SERVER + DIR_WS_HTTPS_CATALOG` when SSL is on,
    `HTTP_SERVER + DIR_WS_CATALOG` otherwise) plus `DIR_WS_IMAGES`.
  - Already-absolute `https://…` values in `products_image` (a few
    legacy storefronts pre-bake CDN URLs there) pass through
    unchanged.
  - Empty / missing image rows omit the `image_url` field so the
    Typesense doc stays compact; the bundle's `??` fallback still
    yields the empty-thumbnail placeholder.
- After deploying this file, operators must re-run
  `numinix_seekmodo_push_catalog.php` once per paired tenant to
  populate `image_url` on existing Typesense documents — the connector
  upserts whole docs per batch, so the next normal cron pass picks
  up the new field automatically. The fix lands as an in-place
  refresh of `v1.0.22` (no plugin schema or behaviour change beyond
  the cron payload shape).

## v1.0.21 — 2026-06-13 (in-place refresh #2, signing-key rotation)

- **Release-signing key rotation to `seekmodo-2026-06-r2`.** The
  original `seekmodo-2026-06` ed25519 private key was unrecoverable
  from accessible storage (per the JWKS rotation notes at
  `https://seekmodo.com/.well-known/release-signing-keys.json`), so
  Zen Cart releases now mint under the same `seekmodo-2026-06-r2`
  keypair the WordPress connector adopted on 2026-06-10. Updates:
  - `tools/build_release.py` declares `_RELEASE_SIGNING_KID =
    "seekmodo-2026-06-r2"` (the on-disk file at
    `/etc/numinix/release-signing-seekmodo-2026-06-r2.key` is the
    only release-signing key present on seek-api01).
  - `zc_plugins/Seekmodo/v1.0.21/admin/release-signing.pub` is
    re-vendored with the r2 public key (`x =
    ozNs5QQUhP6YNjE_KffhJqYtDQL8m2mHzWNivlhgoPA`).
  - The marketing-site JWKS now lists `seekmodo-2026-06-r2.signs`
    as `["wordpress", "zen_cart"]` and demotes `seekmodo-2026-06`
    to `accepted` with empty `signs` (kept in the JWKS for audit
    of v1.0.18..v1.0.20 artefacts).
  - **Upgrade friction:** sites on v1.0.18..v1.0.20 with auto-
    update enabled cannot apply v1.0.21 through the in-plugin
    verifier; `UpdateClient::verifySignature()` will refuse with
    "manifest sig_kid (seekmodo-2026-06-r2) != vendored kid
    (seekmodo-2026-06); manual upgrade required to rotate keys".
    Operators reinstall via Zen Cart's Plugin Manager and the
    next auto-update (v1.0.21 -> v1.0.22+) will succeed because
    v1.0.21 vendors the r2 trust root.

## v1.0.21 — 2026-06-12 (in-place refresh, SM-606 follow-up)

- **Self-anchoring suggest bundle.** Refreshed the pinned
  `seekmodo_suggest.bundle.js` to the build that ships SM-606's
  self-anchoring + legacy-widget suppression behavior
  (numinix/seekmodo commit e5f6090). The dropdown now pins itself
  as a `position:fixed` overlay anchored to its bound input, tracks
  scroll/resize/orientationchange/visualViewport/focusin, and
  exposes `anchor`, `anchor-offset`, `anchor-min-width`, and
  `suppress-legacy` attributes. Bundle is 8.4 KB gzipped (up ~1.15
  KB; still under the 12 KB SDK budget).
- **Default `suppress-legacy`.** The autoboot config now stamps
  `suppress-legacy="jquery-ui,seekmodo-typeahead"` on every
  `<seekmodo-suggest>` it spawns. On first focus of the bound
  input, the widget calls `$(input).autocomplete('destroy')` (if
  jQuery UI is bound) and hides any sibling
  `<seekmodo-typeahead input="...">` element, so the rich dropdown
  doesn't get shadowed by either legacy widget. Unrelated forms
  (KIP / Numinix dropdown-cart suggest, wishlist suggest) keep
  their legacy widget because we only target inputs by id.

## v1.0.21 — 2026-06-12

- **SM-606 Universal Suggest Widget.** Storefront typeahead now ships
  the new `<seekmodo-suggest>` web component (the same custom element
  the WordPress / BigCommerce / AKS connectors enqueue) and renders
  the rich `/v1/suggest` envelope — recent + did-you-mean + keywords
  + trending + products + categories + "View all N results" CTA —
  all from one server round-trip. The legacy v1.0.14-era three-section
  vanilla-JS dropdown is preserved on disk at
  `seekmodo_typeahead.legacy.js` and enabled via the
  `NUMINIX_SEEKMODO_SUGGEST_USE_LEGACY` constant (default false) for
  one major-version cycle so a site with bespoke CSS tied to the old
  dropdown markup can defer the swap.

  Wiring:

  - New `NuminixSeekmodoSuggestObserver` (`NOTIFY_HTML_HEAD_END`)
    emits `<meta name="seekmodo:tenant|gateway|refresh|token">` so
    the bundled SDK can resolve config on first access, then injects
    `<script src=".../seekmodo_suggest.bundle.js" defer></script>`
    plus a tiny inline autoboot that walks the same
    `input[name="keyword"]`, `input#keyword`,
    `input[data-seekmodo-typeahead]` selectors the legacy JS
    auto-attached to.
  - `catalog/numinix_seekmodo_suggest.php` keeps its existing
    JSON-suggest route AND adds a new `?action=browser-token` route
    that returns `{token, expires_at, session_id}` so a long-running
    tab can refresh the gateway-direct JWT without a page reload.
  - Browser-token mint is APCu-cached per-tenant (~1 mint / 4 min
    regardless of keystroke volume) — same posture as the WP
    connector's transient cache.

  KIP's `numinix_seekmodo_suggest.php` catalog-root override (the
  per-token multi-recall blend) is now redundant: WS-2 absorbed the
  same interleave logic into `SuggestTool::loadTypesenseBlocks`, so
  the bespoke shim can be deleted on the next KIP push.

  Operator overrides (all constants):

  - `NUMINIX_SEEKMODO_SUGGEST_ENABLED` (default true)
  - `NUMINIX_SEEKMODO_SUGGEST_USE_LEGACY` (default false)
  - `NUMINIX_SEEKMODO_SUGGEST_BLOCKS` — CSV of blocks in render
    order; default `recent,did_you_mean,keywords,trending,products,
    categories`.
  - `NUMINIX_SEEKMODO_SUGGEST_VIEW_ALL_HREF` — URL template for the
    "View all N results" CTA. Default: Zen Cart core SERP URL.

  Bundle size: 22.6 KB raw / 7.25 KB gzip — under the 12 KB gzip
  plan target.

  Spec: `seekmodo/docs/CONNECTOR_TYPEAHEAD_SPEC.md` Phase E.

## v1.0.20 — 2026-06-11

- **Typeahead-perf parity with the WordPress connector v0.5.0
  (SM-602 phase B).** The storefront-side typeahead JS now keeps a
  32-entry LRU cache keyed on `(max, normalized q)` so backspacing
  `boats -> boat` and retyping back to `boats` only pays one
  network round trip. Adds a `lastQ` guard so a slow `boa` response
  arriving after the user has moved on to `boats` can't overwrite
  the freshly-rendered dropdown.

  JS-only change — no PHP, no schema, no gateway-call shape shifts.
  Phase C (browser-token gateway-direct fetch) is queued for
  v1.0.21 because the Zen Cart connector doesn't mint browser
  tokens today; the flat-rows `/v1/typeahead` migration is queued
  behind it.

  Spec: `seekmodo/docs/CONNECTOR_TYPEAHEAD_SPEC.md`.

## v1.0.19 — 2026-06-11

- **Category landing-page redirect** (search-features-plan Sprint 6
  PR 1) — Klevu / Algolia parity for navigational-intent queries.
  See `zc_plugins/Seekmodo/v1.0.19/CHANGELOG.md` for the full detail.

## v1.0.18 — 2026-06-08

- **Stable ed25519 release-signing key (`seekmodo-2026-06`).** The
  prior label `marketing-2026-05` was aspirational — no production
  build ever wrote a real public key under it. v1.0.13 shipped with
  a literal `PLACEHOLDER_REPLACED_BY_BUILD_RELEASE_PY` string in
  `admin/release-signing.pub`; v1.0.14—v1.0.17 shipped with a
  per-build *ephemeral* keypair whose private half was generated on
  the build host, used to sign that one zip, then discarded —
  unverifiable forever from the operator's side. Every release since
  v1.0.7 has therefore carried the `dev-ephemeral` flag that the
  in-plugin UpdateClient refuses outright (i.e. **auto-update has
  been silently broken since v1.0.7**).

  v1.0.18 fixes this end-to-end: the build pipeline reads a real
  ed25519 keypair from `~/.numinix/release-signing-<kid>.key`,
  vendors the matching JWK into `admin/release-signing.pub`, emits
  `sig_kid: seekmodo-2026-06` + `signed_with: file:<path>` in the
  manifest, and (newly) vendors the pubkey **before** building the
  zip so the shipped artifact actually carries the trust root.

  **Operator action required (one-time):** v1.0.17 → v1.0.18 must be
  a manual upgrade because v1.0.17's vendored pubkey carries
  `kid: dev-ephemeral` and the v1.0.18 manifest entry will carry
  `sig_kid: seekmodo-2026-06`. The in-plugin verifier raises
  "manifest sig_kid (seekmodo-2026-06) != vendored kid
  (dev-ephemeral); manual upgrade required to rotate keys" exactly
  as documented in `UpdateClient`'s rotation contract. From v1.0.18
  forward, the vendored key matches the kid we sign under, so
  v1.0.18 → v1.0.19+ auto-updates flow normally. See
  `docs/SIGNING_KEYS.md` in `numinix/seekmodo` for the rotation
  runbook and the manual cutover steps for the live fleet.

- **Build-pipeline parity with the WP connector.** The Zen Cart
  build script now accepts the same hex- or base64-encoded 32-byte
  ed25519 seed files as the WordPress one, so the same
  `~/.numinix/release-signing-<kid>.key` on the operator's disk
  serves both pipelines. No more PEM-only assumption.

## v1.0.17 — 2026-06-08

- **AKS-connector parity port (generic improvements only).** Two
  features lifted from the AKS connector v1.3 (`numinix/aks-seekmodo-connector`,
  2026-06-07) that aren't AKS- or vehicle-specific. Both are
  additive and backwards-compatible — every existing tenant's
  payload shape is unchanged in the no-trigger case.

  1. **SKU / part-number exact-match boost** (port of AKS
     Sprint 2's `EzNumberBooster`). Shopper queries that look
     like a single-token SKU / part number (alphanumeric +
     dashes/underscores/dots, 2-32 chars by default) now set
     `prioritize_exact_match=true` on the gateway call so the
     exact-SKU product floats to position 0 regardless of
     textual relevance scoring. Multi-word natural-language
     queries are unaffected. Configurable via the new
     `NUMINIX_SEEKMODO_SKU_BOOST_ENABLED` (default `true`) and
     `NUMINIX_SEEKMODO_SKU_BOOST_TRIGGER_REGEX`. Applies to the
     full-search path AND the legacy `/v1/search`-based typeahead
     fallback.

  2. **Expanded tenant-unavailable graceful degradation** (port
     of AKS v1.3's `Client::classifyByErrorCode()`). The
     storefront has always fallen back to native Zen Cart `LIKE`
     search on a `403 tenant_paused`; v1.0.17 expands the
     recognised lifecycle vocabulary to also cover
     `tenant_not_found`, `tenant_unknown`, `tenant_suspended`,
     `tenant_disabled`, and applies the body peek to **both**
     403 and 404 responses (the gateway emits 404 for
     `tenant_not_found` / `tenant_unknown`, 403 for the rest).
     Behaviourally the fallback to native search is unchanged —
     `Client::call()` returns `null` on every 4xx exactly as
     before — but the structured log line now distinguishes
     `tenant_unavailable` (with `fallback_reason =
     tenant_unavailable`) from the generic `caller_error` so
     admin observability can attribute the volume correctly.

  Full per-version detail: [`zc_plugins/Seekmodo/v1.0.17/CHANGELOG.md`](zc_plugins/Seekmodo/v1.0.17/CHANGELOG.md).

## v1.0.14 — 2026-06-04

- **Typeahead routes through the gateway's SuggestTool (Sprint 3 PR 6).**
  v1.0.13 packed every typeahead keystroke into a `/v1/search` payload
  so autocomplete impressions counted against the same metering bucket
  as full-search SERPs. v1.0.14 swaps the default path to the
  gateway's dedicated `SuggestTool` at `/v1/suggest`, which returns
  three result blocks in one round-trip (keywords / products /
  categories), meters the call against the new `searches_suggest`
  display bucket separately from `searches_text`, and short-circuits
  scraper keystroke storms via the same bot-gate the SERP uses.

  Ships a drop-in client-side JS handler (`jscript_seekmodo_typeahead.js`,
  150ms debounce, vanilla DOM, no jQuery dep) plus a tenant-side AJAX
  endpoint (`catalog/numinix_seekmodo_suggest.php`) so unmodified
  storefronts can opt into Seekmodo-driven typeahead without editing
  their own search templates. Sites on a custom template need to copy
  the JS file into their own template's `jscript/` folder — Zen Cart
  doesn't auto-inherit `jscript_*.js` from `template_default`.

  Operators can roll back to the v1.0.13 `/v1/search` typeahead path
  per-call (`opts.use_search=true`) or globally
  (`NUMINIX_SEEKMODO_TYPEAHEAD_USE_SEARCH=true`) for the cutover
  window. Form-submit behaviour is intentionally unchanged — the
  SERP still routes through `numinix_seekmodo_run_search()`.

  Full detail in `zc_plugins/Seekmodo/v1.0.14/CHANGELOG.md`.

## v1.0.12 — 2026-06-02

- **Static `.well-known/mcp.json` writer (Sprint 14 PR 4 follow-up,
  2026-06-02).** v1.0.11's PHP-driven `.well-known/mcp.json`
  interceptor required an `.htaccess` rewrite that doesn't ship in
  stock Zen Cart and isn't reachable at all when the storefront is
  installed in a `/catalog/` subdirectory (the root-level redirect
  catches the URL before PHP sees it). v1.0.12 fixes both cases by
  physically writing a real `.well-known/mcp.json` file (plus a
  defence-in-depth `<Files "mcp.json"> Require all granted </Files>`
  `.htaccess`) to **every viable docroot the connector can
  resolve** — `DIR_FS_CATALOG`, `$_SERVER['DOCUMENT_ROOT']` when
  distinct, and the parent of `DIR_FS_CATALOG` as a CLI fallback.
  Apache serves the resulting file directly; no rewrite required.
  Triggers: pair callback (immediate on Connect), `RemoteConfig::
  writeThrough` (every snapshot poll), and an APCu-gated
  once-per-hour refresh from the head observer so any already-paired
  storefront self-heals on the next page render.
- Idempotency: the writer reads existing on-disk content and skips
  the write when it matches the canonical payload. Safe to call on
  every storefront request; ~free when nothing has changed.
- Failure posture unchanged from v1.0.11 — every code path is
  wrapped in try/catch, the writer NEVER throws to its caller, and
  a writer failure does NOT block pairing or 500 a storefront page.

Full per-version detail: [`zc_plugins/Seekmodo/v1.0.12/CHANGELOG.md`](zc_plugins/Seekmodo/v1.0.12/CHANGELOG.md).

## v1.0.11 — 2026-06-02

- **Public-MCP (anonymous-tier) discovery for AI agents (Sprint 14 PR 4).**
  Two new discovery surfaces let third-party AI agents (ChatGPT,
  Claude Desktop, Cursor, etc.) find the storefront's product-search
  MCP endpoint at `https://<tenant_id>.mcp.seekmodo.com/mcp` without
  any merchant intervention:

  - **`/.well-known/mcp.json`** — a small JSON discovery document
    served by a new early-init interceptor
    (`catalog/includes/init_includes/init_numinix_seekmodo_well_known.php`,
    registered at `autoLoadConfig[60]`). Advertises the gateway
    endpoint, the `search` tool, the per-IP / per-(tenant,IP) rate
    limits, and a link to the operator runbook. Requires a one-line
    `.htaccess` rewrite (`RewriteRule ^\.well-known/mcp\.json$ index.php [L,QSA]`)
    on stock Zen Cart docroots; falls through cleanly when missing.
  - **`<link rel="mcp-server">` + `<meta name="mcp-server">`** —
    injected into every storefront page's `<head>` via a new
    `NOTIFY_HTML_HEAD_END` observer
    (`NuminixSeekmodoMcpDiscoveryObserver`). No web-server config
    required; works on stock Zen Cart 1.5.8 / 2.0 unmodified.

  Both surfaces emit only when the connector is enabled
  (`numinix_seekmodo_enabled()` true — i.e. paired, mode != off,
  not domain-locked-out) and silently no-op otherwise. Every code
  path is wrapped in `try/catch` — a discovery failure NEVER 500s a
  storefront page.

Full per-version detail: [`zc_plugins/Seekmodo/v1.0.11/CHANGELOG.md`](zc_plugins/Seekmodo/v1.0.11/CHANGELOG.md).

## v1.0.7 — 2026-05-31

- **In-plugin auto-update — admin "Updates" page (Sprint 4 PR 2).**
  New `admin/numinix_seekmodo_updates.php` (sibling of
  `numinix_seekmodo_connect.php`) pulls
  `https://seekmodo.com/plugins/manifest.json`, compares
  `platforms.zen_cart.latest` against the local `pluginVersion`,
  and surfaces release notes + an **Apply update** button. The
  manifest's ed25519 signature is verified against the public key
  vendored at `admin/release-signing.pub`.
- **Daily update-check cron (Sprint 4 PR 3).** New CLI runner
  `admin/numinix_seekmodo_check_updates.php` runs once a day from
  cron. When a new version is found it writes a sentinel row that
  the admin shell renders as a top-bar one-liner linking to the
  Updates page. `tools/install_redline_connector.py` (seekmodo
  monorepo) prints the cron line alongside the existing indexer
  line.
- **One-click apply + rollback (Sprint 4 PR 4).** The Updates page's
  **Apply update** action downloads the signed zip, re-verifies
  SHA-256 + ed25519, snapshots the live tree to
  `.backup-<oldver>/`, expands the new tree, and runs the new
  version's `ScriptedInstaller` upgrade entry-point. A
  **Roll back to vX.Y.Z** link on the same page swaps directories
  back; the last 3 backups are kept and older ones are pruned.
- **Vendored release-signing public key.** `tools/build_release.py`
  (Sprint 4 PR 1) writes `admin/release-signing.pub` into each
  per-version plugin tree on every release build.

Full per-version detail: [`zc_plugins/Seekmodo/v1.0.7/CHANGELOG.md`](zc_plugins/Seekmodo/v1.0.7/CHANGELOG.md).

## v1.0.6 — 2026-05-31

- **Bot-check backend selector (W6c, PROJECT_PLAN.md §P1-14 Phase B).**
  `RemoteConfig::writeThrough()` now mirrors **eight** keys from the
  gateway snapshot (was seven) — adding `bot_check_backend` →
  `NUMINIX_BOT_CHECK_BACKEND`. Values are clamped to `legacy` |
  `gateway`; anything else is dropped (the row is left untouched, and
  the bot-check client falls through to its built-in `legacy`
  default). Operators flip the value from `admin.seekmodo.com` once
  Phase B shadow validation completes on a tenant.
- **Vendored bot-check client.**
  `catalog/includes/functions/numinix_bot_check_client.php` now ships
  inside the plugin tree. Reads `NUMINIX_BOT_CHECK_BACKEND` and routes
  classify / nonce.issue / nonce.verify either at
  `bot-check.numinix.com` (legacy) or at the gateway's `BotCheck\*`
  tools (`/v1/bot.classify`, `/v1/nonce.issue`, `/v1/nonce.verify`)
  when set to `gateway`. `if (!function_exists(...))` guards on every
  helper keep the existing tenant-repo copy as the first-loaded
  authoritative one until the connector deploy runs.
- **Installer row.** `ScriptedInstaller` adds
  `NUMINIX_BOT_CHECK_BACKEND` (default `'legacy'`) to the Seekmodo
  Search configuration group.
- **Tests.** New `tests/W6cBackendSelectorTest.php` pins the 8-key
  writeThrough surface, the gateway/legacy switching path inside the
  bot-check client (URL + header scheme + endpoint remap), and the
  malformed-snapshot guard.

Full per-version detail: [`zc_plugins/Seekmodo/v1.0.6/CHANGELOG.md`](zc_plugins/Seekmodo/v1.0.6/CHANGELOG.md).

## v1.0.5 — 2026-05-30

- **W6b consumption (default_mode + indexer_schedule).**
  `RemoteConfig::writeThrough()` now mirrors **seven** keys from the
  gateway snapshot (was five) — adding `default_mode` →
  `NUMINIX_SEEKMODO_DEFAULT_MODE` and `indexer_schedule` →
  `NUMINIX_SEEKMODO_INDEXER_SCHEDULE`.
- **Mode resolver fall-through.** `numinix_seekmodo_mode()` consults
  `NUMINIX_SEEKMODO_DEFAULT_MODE` when `MODE` is empty / unset /
  invalid, before defaulting to `'off'`.
- **Indexer cron renderer.** New `tools/render_indexer_cron.php`
  translates the `indexer_schedule` enum into a cron line. Consumed
  by the operator-side `tools/install_redline_connector.py` (in the
  seekmodo monorepo) to populate
  `/etc/cron.d/numinix-seekmodo-<tenant>` on managed-mode installs.
- **Installer rows.** ScriptedInstaller now seeds
  `NUMINIX_SEEKMODO_DEFAULT_MODE=active` and
  `NUMINIX_SEEKMODO_INDEXER_SCHEDULE=daily` as safe defaults.
- **Tests.** New `tests/W6bConsumptionTest.php` pins the 5-key →
  7-key writeThrough surface plus the four-case mode-resolver
  fall-through behaviour.

Full per-version detail: [`zc_plugins/Seekmodo/v1.0.5/CHANGELOG.md`](zc_plugins/Seekmodo/v1.0.5/CHANGELOG.md).

## v1.0.4 — 2026-05-29

- LTR P6 conversion-event helpers
  (`numinix_seekmodo_mirror_add_to_cart`, `numinix_seekmodo_mirror_purchase`).
- Filter-context propagation: structured `filters` map on every
  `/v1/search` so the trainer can group clicks by `(query, filter_hash)`
  without a JSON-extract scan.
- `search_event_id` linkage from search response → click beacon →
  trainer's grade joiner.
- New SERP impression beacon helper
  (`numinix_seekmodo_mirror_serp_impression`).
- New `numinix_seekmodo_current_search_event()` accessor used as the
  canonical source-of-truth for the current request's
  `(search_event_id, filter_by, filters, keyword)` tuple.

Full per-version detail: [`zc_plugins/Seekmodo/v1.0.4/CHANGELOG.md`](zc_plugins/Seekmodo/v1.0.4/CHANGELOG.md).

## v1.0.3 — 2026-05-28

- Storefront tuning forwarded to gateway (typo / drop / query_by /
  query_by_weights / sort_by). Hot-fix for the
  `keyword=automotive+rotisserie` regression on Redline.
- Generic filter pass-through — runtime filter-mapping registry
  (`numinix_seekmodo_register_filter_mapping`).
- Local-filter intersection helper for non-indexed filters.
- Type-ahead through the gateway with surface-tagged click mirroring.

Full detail: [`zc_plugins/Seekmodo/v1.0.3/CHANGELOG.md`](zc_plugins/Seekmodo/v1.0.3/CHANGELOG.md).

## v1.0.2 — 2026-05-28

- Forward shopper session / UA / IP to gateway so the bot-check
  classifier runs on `/v1/search`. Closes Seekmodo P0-1 / P0-3.

## v1.0.1 — 2026-05-28

- Connector now pages through gateway results so Zen Cart's local
  pagination sees every matching product (was capped at 10).
- IPv4 forced + connect timeout relaxed (250-750ms) — fixes the flaky
  Cloudflare IPv6 path that was tripping the circuit breaker.
- Response normaliser handles both the gateway's nested
  `results.hits[*].document` envelope and the legacy flat shape.

## v1.0.0 — 2026-05-26

- Initial release. Four swap-points (search, indexer, click beacon,
  type-ahead). Mode-aware (`off` / `shadow` / `enforce`). HMAC-signed
  REST envelope. APCu circuit breaker shared across php-fpm workers.


