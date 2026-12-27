<?php
/**
 * Storefront client (procedural boot file) for the Seekmodo MCP gateway.
 *
 * This file is the bridge between Zen Cart's procedural code paths
 * (class.search.php, ajax_search_log.php, transfer_products.php) and
 * the OOP SDK in includes/library/Numinix/Seekmodo/Client.php.
 *
 * Design contract:
 *   - Always degrade gracefully. Every helper here returns null on
 *     ANY failure; the caller's existing direct-Typesense / LIKE
 *     code stays as the last line of defence (§5.2 of the project
 *     plan).
 *   - Hot path is hard-capped at NUMINIX_SEEKMODO_SEARCH_TIMEOUT_MS
 *     (default 1500 ms). A timeout falls back to native for that
 *     request only; it does not set the 5-minute outage flag.
 *   - Circuit-breaker state is shared across php-fpm workers via
 *     APCu when the extension is loaded; otherwise per-process —
 *     the breaker's own contract bounds damage to one worker per
 *     window.
 *
 * Configuration (set by the plugin's ScriptedInstaller):
 *   NUMINIX_SEEKMODO_URL              base URL, e.g. https://mcp.seekmodo.com
 *   NUMINIX_SEEKMODO_TENANT_ID        per-store identifier
 *   NUMINIX_SEEKMODO_SHARED_SECRET    per-store HMAC key (64-hex)
 *   NUMINIX_SEEKMODO_MODE             off | shadow | enforce
 *   NUMINIX_SEEKMODO_SEARCH_TIMEOUT_MS optional, defaults to 1500
 *   NUMINIX_SEEKMODO_INDEX_TIMEOUT_MS  optional, defaults to 30000
 *   NUMINIX_SEEKMODO_TIMEOUT_MS       legacy fallback for the search timeout
 *   NUMINIX_SEEKMODO_INDEX_BATCH      optional, defaults to 500
 *   NUMINIX_SEEKMODO_DEBUG            optional, true|false
 *
 * Until the plugin's installer runs (or while MODE=off) every
 * helper returns null and the storefront keeps using its existing
 * direct-Typesense path.
 */

if (!function_exists('_numinix_seekmodo_cfg')) {
    /**
     * Resolve a NUMINIX_SEEKMODO_* constant, falling back to a default.
     * Trims so admin UI typos don't leak into HTTP headers.
     */
    function _numinix_seekmodo_cfg(string $key, string $default = ''): string
    {
        if (!defined($key)) {
            return $default;
        }
        $v = trim((string)constant($key));
        return $v !== '' ? $v : $default;
    }
}

if (!function_exists('numinix_seekmodo_mode')) {
    /**
     * Returns the raw configured mode value. One of:
     *   off | shadow | enforce | active
     *
     * `active` is the auto-managed mode (default for new installs);
     * the storefront should NOT branch on this directly — call
     * numinix_seekmodo_effective_mode() instead, which resolves
     * `active` through the AutoPromoter state machine and returns
     * one of `off|shadow|enforce`.
     *
     * v1.0.5 (W6b): when `NUMINIX_SEEKMODO_MODE` is empty / unset /
     * not one of the four known values, fall through to
     * `NUMINIX_SEEKMODO_DEFAULT_MODE` before defaulting to `'off'`.
     * This lets seekmodo.com manage a tenant-wide default that
     * survives a manual `MODE` row clear without flipping the
     * storefront to bypass mode.
     */
    function numinix_seekmodo_mode(): string
    {
        $valid = ['off', 'shadow', 'enforce', 'active'];
        $m = strtolower(_numinix_seekmodo_cfg('NUMINIX_SEEKMODO_MODE', ''));
        if (in_array($m, $valid, true)) {
            return $m;
        }
        $fallback = strtolower(_numinix_seekmodo_cfg('NUMINIX_SEEKMODO_DEFAULT_MODE', ''));
        if (in_array($fallback, $valid, true)) {
            return $fallback;
        }
        return 'off';
    }
}

if (!function_exists('_numinix_seekmodo_promoter')) {
    /**
     * Lazy-cached AutoPromoter so a single request answers
     * effective_mode() and observe() against the same FSM instance.
     */
    function _numinix_seekmodo_promoter(): \Numinix\Seekmodo\AutoPromoter
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        if (!class_exists('Numinix\\Seekmodo\\AutoPromoter')) {
            // SDK autoloader hasn't run yet; load directly. The path is
            // stable because the plugin manifest pins it.
            $base = __DIR__ . '/../library/Numinix/Seekmodo';
            require_once $base . '/PromotionStore.php';
            require_once $base . '/AutoPromoter.php';
        }
        $cached = new \Numinix\Seekmodo\AutoPromoter();
        return $cached;
    }
}

if (!function_exists('numinix_seekmodo_set_request_mode')) {
    /**
     * Force off|shadow|enforce for this request only. Beats the
     * AutoPromoter. Pass null to clear. Unknown values are ignored.
     */
    function numinix_seekmodo_set_request_mode(?string $mode): void
    {
        if ($mode === null || trim($mode) === '') {
            unset($GLOBALS['_numinix_seekmodo_request_mode']);
            return;
        }
        $mode = strtolower(trim($mode));
        if ($mode === 'off' || $mode === 'shadow' || $mode === 'enforce') {
            $GLOBALS['_numinix_seekmodo_request_mode'] = $mode;
        }
    }
}

if (!function_exists('numinix_seekmodo_effective_mode')) {
    /**
     * Resolve the runtime mode the storefront should obey. Identical
     * to numinix_seekmodo_mode() except `active` is collapsed via the
     * AutoPromoter's state machine into one of `off|shadow|enforce`.
     *
     * A request override from numinix_seekmodo_set_request_mode() wins
     * before the AutoPromoter runs.
     */
    function numinix_seekmodo_effective_mode(): string
    {
        $override = $GLOBALS['_numinix_seekmodo_request_mode'] ?? null;
        if (is_string($override)) {
            $override = strtolower(trim($override));
            if ($override === 'off' || $override === 'shadow' || $override === 'enforce') {
                return $override;
            }
        }
        $configured = numinix_seekmodo_mode();
        try {
            return _numinix_seekmodo_promoter()->resolveMode($configured);
        } catch (\Throwable $e) {
            // FSM bug must never break the storefront. Fall through to
            // the literal mode, which collapses `active` to off.
            if ($configured === 'shadow' || $configured === 'enforce') {
                return $configured;
            }
            return 'off';
        }
    }
}

if (!function_exists('numinix_seekmodo_observe')) {
    /**
     * Record one gateway outcome so the AutoPromoter can decide whether
     * to promote, demote, or stay put. Always safe to call; never
     * throws.
     */
    function numinix_seekmodo_observe(bool $ok): void
    {
        try {
            _numinix_seekmodo_promoter()->observe($ok);
        } catch (\Throwable $e) {
            // best-effort
        }
    }
}

if (!function_exists('numinix_seekmodo_promotion_snapshot')) {
    /**
     * Read-only snapshot of the FSM state — used by the admin "Status"
     * page and by tools/verify_redline_seekmodo.py to expose a
     * canonical "what is the connector doing right now" view.
     *
     * @return array<string,mixed>
     */
    function numinix_seekmodo_promotion_snapshot(): array
    {
        try {
            return _numinix_seekmodo_promoter()->snapshot();
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
}

if (!function_exists('numinix_seekmodo_enabled')) {
    /**
     * Active when the *effective* mode is not 'off' AND all three
     * credentials are populated. Resolves `active` through the
     * AutoPromoter, so a half-bootstrapped store still returns true
     * (it'll just behave as shadow internally until promotion lands).
     */
    function numinix_seekmodo_enabled(): bool
    {
        if (numinix_seekmodo_effective_mode() === 'off') {
            return false;
        }
        // Sprint 12 — tenant domain lock as a global gate. Each
        // hot-path entry (run_search / run_typeahead / mirror_click /
        // run_bulk_upsert) already checks this directly so the
        // breaker / FSM never sees lockout traffic; this is the
        // safety net for any future caller that forgets.
        if (
            function_exists('numinix_seekmodo_is_locked_out')
            && numinix_seekmodo_is_locked_out()
        ) {
            return false;
        }
        $url = _numinix_seekmodo_cfg('NUMINIX_SEEKMODO_URL');
        $tenant = _numinix_seekmodo_cfg('NUMINIX_SEEKMODO_TENANT_ID');
        $secret = _numinix_seekmodo_cfg('NUMINIX_SEEKMODO_SHARED_SECRET');
        if ($url === '' || $tenant === '' || $secret === '') {
            return false;
        }
        if (!function_exists('curl_init')) {
            return false;
        }
        return true;
    }
}

if (!function_exists('_numinix_seekmodo_client')) {
    /**
     * Lazy-cached SDK Client built from the NUMINIX_SEEKMODO_*
     * constants. Returns null when not enabled — callers MUST treat
     * null as "fall back to native path".
     */
    function _numinix_seekmodo_client(): ?\Numinix\Seekmodo\Client
    {
        static $cached = false;
        static $client = null;
        if ($cached) {
            return $client;
        }
        $cached = true;
        if (!numinix_seekmodo_enabled()) {
            return $client;
        }
        if (!class_exists('Numinix\\Seekmodo\\Client')) {
            return $client;
        }
        $client = \Numinix\Seekmodo\Client::fromConfiguration();
        return $client;
    }
}

if (!function_exists('numinix_seekmodo_client')) {
    /**
     * v1.0.22 (SM-606 fixup): public accessor for the lazy-cached SDK
     * Client.
     *
     * External code paths reference this by name (via
     * `function_exists('numinix_seekmodo_client')` gates) and expect
     * an object with a `callTool($name, $args)` method on success or
     * null on disabled/circuit-open/unpaired:
     *
     *   - NuminixSeekmodoSuggestObserver::browserToken() inlines a
     *     fresh `tenants/token` mint into the `<meta name="seekmodo:token">`
     *     tag so the bundle skips a refresh round-trip on first
     *     render.
     *   - The catalog-root `numinix_seekmodo_suggest.php` shim mints
     *     the same token when the `<seekmodo-suggest>` bundle hits
     *     the refresh URL after the inline token expires.
     *   - The `numinix_seekmodo_recommend.php` shim hits the gateway
     *     for `recommend.{algorithm}` calls.
     *   - The `numinix_seekmodo_forget_me.php` shim wires the GDPR/
     *     CCPA shopper-data deletion request through the gateway.
     *
     * Internal callers in this file keep using
     * `_numinix_seekmodo_client()` directly because they're inside
     * the same compilation unit and the underscore prefix is the
     * historic convention. The wrapper is intentionally an alias —
     * keeping a single backing instance means the AutoPromoter /
     * circuit-breaker state is shared across all call sites.
     *
     * Why the typo (no public function in v1.0.21): SM-606 added the
     * external touchpoints (observer browserToken() + the four
     * catalog-root shims) but referenced a planned-but-never-written
     * public name. The function-exists guard in the call sites
     * meant the storefront never errored out — it just silently
     * served `<meta name="seekmodo:token" content="">` (no inline
     * token) and `{"error":"unpaired"}` from the shim, so shoppers
     * fell back to the legacy search UX on every storefront and the
     * new `<seekmodo-suggest>` web component never reached the
     * gateway.
     */
    function numinix_seekmodo_client(): ?\Numinix\Seekmodo\Client
    {
        return _numinix_seekmodo_client();
    }
}

if (!function_exists('numinix_seekmodo_search')) {
    /**
     * POST /v1/search — returns the decoded gateway response on
     * success, null on any failure (auth / transport / circuit-open
     * / non-2xx). The caller (typically class.search.php's
     * numinix_elastic_search_results()) MUST fall back to direct
     * Typesense or LIKE on null.
     *
     * Contract: only called when MODE != off. Mode-aware behavior
     * (shadow vs enforce) lives in the caller — here we just route
     * the request.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    function numinix_seekmodo_search(array $params): ?array
    {
        $client = _numinix_seekmodo_client();
        if ($client === null) {
            return null;
        }
        return $client->search($params);
    }
}

if (!function_exists('numinix_seekmodo_suggest')) {
    /**
     * POST /v1/suggest — Sprint 3 PR 6 typeahead opt-in.
     *
     * Thin wrapper over {@see Client::suggest()}. Returns the decoded
     * gateway response on success, null on any failure (auth /
     * transport / circuit-open / non-2xx). The caller (typically
     * {@see numinix_seekmodo_run_typeahead()}) MUST fall back to
     * the storefront's existing typeahead path (direct Typesense /
     * native LIKE) on null — typeahead UX never breaks because the
     * gateway is unreachable.
     *
     * Contract: only called when MODE != off. Mode-aware behavior
     * (shadow returns null after recording the impression, enforce
     * returns the items) lives in `numinix_seekmodo_run_typeahead`.
     *
     * @param array<string,mixed> $params {q, limit, session_id, ua, ip, ...}
     * @return array<string,mixed>|null
     */
    function numinix_seekmodo_suggest(array $params): ?array
    {
        $client = _numinix_seekmodo_client();
        if ($client === null) {
            return null;
        }
        return $client->suggest($params);
    }
}

if (!function_exists('numinix_seekmodo_recommend')) {
    /**
     * POST /v1/recommend.{algorithm} — Sprint 4 PR 6 recommendations.
     *
     * Thin wrapper over {@see Client::recommend()}. Returns the
     * decoded gateway envelope on success, null on any failure
     * (disabled / locked-out / auth / transport / circuit-open /
     * non-2xx / 402 feature-not-in-plan).
     *
     * The caller (typically the AJAX endpoint backing a
     * `<div data-seekmodo-placement="...">` placeholder) MUST treat
     * null as "render nothing in this placement". The connector
     * never substitutes a fallback recommendation set — when the
     * gateway can't serve the call, the placement renders empty so
     * the storefront's static layout doesn't shift.
     *
     * Contract: only called when MODE != off. Domain-lock-out is
     * already enforced inside {@see Client::call()} so this helper
     * doesn't double-check.
     *
     * @param string $algorithm One of 'related' | 'also_bought' |
     *                          'also_viewed' | 'trending' |
     *                          'bundle.suggest'.
     * @param array<string,mixed> $params Tool-specific params.
     * @return array<string,mixed>|null
     */
    function numinix_seekmodo_recommend(string $algorithm, array $params): ?array
    {
        if (function_exists('numinix_seekmodo_is_locked_out')
            && numinix_seekmodo_is_locked_out()) {
            return null;
        }
        $client = _numinix_seekmodo_client();
        if ($client === null) {
            return null;
        }
        return $client->recommend($algorithm, $params);
    }
}

if (!function_exists('numinix_seekmodo_tool')) {
    /**
     * POST /v1/{tool} with the connector HMAC.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    function numinix_seekmodo_tool(string $name, array $body, ?int $timeoutMs = null): ?array
    {
        if (function_exists('numinix_seekmodo_is_locked_out')
            && numinix_seekmodo_is_locked_out()) {
            return null;
        }
        $client = _numinix_seekmodo_client();
        if ($client === null || !method_exists($client, 'tool')) {
            return null;
        }
        return $client->tool($name, $body, $timeoutMs);
    }
}

if (!function_exists('numinix_seekmodo_index_chunked')) {
    /**
     * Push a batch of documents through /v1/index, chunking at
     * NUMINIX_SEEKMODO_INDEX_BATCH (default 500) so we stay under
     * the gateway's 1000-doc cap.
     *
     * Returns an aggregate result:
     *   ['ok' => bool, 'chunks' => int, 'sent' => int, 'failed' => int,
     *    'errors' => string[]]
     *
     * 'ok' is true ONLY when every chunk succeeded. The caller (cron
     * indexer) treats false as "fall back to direct Typesense
     * documents/import" — we never half-index without telling them.
     *
     * @param array<int,array<string,mixed>> $documents
     * @return array{ok:bool,chunks:int,sent:int,failed:int,errors:array<int,string>}
     */
    function numinix_seekmodo_index_chunked(array $documents): array
    {
        $result = ['ok' => false, 'chunks' => 0, 'sent' => 0, 'failed' => 0, 'errors' => []];
        $client = _numinix_seekmodo_client();
        if ($client === null) {
            $result['errors'][] = 'seekmodo_disabled';
            return $result;
        }
        $batchSize = (int)_numinix_seekmodo_cfg('NUMINIX_SEEKMODO_INDEX_BATCH', '500');
        if ($batchSize < 50 || $batchSize > 1000) {
            $batchSize = 500;
        }
        $total = count($documents);
        if ($total === 0) {
            $result['ok'] = true;
            return $result;
        }
        // SM-283 — every upload passes here, so no path can drop a
        // product's vehicles.
        if (function_exists('numinix_seekmodo_fitment_stamp')) {
            $documents = numinix_seekmodo_fitment_stamp($documents);
        }
        $allOk = true;
        for ($offset = 0; $offset < $total; $offset += $batchSize) {
            $chunk = array_slice($documents, $offset, $batchSize);
            $resp = $client->index($chunk);
            $result['chunks']++;
            if ($resp === null) {
                $allOk = false;
                $result['failed'] += count($chunk);
                $result['errors'][] = 'chunk_' . $result['chunks'] . '_failed';
                // Don't bail on first failure — we want to know how
                // many chunks the gateway can handle so the cron's
                // exit-code summary is accurate. The breaker will
                // open after 5 in-window failures and the rest of
                // the loop will fast-skip.
                continue;
            }
            $upserted = isset($resp['upserted']) ? max(0, (int)$resp['upserted']) : count($chunk);
            $failed = isset($resp['failed']) ? max(0, (int)$resp['failed']) : 0;
            $skipped = isset($resp['skipped_disabled']) ? max(0, (int)$resp['skipped_disabled']) : 0;
            // Disabled docs skipped/evicted by the gateway are handled no-ops, not failures.
            $accounted = $upserted + $failed + $skipped;
            $result['sent'] += $upserted + $skipped;
            if ($failed > 0 || $accounted < count($chunk)) {
                $allOk = false;
                $missing = max(0, count($chunk) - $accounted);
                $result['failed'] += $failed + $missing;
                $result['errors'][] = 'chunk_' . $result['chunks'] . '_partial_failed';
                if (!empty($resp['errors']) && is_array($resp['errors'])) {
                    foreach (array_slice($resp['errors'], 0, 3) as $err) {
                        $result['errors'][] = is_scalar($err)
                            ? (string)$err
                            : substr(json_encode($err, JSON_UNESCAPED_SLASHES), 0, 200);
                    }
                }
            }
        }
        $result['ok'] = $allOk && $result['failed'] === 0;
        return $result;
    }
}

if (!function_exists('numinix_seekmodo_event')) {
    /**
     * POST /v1/events. Used by ajax_search_log.php to mirror click
     * beacons to seek-db01. The caller is expected to keep writing
     * its existing local row (numinix_search_log) too — we treat
     * the gateway as a secondary sink during shadow mode and the
     * primary aggregator after enforce.
     *
     * Returns the decoded response or null on failure. Callers MUST
     * NOT block on this — the beacon is fire-and-forget UX.
     *
     * @param array<string,mixed> $event
     * @return array<string,mixed>|null
     */
    function numinix_seekmodo_event(array $event): ?array
    {
        $client = _numinix_seekmodo_client();
        if ($client === null) {
            return null;
        }
        return $client->events($event);
    }
}

if (!function_exists('numinix_seekmodo_subscription_state')) {
    /**
     * Read the cached subscription state (active|cancelled|unknown).
     * Set by the SDK on every gateway round-trip — `cancelled` means
     * the gateway recently returned 403 tenant_paused, so the admin
     * UI should render an "Account paused" notice.
     */
    function numinix_seekmodo_subscription_state(): string
    {
        if (!class_exists('Numinix\\Seekmodo\\Client')) {
            return 'unknown';
        }
        return \Numinix\Seekmodo\Client::readSubscriptionState();
    }
}

if (!function_exists('numinix_seekmodo_circuit_open')) {
    /**
     * Lets the storefront skip even constructing a search request
     * payload when the breaker is already open. Cheap shortcut to
     * the SDK's own state check.
     */
    function numinix_seekmodo_circuit_open(): bool
    {
        $client = _numinix_seekmodo_client();
        if ($client === null) {
            return false;
        }
        return $client->isCircuitOpen();
    }
}

if (!function_exists('numinix_seekmodo_ui_config')) {
    /**
     * Read the saved Concept 4 Admin UI configuration JSON
     * (`NUMINIX_SEEKMODO_UI_CONFIG`) with per-request static caching.
     *
     * @param string|null $section Optional top-level section key
     *                             (settings|serp|typeahead|recommendations|chat|fitment).
     * @return array<string, mixed>
     */
    function numinix_seekmodo_ui_config(?string $section = null): array
    {
        static $cached = null;
        if ($cached === null) {
            $raw = defined('NUMINIX_SEEKMODO_UI_CONFIG') ? (string) NUMINIX_SEEKMODO_UI_CONFIG : '';
            $decoded = $raw !== '' ? json_decode($raw, true) : null;
            $cached = is_array($decoded) ? $decoded : [];
        }
        if ($section !== null) {
            return isset($cached[$section]) && is_array($cached[$section]) ? $cached[$section] : [];
        }
        return $cached;
    }
}

