<?php
/**
 * Seekmodo Search connector — scripted installer.
 *
 * Creates the NUMINIX_SEEKMODO_* configuration rows on install. MODE
 * defaults to `off` until the merchant completes pairing; pairing then
 * enables the connector locally. Settings are merchant-local Zen Cart
 * configuration rows, not a remote-control channel.
 *
 * Idempotent: re-running install with rows already present is a
 * no-op (Zen Cart's addConfigurationKey honors INSERT IGNORE).
 */

use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

class ScriptedInstaller extends ScriptedInstallBase
{
    private const GROUP_TITLE = 'Seekmodo Search';
    private const GROUP_TITLE_LEGACY = 'Numinix Seekmodo';

    protected function executeInstall()
    {
        $this->renameLegacyGroup();
        $groupId = $this->ensureGroup();
        $this->ensureAdminPage();
        $this->hideGroupFromAdmin($groupId);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_URL', [
            'configuration_title' => 'Seekmodo: Gateway URL',
            'configuration_value' => 'https://mcp.seekmodo.com',
            'configuration_description' => 'Base URL of the Seekmodo MCP gateway. The connector appends <code>/v1/...</code> for REST calls. Leave at the default unless you are pointing at a staging gateway.',
            'configuration_group_id' => $groupId,
            'sort_order' => 100,
        ]);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_TENANT_ID', [
            'configuration_title' => 'Seekmodo: Tenant ID',
            'configuration_value' => '',
            'configuration_description' => 'Per-store tenant identifier issued by <code>services/mcp-gateway/ops/tenant-add.php</code> on the gateway side.',
            'configuration_group_id' => $groupId,
            'sort_order' => 101,
        ]);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_SHARED_SECRET', [
            'configuration_title' => 'Seekmodo: Shared Secret',
            'configuration_value' => '',
            'configuration_description' => 'Per-store HMAC key (64-hex). Captured once at tenant-add time on the gateway; never stored anywhere recoverable.',
            'configuration_group_id' => $groupId,
            'sort_order' => 102,
        ]);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_MODE', [
            'configuration_title' => 'Seekmodo: Mode',
            'configuration_value' => 'off',
            'configuration_description' => 'Local connector mode. One of <b>off</b> | <b>active</b> | <b>shadow</b> | <b>enforce</b>.<br><b>off</b> = bypass Seekmodo cloud search; stock native Zen Cart search unless Enhanced native is explicitly enabled.<br><b>active</b> (recommended) = let the connector self-manage. It begins in shadow, observes gateway health for ~24h, then auto-promotes to enforce. If the gateway misbehaves it auto-demotes back to shadow until it heals. No operator intervention required.<br><b>shadow</b> = manual override. Observation-only; storefront keeps stock native search unless Enhanced native is explicitly enabled.<br><b>enforce</b> = manual override. Always serve gateway results with native fallback on failure.',
            'configuration_group_id' => $groupId,
            'sort_order' => 103,
            'set_function' => 'zen_cfg_select_option(array(\'off\', \'active\', \'shadow\', \'enforce\'),',
        ]);

        // Tenant-wide local default mode the storefront falls back to
        // when MODE is empty.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_DEFAULT_MODE', [
            'configuration_title' => 'Seekmodo: Default Mode',
            'configuration_value' => 'off',
            'configuration_description' => 'Local mode the storefront uses when <b>NUMINIX_SEEKMODO_MODE</b> is empty / unset / invalid. One of <b>off</b> | <b>active</b> | <b>shadow</b> | <b>enforce</b>. This value is configured in Zen Cart and is not remote-controlled.',
            'configuration_group_id' => $groupId,
            'sort_order' => 107,
            'set_function' => 'zen_cfg_select_option(array(\'off\', \'active\', \'shadow\', \'enforce\'),',
        ]);

        // Declarative local indexer schedule. The connector never writes
        // system cron entries; this value is used for admin health display
        // and for the optional fallback cron lines a merchant may install.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_INDEXER_SCHEDULE', [
            'configuration_title' => 'Seekmodo: Indexer Schedule',
            'configuration_value' => 'daily',
            'configuration_description' => 'Local indexer schedule label. One of <b>hourly</b> | <b>every_4h</b> | <b>every_12h</b> | <b>daily</b> | <b>manual</b>. The connector never writes system cron entries. Seekmodo may invoke the signed encapsulated index-trigger endpoint for catalog sync; merchants who prefer their own scheduler can install the documented cron lines themselves.',
            'configuration_group_id' => $groupId,
            'sort_order' => 108,
            'set_function' => 'zen_cfg_select_option(array(\'hourly\', \'every_4h\', \'every_12h\', \'daily\', \'manual\'),',
        ]);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_AUTO_PROMOTE', [
            'configuration_title' => 'Seekmodo: Auto-Promote',
            'configuration_value' => 'true',
            'configuration_description' => 'Master switch for the auto-promotion state machine, which only runs when MODE=active. <b>true</b> (default) = connector advances from bootstrap to shadow to enforce based on observed gateway health, and auto-demotes back to shadow on sustained failures. <b>false</b> = freeze the FSM at its current state (useful while debugging a flaky gateway).',
            'configuration_group_id' => $groupId,
            'sort_order' => 110,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_AUTO_ACTIVATE', [
            'configuration_title' => 'Seekmodo: Auto-Activate Deployed Versions',
            'configuration_value' => 'false',
            'configuration_description' => 'When <b>true</b>, a newer connector or bundled-chatbot version already present under <code>zc_plugins</code> is activated automatically through Zen Cart\'s scripted installer. <b>false</b> (default) preserves Zen Cart\'s manual Plugin Manager upgrade click. Enable only for managed git-synced storefronts where deploying the files is itself the approved upgrade action.',
            'configuration_group_id' => $groupId,
            'sort_order' => 114,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        // The next three rows are FSM bookkeeping the connector writes
        // to itself. Keeping them as configuration rows means a human
        // operator can inspect them via Admin -> Configuration -> Seekmodo
        // Search without a separate dashboard.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_AUTO_STATE', [
            'configuration_title' => 'Seekmodo: Auto-Promote State',
            'configuration_value' => 'bootstrap',
            'configuration_description' => 'Read-only FSM phase. One of: <b>bootstrap</b> (just installed; behaves as shadow), <b>shadow_observing</b> (collecting promotion sample), <b>enforced</b> (serving gateway results with native fallback), <b>shadow_recovering</b> (auto-demoted; healing). Written by the connector — do not edit by hand.',
            'configuration_group_id' => $groupId,
            'sort_order' => 111,
        ]);
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_AUTO_STATE_SINCE', [
            'configuration_title' => 'Seekmodo: Auto-Promote State Since',
            'configuration_value' => '',
            'configuration_description' => 'ISO-8601 UTC timestamp of the last FSM transition. Read-only.',
            'configuration_group_id' => $groupId,
            'sort_order' => 112,
        ]);
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_AUTO_HISTORY', [
            'configuration_title' => 'Seekmodo: Auto-Promote History',
            'configuration_value' => '[]',
            'configuration_description' => 'JSON array of the last 16 FSM transitions: {ts, from, to, reason}. Read-only.',
            'configuration_group_id' => $groupId,
            'sort_order' => 113,
        ]);

        // Legacy single-bucket timeout. Kept for back-compat with older
        // local configuration rows. v1.0.13+ Client.php prefers the
        // split-bucket constants below when available and falls back to
        // this only when neither is set.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_TIMEOUT_MS', [
            'configuration_title' => 'Seekmodo: Hot-Path Timeout (ms) — Legacy',
            'configuration_value' => '250',
            'configuration_description' => 'Legacy single-bucket timeout, kept for back-compat with older local configuration rows. v1.0.13+ uses <code>NUMINIX_SEEKMODO_SEARCH_TIMEOUT_MS</code> + <code>NUMINIX_SEEKMODO_INDEX_TIMEOUT_MS</code> instead.',
            'configuration_group_id' => $groupId,
            'sort_order' => 104,
        ]);

        // v1.0.13 — split-bucket timeouts. Search/events runs on
        // the storefront hot path and must never make the page
        // wait; index runs from cron and needs minutes of headroom
        // for a cold Typesense collection upsert.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_SEARCH_TIMEOUT_MS', [
            'configuration_title' => 'Seekmodo: Search Timeout (ms)',
            'configuration_value' => '1500',
            'configuration_description' => 'Per-call timeout for /v1/search and /v1/events in milliseconds. Storefront hot path. Default <b>1500</b>; valid range 80&ndash;5000. Lowered values trip the circuit breaker faster on a slow gateway; higher values block the storefront longer before falling back to native LIKE.',
            'configuration_group_id' => $groupId,
            'sort_order' => 1041,
        ]);

        // CAUTION: keep configuration_description text free of the literal
        // substring "NULL" (case-sensitive). Zen Cart's
        // queryFactory::getBindVarValue() rewrites any 'string'-typed bind
        // value matching the regex `/NULL/` to the SQL keyword `null`,
        // which the configuration_description NOT-NULL column then
        // rejects with "Column 'configuration_description' cannot be
        // null" mid-upgrade. (See ZC core
        // includes/classes/db/mysql/query_factory.php case 'string'.)
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_INDEX_TIMEOUT_MS', [
            'configuration_title' => 'Seekmodo: Index Timeout (ms)',
            'configuration_value' => '30000',
            'configuration_description' => 'Per-call timeout for /v1/index (catalog upserts) in milliseconds. Cron path. Default <b>30000</b>; valid range 1000&ndash;120000. Bulk Typesense upserts of 500 docs/req routinely take 5&ndash;15s on a cold collection; the historical 250ms shared timeout was too tight and silently dropped indexer writes.',
            'configuration_group_id' => $groupId,
            'sort_order' => 1042,
        ]);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_INDEX_BATCH', [
            'configuration_title' => 'Seekmodo: Index Batch Size',
            'configuration_value' => '500',
            'configuration_description' => 'Max documents per /v1/index call. The gateway accepts up to 1000 per call; we default to 500 to leave headroom. Lower this if PHP memory/upload limits force smaller batches.',
            'configuration_group_id' => $groupId,
            'sort_order' => 105,
        ]);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_DEBUG', [
            'configuration_title' => 'Seekmodo: Debug Logging',
            'configuration_value' => 'false',
            'configuration_description' => 'When <b>true</b>, logs every hot-path call to <code>logs/numinix_seekmodo.log</code>. Useful during shadow / enforce verification windows; turn off in steady-state production.',
            'configuration_group_id' => $groupId,
            'sort_order' => 106,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        // Sprint 3 PR 6 (v1.0.14+) — typeahead path toggle. Default
        // <b>false</b> = route typeahead through the gateway's new
        // SuggestTool at <code>/v1/suggest</code> (Sprint 3 PR 3).
        // Flipping to <b>true</b> forces the legacy /v1/search path
        // for the cutover window — useful when the gateway is older
        // than Sprint 3 (no SuggestTool registered) or during a
        // rollback drill. The runtime per-call equivalent is
        // `opts.use_search=true` on a `numinix_seekmodo_run_typeahead`
        // call.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_TYPEAHEAD_USE_SEARCH', [
            'configuration_title' => 'Seekmodo: Typeahead via /v1/search (legacy)',
            'configuration_value' => 'false',
            'configuration_description' => 'When <b>false</b> (default), typeahead routes through the gateway\'s dedicated SuggestTool at <code>/v1/suggest</code> and meters against the <code>searches_suggest</code> bucket. When <b>true</b>, falls back to the v1.0.13 path that posts a slim payload to <code>/v1/search</code> and meters against <code>searches_text</code>. Flip to <b>true</b> for the cutover window if the gateway is older than Sprint 3 (no SuggestTool) or during a rollback drill.',
            'configuration_group_id' => $groupId,
            'sort_order' => 111,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        // v1.3.69 — storefront suggest widget. Default is the subscribed
        // `<seekmodo-suggest>` split-rail bundle, not the v1.0.20 legacy
        // dropdown. Empty-corpus / 502 recovery scripts previously
        // stamped USE_LEGACY=true in the configuration table; that
        // leftover is why some paired stores never got the UI that
        // Seekmodo already ships elsewhere. Installer default is false;
        // executeUpgrade also resets leftover true so a Plugin Manager
        // upgrade restores the default without a manual SQL flip.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_SUGGEST_ENABLED', [
            'configuration_title' => 'Seekmodo: Storefront Suggest',
            'configuration_value' => 'true',
            'configuration_description' => 'When <b>true</b> (default), the connector injects the Seekmodo suggest widget on the storefront search box. Set to <b>false</b> to suppress the widget site-wide.',
            'configuration_group_id' => $groupId,
            'sort_order' => 1111,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_SUGGEST_USE_LEGACY', [
            'configuration_title' => 'Seekmodo: Use Legacy Suggest Dropdown',
            'configuration_value' => 'false',
            'configuration_description' => 'Ignored. Suggestions always use the Seekmodo widget selected by Suggest Layout (default split-rail). Enhanced Native fills that same widget from the store.',
            'configuration_group_id' => $groupId,
            'sort_order' => 1112,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        // Sprint 4 PR 6 (v1.0.15+) — recommendations + AI product
        // bundle storefront placements. Default <b>false</b>: the
        // observer doesn't inject any `<div data-seekmodo-placement>`
        // markup, the AJAX endpoint short-circuits, and the JS module
        // finds no placeholders to render. Flip to <b>true</b> to
        // light up the PDP/cart/category recommendation widgets +
        // bundle composer. Per-tenant feature entitlement (Starter+
        // for recommendations, Growth+ for bundles) is enforced on
        // the gateway side — a Hobby tenant flipping this on will
        // see the placeholder divs render but each fetch will 402
        // and leave the slot empty.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED', [
            'configuration_title' => 'Seekmodo: Storefront Recommendations',
            'configuration_value' => 'false',
            'configuration_description' => 'When <b>true</b>, the connector injects recommendation + bundle widget placeholders into the PDP / cart / category templates and renders them via <code>numinix_seekmodo_recommend.php</code>. Each rendered widget bills one <code>searches</code> token against your monthly quota and lands in the <code>searches_recommend</code> display bucket on admin.seekmodo.com -> Usage. Bots are excluded server-side. Requires the gateway to be Sprint 4 or newer and the tenant to be opted-in via admin.seekmodo.com -> Recommendations.',
            'configuration_group_id' => $groupId,
            'sort_order' => 112,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        // Sprint 12 (v1.0.8+) — tenant domain lock. Empty (default) = no
        // lock; the connector behaves exactly as before. Non-empty = the
        // connector short-circuits every hot-path entry whose current host
        // doesn't match (same code path as MODE=off), letting dev / staging /
        // test storefronts carry the connector without polluting the
        // production tenant's search index, click stream, or auto-promote FSM.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_LOCKED_DOMAIN', [
            'configuration_title' => 'Seekmodo: Locked Storefront Domain',
            'configuration_value' => '',
            'configuration_description' => 'Local canonical production storefront host this tenant is locked to. Empty (default) = no lock; route everything. Non-empty = this connector short-circuits to native Zen Cart search when the current host is neither the lock nor an allowlisted same-apex preview host. Only the locked host indexes and posts analytics/LTR events. Configure locally in Zen Cart; not remote-controlled.',
            'configuration_group_id' => $groupId,
            'sort_order' => 114,
        ]);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_ALLOWED_STOREFRONT_HOSTS', [
            'configuration_title' => 'Seekmodo: Allowed Preview Hosts',
            'configuration_value' => '',
            'configuration_description' => 'JSON array of same-apex staging/dev hosts allowed read-only Seekmodo search against the production catalog. Empty = none. Configure locally in Zen Cart; not remote-controlled.',
            'configuration_group_id' => $groupId,
            'sort_order' => 115,
        ]);

        // v1.0.17 — SKU / part-number exact-match boost. Port of the
        // AKS connector's Sprint 2 EzNumberBooster helper. When the
        // shopper's query matches the SKU-shape regex below, the
        // search payload builder sets `prioritize_exact_match=true`
        // so an exact match on a SKU-bearing field jumps to position
        // 0 regardless of textual relevance scoring. Configurable
        // here; helper lives in includes/functions/numinix_seekmodo_search_lib.php.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_SKU_BOOST_ENABLED', [
            'configuration_title' => 'Seekmodo: SKU Exact-Match Boost',
            'configuration_value' => 'true',
            'configuration_description' => 'When <b>true</b> (default), shopper queries that look like a SKU / part number (alphanumeric + dashes/underscores/dots, 2-32 chars) get <code>prioritize_exact_match=true</code> on the gateway call so the exact-SKU product floats to position 0. Multi-word natural-language queries are unaffected (they still rank by relevance). Generic port of the AKS connector\'s Sprint 2 EzNumberBooster — applies to the full-search path AND the legacy /v1/search-based typeahead fallback. Set to <b>false</b> to disable.',
            'configuration_group_id' => $groupId,
            'sort_order' => 113,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        // v1.0.17 — Trigger regex for the SKU exact-match boost.
        // Default `/^[A-Za-z0-9][A-Za-z0-9_\-\.]{1,31}$/` covers
        // single-token alphanumeric queries 2-32 chars long that
        // start with a letter or digit. A storefront with a non-
        // standard SKU shape (e.g. SKUs that contain spaces or
        // slashes) can override this in init_includes/. A malformed
        // override regex is treated as a no-op — the storefront
        // never 500s on a bad regex.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_SKU_BOOST_TRIGGER_REGEX', [
            'configuration_title' => 'Seekmodo: SKU Boost Trigger Regex',
            'configuration_value' => '/^[A-Za-z0-9][A-Za-z0-9_\-\.]{1,31}$/',
            'configuration_description' => 'Regex (with delimiters) that the connector matches the trimmed shopper query against to decide whether to apply <b>NUMINIX_SEEKMODO_SKU_BOOST_ENABLED</b>. Default matches single-token alphanumeric queries 2-32 chars long (covers most SKU and part-number shapes). Override this if your catalogue uses non-standard SKUs (e.g. SKUs containing spaces or slashes). A malformed regex is treated as a no-op so a typo here cannot break the storefront.',
            'configuration_group_id' => $groupId,
            'sort_order' => 113,
            'set_function' => null,
        ]);

        // v1.0.19 (search-features-plan Sprint 6 PR 1) -- category
        // landing-page redirect. Klevu / Algolia parity: a query that
        // closely matches a single storefront category redirects to
        // that category page instead of rendering a SERP. Default
        // <b>true</b>. Resolver lives in
        // includes/functions/numinix_seekmodo_category_redirect_lib.php;
        // observer hook is NOTIFY_HEADER_START_ADVANCED_SEARCH_RESULTS.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_CATEGORY_REDIRECT_ENABLED', [
            'configuration_title' => 'Seekmodo: Category Redirect',
            'configuration_value' => 'true',
            'configuration_description' => 'When <b>true</b> (default), a shopper query that closely matches a single storefront category redirects to that category landing page instead of rendering an advanced_search_result SERP. Same UX pattern as Klevu / Algolia. Matching is conservative: a high similarity floor plus a clear-winner gap so we only redirect when there is genuinely no ambiguity. Set to <b>false</b> to disable. Configure locally in Zen Cart; not remote-controlled.',
            'configuration_group_id' => $groupId,
            'sort_order' => 115,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_CATEGORY_REDIRECT_MIN_SIMILARITY', [
            'configuration_title' => 'Seekmodo: Category Redirect Similarity Floor',
            'configuration_value' => '0.92',
            'configuration_description' => 'Minimum similarity score (0.80&ndash;1.00) the best category match must clear for the connector to fire a redirect. Default <b>0.92</b> is conservative -- only redirect on near-exact or order-invariant token matches. Lower values surface more redirects but increase the risk of landing the shopper on a related-but-wrong category. Values below 0.80 are clamped to 0.80 at runtime.',
            'configuration_group_id' => $groupId,
            'sort_order' => 116,
            'set_function' => null,
        ]);

        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_CATEGORY_REDIRECT_CLEAR_WINNER_GAP', [
            'configuration_title' => 'Seekmodo: Category Redirect Clear-Winner Gap',
            'configuration_value' => '0.05',
            'configuration_description' => 'Minimum gap (0.00&ndash;0.20) between the best and second-best category match scores. Prevents the connector from picking arbitrarily between two equally-good candidates -- e.g. a query like "personalised mugs" matching both <b>Personalised Mugs &gt; All Personalised Mugs</b> and <b>Personalised Mugs &gt; Mugs For Her</b>. When the gap is below this floor, the shopper falls through to the regular SERP so they can see both candidates. An exact-score-1.0 winner bypasses this check.',
            'configuration_group_id' => $groupId,
            'sort_order' => 117,
            'set_function' => null,
        ]);

        // M5 — claim-token pairing scratch space. Written by
        // numinix_seekmodo_connect.php at mint-time, read by the
        // storefront callback, and cleared on successful pair.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_INSTALL_TOKEN', [
            'configuration_title' => 'Seekmodo: Install Token',
            'configuration_value' => '',
            'configuration_description' => 'Internal: short-lived install token used by the M5 claim-token pairing flow. Cleared automatically on successful pair. Read-only; do not edit by hand.',
            'configuration_group_id' => $groupId,
            'sort_order' => 200,
        ]);
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_INSTALL_TOKEN_EXP', [
            'configuration_title' => 'Seekmodo: Install Token Expires At',
            'configuration_value' => '0',
            'configuration_description' => 'Internal: unix timestamp the install_token above expires at. Read-only.',
            'configuration_group_id' => $groupId,
            'sort_order' => 201,
        ]);

        // SM-173 — 100% in-admin customizable UI & widget config JSON blob.
        $this->addConfigurationKeyCompat('NUMINIX_SEEKMODO_UI_CONFIG', [
            'configuration_title' => 'Seekmodo: Admin UI & Widget Config',
            'configuration_value' => '',
            'configuration_description' => 'JSON configuration managed by the Seekmodo Concept 4 Zen Cart admin UI (SERP, Typeahead, Recommendations, Ask AI & Chat, Vehicle Fitment, Settings).',
            'configuration_group_id' => $groupId,
            'sort_order' => 205,
        ]);

        $this->ensurePluginControlActive();
        $this->cleanupLegacyExternalArtifacts();
        $this->resetLeftoverLegacySuggest();
        $this->removeLegacyChatTicketAdminPages();

        return true;
    }

    /**
     * SM-173 — Remove any legacy embedded Chat Inbox or Tickets admin_pages
     * rows from older connector installs. Chat Inbox and Tickets live in the
     * centralized Seekmodo portal (admin.seekmodo.com).
     */
    private function removeLegacyChatTicketAdminPages(): void
    {
        if (!defined('TABLE_ADMIN_PAGES')) {
            return;
        }
        $legacyKeys = [
            'numinixSeekmodoInbox',
            'numinixSeekmodoTickets',
            'numinixSeekmodoChat',
            'numinixSeekmodoChatInbox',
        ];
        foreach ($legacyKeys as $key) {
            if (function_exists('zen_deregister_admin_pages')) {
                zen_deregister_admin_pages($key);
            } elseif (isset($this->dbConn)) {
                $this->dbConn->Execute(
                    "DELETE FROM " . TABLE_ADMIN_PAGES . " WHERE page_key = '" . $key . "'"
                );
            }
        }
    }

    /**
     * v1.0.8 bridge fix for a Zen Cart core ≥ 2.2.0 bug.
     *
     * `Zencart\PluginSupport\ScriptedInstallerFactory::make()` builds
     * the per-plugin installer with just `($dbConn, $errorContainer)`
     * and never calls `setVersionDetails()`. Core's
     * `doUpgrade()` then calls `updateZenCoreDbFields()`, which reads
     * the typed `$pluginKey` + `$version` properties, and PHP throws
     *
     *     Typed property Zencart\PluginSupport\ScriptedInstaller::
     *     $pluginKey must not be accessed before initialization
     *
     * which the Plugin Manager surfaces as a generic 500 right after
     * the operator clicks "Upgrade".
     *
     * `doInstall()` / `doUninstall()` don't touch the typed
     * properties, so install + uninstall still work — only the
     * upgrade button is affected upstream. We bridge by deriving the
     * three properties from `__DIR__` and forwarding to
     * `setVersionDetails()` before delegating to the parent, so the
     * fix Just Works on any Zen Cart that ever wires the factory
     * correctly in a future patch (the precondition stays satisfied
     * either way).
     *
     * v1.0.13 follow-up — the override has to coexist with **two**
     * upstream ScriptedInstaller signatures:
     *
     *   * Stock Zen Cart 2.0.1 ships `public function doUpgrade()`
     *     (no parameters, no return type) and the same for
     *     `executeUpgrade()`. `setVersionDetails()` and the typed
     *     `$pluginKey/$version/$pluginDir` properties don't exist —
     *     none of the bridge work is needed there.
     *   * Zen Cart 2.0.1+ patched to v2.2.0 (and v2.2.0+ proper)
     *     ships `public function doUpgrade($oldVersion): ?bool`,
     *     plus the typed properties and `setVersionDetails()`.
     *
     * Tenants in the wild are split across both shapes (numinix.com
     * = patched core; redlinestands = stock 2.0.1). A signature that
     * hard-codes one shape fails LSP compatibility on the other and
     * Plugin Manager 500's at class-load time. We keep the override
     * permissive (`$oldVersion = null`, `: ?bool` return is covariant
     * addition over the no-return-type parent) and detect the parent
     * shape with Reflection at call time so the bridge runs only
     * where it's needed.
     *
     * @return bool|null
     */
    public function doUpgrade($oldVersion = null): ?bool
    {
        $this->bridgeVersionDetails($oldVersion);

        // Stock ZC 2.0.1 ScriptedInstaller has no doUpgrade(); calling
        // parent or reflecting it 500s Plugin Manager on tenants like KIP.
        if (!method_exists(parent::class, 'doUpgrade')) {
            return (bool) $this->executeUpgrade($oldVersion);
        }

        // ZC 2.2.0+ parent::doUpgrade() hits updateZenCoreDbFields() which
        // needs typed $pluginKey/$version; skip parent when we only need
        // idempotent config back-fill (same pattern as TM v1.3.6).
        if (method_exists(parent::class, 'setVersionDetails')) {
            return (bool) $this->executeUpgrade($oldVersion);
        }

        $parentMethod = new \ReflectionMethod(parent::class, 'doUpgrade');
        $result = $parentMethod->getNumberOfParameters() > 0
            ? parent::doUpgrade($oldVersion)
            : parent::doUpgrade();

        return $result === null ? null : (bool) $result;
    }

    /**
     * Stock ZC 2.0.1 lacks ScriptedInstallHelpers on the core installer
     * base class; without these shims, Install/Upgrade fatals on
     * $this->addConfigurationKeyCompat().
     *
     * @return bool|null
     */
    public function doInstall(): ?bool
    {
        $this->bridgeVersionDetails(null);
        $installed = $this->executeInstall();

        return $installed === null ? null : (bool) $installed;
    }

    /**
     * Re-running `executeInstall()` is the idempotent upgrade path:
     * every method it calls is either an INSERT IGNORE
     * (`addConfigurationKey` -> `getConfigurationKeyDetails` short-
     * circuit), a NOT-EXISTS-gated registration
     * (`zen_register_admin_pages`), or an UPDATE that's a no-op when
     * already in the target state (`hideGroupFromAdmin`,
     * `renameLegacyGroup`). So upgrading from any prior version to
     * v1.0.9 will:
     *
     *   - back-fill the `admin_pages` rows for the
     *     "Connect to Seekmodo" + "Seekmodo Updates" links if a
     *     previous install used `install_connector.py`'s SQL bootstrap
     *     and bypassed Zen Cart's Plugin Manager flow (in which case
     *     `ensureAdminPage()` never ran),
     *   - add any new configuration rows (e.g.
     *     `NUMINIX_SEEKMODO_LOCKED_DOMAIN` from v1.0.8),
     *   - leave existing rows untouched.
     *
     * v1.0.9 itself adds NO new configuration rows — the new behaviour
     * (zero-touch notifier observer) is purely code in the plugin tree
     * and is picked up the next time application_top.php's auto_loaders
     * stage runs (which on a `numinix-mcp-deploy.path`-driven rsync
     * happens immediately, no admin click required).
     *
     * @param string $oldVersion
     * @return bool
     */
    protected function executeUpgrade($oldVersion = null)
    {
        // Optional `$oldVersion` keeps this signature LSP-compatible
        // with both ZC 2.0.1's `executeUpgrade()` and ZC 2.2.0+'s
        // `executeUpgrade($oldVersion)`. The upgrade path is an idempotent
        // re-run of `executeInstall()` (which also resets leftover
        // `NUMINIX_SEEKMODO_SUGGEST_USE_LEGACY=true` rows), followed by
        // one-time versioned migrations such as the v1.4.0 Enhanced
        // Native default reset.
        $previousVersion = $this->currentPluginControlVersion();
        $effectiveOldVersion = (is_string($oldVersion) && trim($oldVersion) !== '')
            ? $oldVersion
            : $previousVersion;
        $result = $this->executeInstall();
        $this->resetEnhancedNativeUpgradeDefault($effectiveOldVersion);
        // Upgrades from pre-v1.3.115 copies must not leave the old
        // web-accessible root shims, cron file, or .well-known artifacts in
        // place. Cleanup is marker-gated and only removes files those
        // installers provably wrote; fresh installs are unaffected.
        $this->cleanupLegacyExternalArtifacts();
        return $result === null ? true : (bool) $result;
    }

    /**
     * Read the active version recorded before executeInstall() marks this
     * tree current. Zen Cart cores before 2.2 do not pass `$oldVersion` to
     * executeUpgrade(), so versioned migrations need this local fallback.
     *
     * @return string|null
     */
    private function currentPluginControlVersion(): ?string
    {
        if (!defined('TABLE_PLUGIN_CONTROL')) {
            return null;
        }
        try {
            $row = $this->dbConn->Execute(
                "SELECT version FROM " . TABLE_PLUGIN_CONTROL
                . " WHERE unique_key = 'Seekmodo' LIMIT 1"
            );
            if (!$row || $row->EOF) {
                return null;
            }
            $version = trim((string) $row->fields['version']);
            return $version !== '' ? $version : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * v1.4.0 turns Enhanced Native off by default so mode=off really is
     * stock Zen Cart search. Earlier releases seeded the same true value
     * automatically, so an existing true cannot be distinguished from the
     * old default. Reset it once during upgrades from pre-v1.4.0; merchants
     * can deliberately re-enable the setting afterward.
     *
     * @param string|null $oldVersion
     */
    private function resetEnhancedNativeUpgradeDefault($oldVersion): void
    {
        if (is_string($oldVersion) && trim($oldVersion) !== '') {
            $oldNormalized = ltrim(strtolower(trim($oldVersion)), 'v');
            if (preg_match('/^\d+\.\d+\.\d+/', $oldNormalized, $versionMatch)
                && version_compare($versionMatch[0], '1.4.0', '>=')
            ) {
                return;
            }
        }

        $key = 'NUMINIX_SEEKMODO_UI_CONFIG';
        $row = $this->dbConn->Execute(
            "SELECT configuration_value FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $key . "' LIMIT 1"
        );
        if (!$row || $row->EOF) {
            return;
        }
        $raw = (string) $row->fields['configuration_value'];
        if ($raw === '') {
            return;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['settings']['enhanced_native'])) {
            return;
        }
        $current = $decoded['settings']['enhanced_native'];
        $enabled = $current === true
            || in_array(strtolower((string) $current), ['1', 'true', 'yes', 'on'], true);
        if (!$enabled) {
            return;
        }
        $decoded['settings']['enhanced_native'] = false;
        $encoded = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded) || $encoded === '') {
            return;
        }
        $this->dbConn->Execute(
            "UPDATE " . TABLE_CONFIGURATION
            . " SET configuration_value = '" . zen_db_input($encoded) . "'"
            . " WHERE configuration_key = '" . $key . "'"
        );
    }

    /**
     * v1.3.69 — paired / subscribed stores should get the same
     * split-rail `<seekmodo-suggest>` widget Seekmodo ships as the
     * default. Recovery scripts previously wrote
     * NUMINIX_SEEKMODO_SUGGEST_USE_LEGACY=true into `configuration`;
     * that leftover is not a merchant opt-in. Reset it on every
     * Plugin Manager upgrade so the installer default actually
     * lands. Operators who still need the v1.0.20 dropdown can flip
     * the row back after upgrade.
     *
     * Avoid the substring "NULL" in any bind-string (queryFactory
     * string binds rewrite /NULL/ to SQL null). This uses Execute()
     * with a literal SQL string, so it is safe either way.
     */
    private function resetLeftoverLegacySuggest(): void
    {
        $this->dbConn->Execute(
            'UPDATE ' . TABLE_CONFIGURATION
            . " SET configuration_value = 'false'"
            . " WHERE configuration_key = 'NUMINIX_SEEKMODO_SUGGEST_USE_LEGACY'"
            . " AND LOWER(configuration_value) IN ('true', '1', 'yes', 'on')"
        );
    }

    protected function executeUninstall()
    {
        // Remove every connector-owned runtime row, including rows written
        // after install (UI config, indexer state, billing/denial sentinels).
        // The prefix is connector-reserved; no stock Zen Cart key uses it.
        $prefix = 'NUMINIX_SEEKMODO_';
        $this->dbConn->Execute(
            'DELETE FROM ' . TABLE_CONFIGURATION
            . " WHERE SUBSTRING(configuration_key, 1, " . strlen($prefix) . ") = '" . $prefix . "'"
        );
        $this->dbConn->Execute(
            'DELETE FROM ' . TABLE_CONFIGURATION
            . " WHERE configuration_key = 'NUMINIX_BOT_CHECK_BACKEND'"
        );

        // The local copy of the product-to-vehicle list (vehicle fitment).
        $this->dbConn->Execute(
            'DROP TABLE IF EXISTS ' . (defined('DB_PREFIX') ? DB_PREFIX : '') . 'seekmodo_fitment'
        );

        // Remove the connector's configuration group and its visibility row.
        if (defined('TABLE_CONFIGURATION_GROUP')) {
            $groups = $this->dbConn->Execute(
                'SELECT configuration_group_id FROM ' . TABLE_CONFIGURATION_GROUP
                . " WHERE configuration_group_title IN ('"
                . zen_db_input(self::GROUP_TITLE) . "', '" . zen_db_input(self::GROUP_TITLE_LEGACY) . "')"
            );
            $ids = [];
            while (!$groups->EOF) {
                $ids[] = (int) $groups->fields['configuration_group_id'];
                $groups->MoveNext();
            }
            foreach ($ids as $gid) {
                if ($gid <= 0) {
                    continue;
                }
                $this->dbConn->Execute(
                    'DELETE FROM ' . TABLE_CONFIGURATION
                    . " WHERE configuration_key = 'CONFIGURATION_GROUP_VISIBLE_" . $gid . "'"
                );
                $this->dbConn->Execute(
                    'DELETE FROM ' . TABLE_CONFIGURATION_GROUP
                    . ' WHERE configuration_group_id = ' . $gid
                );
            }
        }

        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages('numinixSeekmodoConnect');
            zen_deregister_admin_pages('numinixSeekmodoUpdates');
        }
        // Zen Cart keeps the permissions admin profiles had for these pages.
        if (defined('TABLE_ADMIN_PAGES_TO_PROFILES')) {
            $this->dbConn->Execute(
                'DELETE FROM ' . TABLE_ADMIN_PAGES_TO_PROFILES . " WHERE page_key IN ('numinixSeekmodoConnect', 'numinixSeekmodoUpdates')"
            );
        }
        $this->removeLegacyChatTicketAdminPages();
        $this->cleanupLegacyExternalArtifacts();
        $this->cleanupRuntimeArtifacts();
    }

    /**
     * Remove endpoint files written outside zc_plugins by pre-v1.3.115
     * installers. Files are deleted only when their contents carry an
     * unmistakable Seekmodo marker; unknown or merchant-replaced files are
     * left untouched. This is cleanup only — the current installer never
     * creates these files.
     */
    private function cleanupLegacyExternalArtifacts(): void
    {
        if (!defined('DIR_FS_CATALOG') || !is_string(DIR_FS_CATALOG) || DIR_FS_CATALOG === '') {
            return;
        }
        $root = rtrim(str_replace('\\', '/', DIR_FS_CATALOG), '/');
        if ($root === '' || !is_dir($root)) {
            return;
        }

        $rootFiles = [
            'numinix_seekmodo_pair_callback.php',
            'numinix_seekmodo_suggest.php',
            'numinix_seekmodo_push_catalog.php',
            'numinix_seekmodo_push_restock.php',
            'numinix_seekmodo_click.php',
            'numinix_seekmodo_recommend.php',
            'numinix_seekmodo_index_delta.php',
            'numinix_seekmodo_forget_me.php',
            'numinix_seekmodo_reconcile_cron.php',
            'numinix_seekmodo_index_trigger.php',
        ];
        foreach ($rootFiles as $file) {
            $this->removeOwnedLegacyFile($root . '/' . $file, ['numinix_seekmodo', 'Seekmodo']);
        }

        foreach (['suggest.php', 'suggest', '.htaccess'] as $file) {
            $this->removeOwnedLegacyFile($root . '/v1/' . $file, ['Seekmodo', '# Parent of /v1/suggest']);
        }
        // v1.3.92 to v1.3.100 used a folder here, which later versions renamed.
        foreach (array_merge([$root . '/v1/suggest'], glob($root . '/v1/suggest.dirbak.*') ?: []) as $dir) {
            if (is_dir($dir) && !is_link($dir)) {
                foreach (['index.php', '.htaccess'] as $file) {
                    $this->removeOwnedLegacyFile($dir . '/' . $file, ['Seekmodo']);
                }
                $this->removeEmptyDirectory($dir);
            }
        }
        $this->removeEmptyDirectory($root . '/v1');

        $this->removeOwnedLegacyFile(
            $root . '/.well-known/mcp.json',
            ['numinix-seekmodo-zen-cart-connector', 'Seekmodo product search']
        );
        $this->removeOwnedLegacyFile(
            $root . '/.well-known/.htaccess',
            ['Auto-written by Numinix Seekmodo connector']
        );
        $this->removeEmptyDirectory($root . '/.well-known');

        // Older versions also wrote the discovery file to the server document
        // root for subdirectory installs. Apply the same strict marker check.
        $docroot = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim(str_replace('\\', '/', (string) $_SERVER['DOCUMENT_ROOT']), '/') : '';
        if ($docroot !== '' && $docroot !== $root && is_dir($docroot)) {
            $this->removeOwnedLegacyFile(
                $docroot . '/.well-known/mcp.json',
                ['numinix-seekmodo-zen-cart-connector', 'Seekmodo product search']
            );
            $this->removeOwnedLegacyFile(
                $docroot . '/.well-known/.htaccess',
                ['Auto-written by Numinix Seekmodo connector']
            );
            $this->removeEmptyDirectory($docroot . '/.well-known');
        }

        // Remove only the exact per-tenant cron file name older versions used,
        // and only when its content is plainly the connector's managed block.
        $tenant = defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) constant('NUMINIX_SEEKMODO_TENANT_ID')) : '';
        if ($tenant !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $tenant) === 1) {
            $this->removeOwnedLegacyFile(
                '/etc/cron.d/numinix-seekmodo-' . $tenant,
                ['numinix_seekmodo', 'Seekmodo']
            );
        }
    }

    /**
     * Remove connector-owned runtime cache/log artifacts on uninstall.
     * These exact paths are safe to delete, but they are intentionally not
     * removed during upgrade because operators may still need recent logs
     * for diagnostics.
     */
    private function cleanupRuntimeArtifacts(): void
    {
        if (!defined('DIR_FS_CATALOG') || !is_string(DIR_FS_CATALOG) || DIR_FS_CATALOG === '') {
            return;
        }
        $root = rtrim(str_replace('\\', '/', DIR_FS_CATALOG), '/');
        if ($root === '' || !is_dir($root)) {
            return;
        }
        $logDir = defined('DIR_FS_LOGS') && is_string(DIR_FS_LOGS) && DIR_FS_LOGS !== ''
            ? rtrim(str_replace('\\', '/', DIR_FS_LOGS), '/')
            : $root . '/logs';
        foreach ([
            'numinix_seekmodo.log',
            'numinix_seekmodo.log.1',
            'numinix_seekmodo_indexer.log',
            'numinix_seekmodo_delta.log',
            'numinix_seekmodo_push_catalog.lock',
            'numinix_seekmodo_index_delta.lock',
            '.numinix_seekmodo_promotion_observed',
            '.numinix_seekmodo_promotion_errors',
        ] as $file) {
            $path = $logDir . '/' . $file;
            if (is_file($path) && !is_link($path)) {
                @unlink($path);
            }
        }
        $cacheDirs = [$root . '/cache/numinix_seekmodo'];
        if (defined('DIR_FS_SQL_CACHE') && is_string(DIR_FS_SQL_CACHE) && DIR_FS_SQL_CACHE !== '') {
            $cacheDirs[] = rtrim(str_replace('\\', '/', DIR_FS_SQL_CACHE), '/') . '/numinix_seekmodo';
        }
        $cacheDirs[] = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/numinix_seekmodo';
        foreach (array_unique($cacheDirs) as $cacheDir) {
            $this->removeTreeSafely($cacheDir);
        }
    }

    private function removeTreeSafely(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        $real = realpath($path);
        if ($real === false) {
            return;
        }
        $real = str_replace('\\', '/', $real);
        if (!preg_match('#/numinix_seekmodo$#', $real)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $itemPath = $item->getPathname();
            if ($item->isLink()) {
                continue;
            }
            if ($item->isDir()) {
                @rmdir($itemPath);
            } elseif (is_file($itemPath)) {
                @unlink($itemPath);
            }
        }
        @rmdir($real);
    }

    /**
     * @param list<string> $markers
     */
    private function removeOwnedLegacyFile(string $path, array $markers): bool
    {
        if ($path === '' || is_link($path) || !is_file($path)) {
            return false;
        }
        $contents = @file_get_contents($path);
        if (!is_string($contents)) {
            return false;
        }
        foreach ($markers as $marker) {
            if ($marker !== '' && stripos($contents, $marker) !== false) {
                return @unlink($path);
            }
        }
        return false;
    }

    private function removeEmptyDirectory(string $path): void
    {
        if ($path === '' || !is_dir($path) || is_link($path)) {
            return;
        }
        @rmdir($path);
    }

    /**
     * Register the admin "Connect to Seekmodo" page so it shows up in
     * the Tools menu. ZC 1.5.7 uses zen_register_admin_page()
     * (singular); 1.5.8+ plugin manager adds zen_register_admin_pages()
     * (plural). Shared helper in numinix_seekmodo_admin_pages.php
     * handles both; fall back to direct INSERT when neither API exists.
     */
    private function ensureAdminPage(): void
    {
        $helper = __DIR__ . '/../admin/includes/functions/extra_functions/numinix_seekmodo_admin_pages.php';
        if (is_file($helper)) {
            require_once $helper;
            if (function_exists('numinix_seekmodo_ensure_admin_pages')) {
                numinix_seekmodo_ensure_admin_pages();
                return;
            }
        }

        if (function_exists('zen_register_admin_pages')) {
            zen_register_admin_pages(
                'numinixSeekmodoConnect',
                'BOX_TOOLS_NUMINIX_SEEKMODO_CONNECT',
                'FILENAME_NUMINIX_SEEKMODO_CONNECT',
                '',
                'tools',
                'Y',
                500
            );
            return;
        }

        if (!function_exists('zen_register_admin_page')) {
            return;
        }

        if (!function_exists('zen_page_key_exists') || !zen_page_key_exists('numinixSeekmodoConnect')) {
            zen_register_admin_page(
                'numinixSeekmodoConnect',
                'BOX_TOOLS_NUMINIX_SEEKMODO_CONNECT',
                'FILENAME_NUMINIX_SEEKMODO_CONNECT',
                '',
                'tools',
                'Y',
                500
            );
        }
    }

    /**
     * Flip CONFIGURATION_GROUP_VISIBLE_<gid> to 'false' so the
     * "Seekmodo Search" group disappears from Admin -> Configuration.
     * The rows themselves stay merchant-local; the guided Connect screen
     * is the primary editing surface. Idempotent.
     */
    private function hideGroupFromAdmin(int $groupId): void
    {
        global $db;
        $db->Execute(
            "UPDATE " . TABLE_CONFIGURATION
            . " SET configuration_value = 'false',"
            . " configuration_description = 'Hidden by default — use Tools > Connect to Seekmodo for guided local settings.'"
            . " WHERE configuration_key = 'CONFIGURATION_GROUP_VISIBLE_{$groupId}'"
            . " AND configuration_value <> 'false'"
        );
    }

    /**
     * One-time rename of the legacy "Numinix Seekmodo" configuration_group
     * to "Seekmodo Search". A no-op on fresh installs and on installs
     * where the rename has already happened.
     */
    private function renameLegacyGroup(): void
    {
        global $db;
        $db->Execute(
            "UPDATE " . TABLE_CONFIGURATION_GROUP
            . " SET configuration_group_title = '" . zen_db_input(self::GROUP_TITLE) . "'"
            . " WHERE configuration_group_title = '" . zen_db_input(self::GROUP_TITLE_LEGACY) . "'"
        );
    }

    /**
     * Find or create the dedicated configuration_group row so all the
     * NUMINIX_SEEKMODO_* keys live under a single Admin -> Configuration
     * subsection labeled "Seekmodo Search" rather than getting scattered
     * into the generic Sessions or My Store groups.
     */
    private function ensureGroup(): int
    {
        global $db;
        $existing = $db->Execute(
            "SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
            . " WHERE configuration_group_title = '" . zen_db_input(self::GROUP_TITLE) . "' LIMIT 1"
        );
        if (!$existing->EOF) {
            return (int)$existing->fields['configuration_group_id'];
        }
        $sortOrderRow = $db->Execute(
            "SELECT MAX(sort_order) AS max_sort FROM " . TABLE_CONFIGURATION_GROUP
        );
        $newSort = (int)($sortOrderRow->fields['max_sort'] ?? 0) + 1;
        $db->Execute(
            "INSERT INTO " . TABLE_CONFIGURATION_GROUP . " (configuration_group_title, configuration_group_description, sort_order, visible)"
            . " VALUES ('" . zen_db_input(self::GROUP_TITLE) . "',"
            . " 'Local runtime settings for the Seekmodo Search connector. Use Tools > Connect to Seekmodo for guided configuration; this group is hidden from the Zen Cart admin by default.',"
            . " {$newSort}, 1)"
        );
        $newId = (int)$db->Insert_ID();
        $db->Execute(
            "INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, set_function, date_added)"
            . " VALUES ('Display configuration group {$newId}?', 'CONFIGURATION_GROUP_VISIBLE_{$newId}', 'false',"
            . " 'Hidden by default — use Tools > Connect to Seekmodo for guided local settings.', 6, 1,"
            . " 'zen_cfg_select_option(array(\\'true\\', \\'false\\'),', NOW())"
        );
        return $newId;
    }

    private function bridgeVersionDetails($oldVersion): void
    {
        if (
            !method_exists(parent::class, 'setVersionDetails')
            || (isset($this->pluginKey) && isset($this->version) && isset($this->pluginDir))
        ) {
            return;
        }

        $pluginDir = dirname(__DIR__);
        $this->setVersionDetails([
            'pluginKey' => basename(dirname($pluginDir)),
            'pluginDir' => $pluginDir,
            'version' => basename($pluginDir),
            'oldVersion' => (string) ($oldVersion ?? ''),
        ]);
    }

    /**
     * Mark this plugin folder as the active installed version in
     * plugin_control so catalog auto_loaders load the right tree.
     */
    private function ensurePluginControlActive(): void
    {
        if (!defined('TABLE_PLUGIN_CONTROL')) {
            return;
        }

        $version = basename(dirname(__DIR__));
        $this->dbConn->Execute(
            'UPDATE ' . TABLE_PLUGIN_CONTROL
            . " SET version = '" . $this->dbConn->prepare_input($version) . "', status = 1, infs = 1"
            . " WHERE unique_key = 'Seekmodo'"
        );

        if (defined('TABLE_PLUGIN_CONTROL_VERSIONS')) {
            $this->dbConn->Execute(
                'INSERT INTO ' . TABLE_PLUGIN_CONTROL_VERSIONS
                . " (unique_key, author, version, zc_versions, infs)"
                . " VALUES ('Seekmodo', 'Numinix', '" . $this->dbConn->prepare_input($version) . "', '[\"v210\", \"v211\", \"v221\", \"v222\", \"v223\"]', 1)"
                . ' ON DUPLICATE KEY UPDATE infs = 1'
            );
        }
    }

    /**
     * PHP 7.4-compatible replacement for Zen Cart 2.x's
     * ScriptedInstallHelpers::addConfigurationKey(). The core helper uses
     * PHP-8-only union types, so this plugin cannot declare a compatible
     * override while still parsing on PHP 7.4. A distinct method name
     * avoids the cross-version signature conflict entirely.
     *
     * @param array<string, mixed> $properties
     */
    private function addConfigurationKeyCompat(string $key_name, array $properties): int
    {
        if ($this->getConfigurationKeyDetailsCompat($key_name, true) !== false) {
            return 0;
        }

        $fields = [
            'configuration_title',
            'configuration_value',
            'configuration_description',
            'configuration_group_id',
            'sort_order',
            'use_function',
            'set_function',
            'val_function',
        ];

        $sql_data_array = [
            ['fieldName' => 'configuration_key', 'value' => $key_name, 'type' => 'string'],
        ];
        foreach ($fields as $field) {
            if (!isset($properties[$field])) {
                continue;
            }
            $type = in_array($field, ['configuration_group_id', 'sort_order'], true) ? 'integer' : 'string';
            $sql_data_array[] = ['fieldName' => $field, 'value' => $properties[$field], 'type' => $type];
        }
        $sql_data_array[] = ['fieldName' => 'date_added', 'value' => 'NOW()', 'type' => 'passthru'];

        $this->executeInstallerDbPerformCompat(TABLE_CONFIGURATION, $sql_data_array);

        return (int) $this->dbConn->insert_ID();
    }

    /**
     * @param list<string> $key_names
     */
    private function deleteConfigurationKeysCompat(array $key_names): int
    {
        if ($key_names === []) {
            return 0;
        }

        $keys_list = implode(
            "','",
            array_map(function ($val) {
                return $this->dbConn->prepare_input($val);
            }, $key_names)
        );
        $this->executeInstallerSelectQueryCompat(
            'DELETE FROM ' . TABLE_CONFIGURATION . " WHERE configuration_key IN ('" . $keys_list . "')"
        );

        return (int) $this->dbConn->affectedRows();
    }

    /**
     * @return array<string, mixed>|bool
     */
    private function getConfigurationKeyDetailsCompat(string $key_name, bool $only_check_existence = false)
    {
        $sql = 'SELECT * FROM ' . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $this->dbConn->prepare_input($key_name) . "'";
        $result = $this->executeInstallerSelectQueryCompat($sql, 1);
        if ($result === false || $result->EOF) {
            return false;
        }

        return $only_check_existence ? true : $result->fields;
    }

    /**
     * @param array<int, array<string, mixed>> $sql_data_array
     */
    private function executeInstallerDbPerformCompat(
        string $table,
        array $sql_data_array,
        string $performType = 'INSERT',
        string $whereCondition = '',
        bool $debug = false
    ): bool {
        $this->dbConn->dieOnErrors = false;
        $this->dbConn->perform($table, $sql_data_array, $performType, $whereCondition, $debug);
        if ($this->dbConn->error_number !== 0) {
            $this->errorContainer->addError(0, $this->dbConn->error_text, true, PLUGIN_INSTALL_SQL_FAILURE);
            return false;
        }
        $this->dbConn->dieOnErrors = true;

        return true;
    }

    /**
     * @return bool|\queryFactoryResult
     */
    private function executeInstallerSelectQueryCompat(string $sql, ?int $limit = null)
    {
        $this->dbConn->dieOnErrors = false;
        $result = $this->dbConn->Execute($sql, $limit);
        if ($this->dbConn->error_number !== 0) {
            $this->errorContainer->addError(0, $this->dbConn->error_text, true, PLUGIN_INSTALL_SQL_FAILURE);
            return false;
        }
        $this->dbConn->dieOnErrors = true;

        return $result;
    }
}
