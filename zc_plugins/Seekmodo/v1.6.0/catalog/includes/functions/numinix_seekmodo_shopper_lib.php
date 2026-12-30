<?php

if (!function_exists('numinix_seekmodo_input_scalar')) {
    require_once __DIR__ . '/numinix_seekmodo_log_lib.php';
}

/**
 * Per-shopper personalization helpers — Sprint 5 PR 6
 * (search-features-plan).
 *
 * Resolves and forwards three things to the gateway on every search /
 * recommend / event call so the gateway-side ShopperContextResolver
 * can decide whether to apply the tenant's personalized LTR model:
 *
 *   - `customer_id` as a tenant-bound HMAC pseudonym when the shopper
 *     is logged in. The storefront's sequential customers_id never
 *     leaves the store in ordinary telemetry.
 *   - `shopper_pid`: the value of the first-party `sm_pid` cookie
 *     (random 22-char URL-safe id, 1-year TTL). Durable anonymous
 *     identity; survives the session cookie expiring. Gated behind
 *     NUMINIX_SEEKMODO_PERSONALIZATION_COOKIE_ENABLED (default false)
 *     so EU storefronts can wire it behind their cookie-consent
 *     flow before enabling.
 *   - `do_not_personalize`: true when the shopper's request carried
 *     a `Do-Not-Personalize: 1` HTTP header. Short-circuits BOTH
 *     reads and writes on the gateway side so an opted-out shopper
 *     never trains the personalized model and never sees a
 *     personalized result.
 *
 * The session_id fallback (Zen Cart's PHP session id) is the
 * ephemeral floor and is already plumbed by
 * `_numinix_seekmodo_session_id()` in the search lib, so we don't
 * duplicate it here — the gateway reads `session_id` from the
 * payload independently.
 *
 * No new metering. Personalization piggybacks on the parent search /
 * recommend call's existing `Counter::incrementBilled()` per §6.5
 * of SEARCH_FEATURES_PLAN.md.
 *
 * Privacy posture:
 *   - The cookie value is a random opaque token — never derived from
 *     PII. The gateway only sees the token, never the customer's
 *     email / name / address.
 *   - A Do-Not-Personalize header skips even creating the cookie.
 *   - The `seekmodo_forget_me` deeplink (see Pairing\ForgetMe.php)
 *     clears the cookie locally and asks the gateway to erase every
 *     row for that shopper.
 */

if (!defined('NUMINIX_SEEKMODO_PID_COOKIE_NAME')) {
    /**
     * First-party long-lived cookie carrying the anonymous shopper
     * id. Plain `sm_pid` (no `numinix_` prefix) so a privacy-tool
     * sweep that looks for "sm" / Seekmodo cookies catches it.
     */
    define('NUMINIX_SEEKMODO_PID_COOKIE_NAME', 'sm_pid');
}

if (!defined('NUMINIX_SEEKMODO_PID_COOKIE_TTL_S')) {
    // 1 year. Long enough to amortize the per-shopper training
    // signal across return visits, short enough that an inactive
    // shopper's identity ages out organically.
    define('NUMINIX_SEEKMODO_PID_COOKIE_TTL_S', 60 * 60 * 24 * 365);
}

if (!function_exists('numinix_seekmodo_personalization_cookie_enabled')) {
    /**
     * Master switch for the sm_pid cookie. Default OFF so EU
     * storefronts that need cookie-consent wiring can opt in only
     * after their consent flow signals OK. Operators flip it on by
     * defining NUMINIX_SEEKMODO_PERSONALIZATION_COOKIE_ENABLED=true
     * in an init include (or, easier, by toggling it from the
     * admin.seekmodo.com → Personalization panel during onboarding,
     * then keeps that choice as a merchant-local constant on the store).
     *
     * When this returns false the cookie is never read, set, or
     * forwarded — shopper_pid stays unset on every payload, and
     * the gateway falls back to the session_id-only identity path.
     */
    function numinix_seekmodo_personalization_cookie_enabled(): bool
    {
        if (defined('NUMINIX_SEEKMODO_PERSONALIZATION_COOKIE_ENABLED')) {
            $v = NUMINIX_SEEKMODO_PERSONALIZATION_COOKIE_ENABLED;
            if (is_bool($v)) {
                return $v;
            }
            if (is_string($v)) {
                return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
            }
            return (bool) $v;
        }
        return false;
    }
}

if (!function_exists('numinix_seekmodo_do_not_personalize')) {
    /**
     * True when the inbound storefront request carried a
     * `Do-Not-Personalize: 1` HTTP header. We mirror the value
     * verbatim to the gateway in `shopper_context.do_not_personalize`
     * so the resolver there can short-circuit personalization at
     * the read AND write paths.
     *
     * The header check tolerates the usual case variations PHP
     * exposes (`HTTP_DO_NOT_PERSONALIZE`). Anything truthy other
     * than the literal string `0` / `false` / empty counts as opted
     * out — same defensive posture as DNT.
     */
    function numinix_seekmodo_do_not_personalize(): bool
    {
        $raw = $_SERVER['HTTP_DO_NOT_PERSONALIZE'] ?? null;
        if ($raw === null || $raw === '') {
            return false;
        }
        $v = strtolower(trim((string) $raw));
        if (in_array($v, ['0', 'false', 'off', 'no'], true)) {
            return false;
        }
        return true;
    }
}

if (!function_exists('numinix_seekmodo_current_customer_id')) {
    /**
     * Zen Cart logged-in customer id, or null when the shopper is
     * anonymous. Reads `$_SESSION['customer_id']` defensively — the
     * storefront might be running outside a Zen Cart session (CLI
     * cron, init phase) and we never assume the key is set.
     *
     * Returns an int when present and > 0; null otherwise. The
     * gateway treats an empty / zero value as "no logged-in id"
     * regardless, but returning null here keeps the payload tidy.
     */
    function numinix_seekmodo_current_customer_id(): ?int
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        if (!isset($_SESSION['customer_id'])) {
            return null;
        }
        // A guest checkout is not a signed-in account.
        if (!empty($_SESSION['COWOA'])
            || (function_exists('zen_in_guest_checkout') && zen_in_guest_checkout())
        ) {
            return null;
        }
        $cid = (int) $_SESSION['customer_id'];
        return $cid > 0 ? $cid : null;
    }
}

if (!function_exists('numinix_seekmodo_resolve_pid')) {
    /**
     * Read the inbound `sm_pid` cookie, or mint a new one on the
     * first visit + set the Set-Cookie response header.
     *
     * Mint policy:
     *   - Cookie disabled (master switch off) → return null. We
     *     never write the Set-Cookie header in this case.
     *   - DNP header present → return null and DELETE any existing
     *     cookie via a past-dated Set-Cookie (defensive — an
     *     existing cookie set before the user opted out should be
     *     cleared).
     *   - Already set with a valid-looking value → return as-is.
     *   - Otherwise → mint a new 22-char URL-safe random token,
     *     set the cookie on the response with SameSite=Lax and the
     *     storefront's effective scheme (Secure when HTTPS).
     *
     * The token is random — never derived from PII or any session
     * value the shopper can predict. URL-safe characters only so
     * downstream URL-builders can carry it without re-encoding.
     */
    function numinix_seekmodo_resolve_pid(): ?string
    {
        if (!numinix_seekmodo_personalization_cookie_enabled()) {
            return null;
        }
        // Speculative prefetch must not Set-Cookie (CF Cf-Speculation-Refused).
        // Check before DNP clear / mint so we never emit a cookie header.
        if (function_exists('numinix_seekmodo_is_http_prefetch_request')
            && numinix_seekmodo_is_http_prefetch_request()) {
            return null;
        }
        if (numinix_seekmodo_do_not_personalize()) {
            _numinix_seekmodo_pid_clear_cookie();
            return null;
        }
        $name = NUMINIX_SEEKMODO_PID_COOKIE_NAME;
        $existing = (string) numinix_seekmodo_input_scalar($_COOKIE, $name, '');
        if ($existing !== '' && _numinix_seekmodo_pid_is_valid($existing)) {
            return $existing;
        }
        $pid = _numinix_seekmodo_pid_mint();
        _numinix_seekmodo_pid_set_cookie($pid);
        // Surface the freshly-minted value for the rest of the
        // request without waiting for a round-trip from the
        // browser (the response cookie won't be visible in
        // $_COOKIE until the next request).
        $_COOKIE[$name] = $pid;
        return $pid;
    }
}

if (!function_exists('numinix_seekmodo_clear_pid')) {
    /**
     * Forget-me path: clear the sm_pid cookie on the response and
     * drop the in-request copy. The gateway-side erasure
     * (`tenant.shopper.forget`) is fired separately by the
     * deeplink handler (Pairing\ForgetMe.php) — this helper only
     * handles the cookie side.
     *
     * Idempotent — safe to call multiple times per request.
     */
    function numinix_seekmodo_clear_pid(): void
    {
        _numinix_seekmodo_pid_clear_cookie();
        $name = NUMINIX_SEEKMODO_PID_COOKIE_NAME;
        if (isset($_COOKIE[$name])) {
            unset($_COOKIE[$name]);
        }
    }
}

if (!function_exists('numinix_seekmodo_session_token')) {
    /**
     * Pseudonymise a storefront session identifier before it leaves the
     * store. The gateway only needs a stable opaque correlation key; it
     * must never receive a raw PHP session id that could be replayed
     * against the storefront if telemetry were exposed.
     *
     * The HMAC is tenant-bound when pairing credentials exist and stable
     * for the lifetime of the session, so search/click/purchase linkage is
     * preserved without storing the raw session token in Seekmodo
     * telemetry. Already-pseudonymised values pass through unchanged.
     */
    function numinix_seekmodo_session_token(string $rawSessionId): string
    {
        $raw = trim(substr($rawSessionId, 0, 64));
        if ($raw === '') {
            return '';
        }
        if (strpos($raw, 'h_') === 0 || preg_match('/^zcs_[a-f0-9]{32}$/', $raw) === 1) {
            return $raw;
        }
        $tenant = defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) NUMINIX_SEEKMODO_TENANT_ID) : '';
        $secret = defined('NUMINIX_SEEKMODO_SHARED_SECRET') ? trim((string) NUMINIX_SEEKMODO_SHARED_SECRET) : '';
        $input = 'zen-cart-session|' . $tenant . '|' . $raw;
        $digest = $secret !== ''
            ? hash_hmac('sha256', $input, $secret)
            : hash('sha256', $input);
        return 'zcs_' . substr($digest, 0, 32);
    }
}

if (!function_exists('numinix_seekmodo_customer_token')) {
    /**
     * Pseudonymise a Zen Cart customer id before it leaves the store.
     * The gateway needs a stable shopper correlation key, not the
     * storefront's sequential customers_id. The HMAC is tenant-bound,
     * cannot be reversed into the raw id without the store secret, and
     * does not correlate across Seekmodo tenants.
     */
    function numinix_seekmodo_customer_token(int $customerId): string
    {
        if ($customerId <= 0) {
            return '';
        }
        $tenant = defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) NUMINIX_SEEKMODO_TENANT_ID) : '';
        $secret = defined('NUMINIX_SEEKMODO_SHARED_SECRET') ? trim((string) NUMINIX_SEEKMODO_SHARED_SECRET) : '';
        $input = 'zen-cart-customer|' . $tenant . '|' . $customerId;
        $digest = $secret !== ''
            ? hash_hmac('sha256', $input, $secret)
            : hash('sha256', $input);
        return 'zcc_' . substr($digest, 0, 32);
    }
}

if (!function_exists('numinix_seekmodo_restock_customer_key')) {
    /**
     * Pseudonymise a customer id for restock demand history. The gateway
     * accepts exactly one opaque 64-character hex key; the shorter zcc_
     * telemetry token is a different surface and is rejected there.
     */
    function numinix_seekmodo_restock_customer_key(int $customerId): string
    {
        if ($customerId <= 0) {
            return '';
        }
        $tenant = defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) NUMINIX_SEEKMODO_TENANT_ID) : '';
        $secret = defined('NUMINIX_SEEKMODO_SHARED_SECRET') ? trim((string) NUMINIX_SEEKMODO_SHARED_SECRET) : '';
        $input = 'zen-cart-restock-customer|' . $tenant . '|' . $customerId;
        return $secret !== ''
            ? hash_hmac('sha256', $input, $secret)
            : hash('sha256', $input);
    }
}

if (!function_exists('numinix_seekmodo_order_token')) {
    /**
     * Pseudonymise a Zen Cart order id in conversion telemetry. Order
     * ids are sequential store internals; the gateway only needs a
     * stable opaque key for dedupe and revenue attribution.
     */
    function numinix_seekmodo_order_token(int $orderId): string
    {
        if ($orderId <= 0) {
            return '';
        }
        $tenant = defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) NUMINIX_SEEKMODO_TENANT_ID) : '';
        $secret = defined('NUMINIX_SEEKMODO_SHARED_SECRET') ? trim((string) NUMINIX_SEEKMODO_SHARED_SECRET) : '';
        $input = 'zen-cart-order|' . $tenant . '|' . $orderId;
        $digest = $secret !== ''
            ? hash_hmac('sha256', $input, $secret)
            : hash('sha256', $input);
        return 'zco_' . substr($digest, 0, 32);
    }
}


if (!function_exists('_numinix_seekmodo_client_ip_raw')) {
    /**
     * Resolve the originating shopper IP for local privacy processing.
     * The raw value must never be placed in a gateway payload; use
     * numinix_seekmodo_privacy_ip_token() for anything that leaves the
     * store.
     */
    function _numinix_seekmodo_client_ip_raw(): string
    {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
            if (empty($_SERVER[$k])) {
                continue;
            }
            $v = (string) $_SERVER[$k];
            if (strpos($v, ',') !== false) {
                $v = trim(explode(',', $v, 2)[0]);
            }
            if ($v !== '') {
                return substr($v, 0, 64);
            }
        }
        return '';
    }
}

if (!function_exists('numinix_seekmodo_privacy_ip_token')) {
    /**
     * Pseudonymise the shopper IP before it leaves the store. The token
     * is tenant-bound and rotates at UTC midnight, so the gateway can
     * correlate short-window abuse/rate-limit signals without receiving
     * the shopper's network address or a long-lived cross-day identifier.
     */
    function numinix_seekmodo_privacy_ip_token(?string $rawIp = null): string
    {
        $raw = $rawIp !== null ? trim(substr($rawIp, 0, 64)) : _numinix_seekmodo_client_ip_raw();
        if ($raw === '') {
            return '';
        }
        if (strpos($raw, 'iph_') === 0) {
            return $raw;
        }
        $tenant = defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) NUMINIX_SEEKMODO_TENANT_ID) : '';
        $secret = defined('NUMINIX_SEEKMODO_SHARED_SECRET') ? trim((string) NUMINIX_SEEKMODO_SHARED_SECRET) : '';
        $input = 'zen-cart-ip|' . $tenant . '|' . gmdate('Ymd') . '|' . $raw;
        $digest = $secret !== ''
            ? hash_hmac('sha256', $input, $secret)
            : hash('sha256', $input);
        return 'iph_' . substr($digest, 0, 24);
    }
}

if (!function_exists('numinix_seekmodo_privacy_user_agent')) {
    /**
     * Reduce a browser User-Agent to a small controlled vocabulary before
     * it leaves the store. Known crawler/automation tokens are preserved
     * only as their generic class so gateway bot filtering still works;
     * ordinary shopper browsers all collapse to "browser" rather than a
     * versioned fingerprint.
     */
    function numinix_seekmodo_privacy_user_agent(?string $ua): string
    {
        $ua = trim((string) $ua);
        if ($ua === '') {
            return '';
        }
        $map = [
            'meta-externalagent' => 'meta-externalagent',
            'adsbot-google' => 'adsbot-google',
            'googlebot' => 'googlebot',
            'googleother' => 'googleother',
            'bingbot' => 'bingbot',
            'yandeximages' => 'yandeximages',
            'yandexbot' => 'yandexbot',
            'duckduckbot' => 'duckduckbot',
            'baiduspider' => 'baiduspider',
            'petalbot' => 'petalbot',
            'applebot' => 'applebot',
            'ahrefsbot' => 'ahrefsbot',
            'semrushbot' => 'semrushbot',
            'mj12bot' => 'mj12bot',
            'dotbot' => 'dotbot',
            'facebookexternalhit' => 'facebookexternalhit',
            'facebookcatalog' => 'facebookcatalog',
            'gptbot' => 'gptbot',
            'oai-searchbot' => 'oai-searchbot',
            'chatgpt-user' => 'chatgpt-user',
            'claudebot' => 'claudebot',
            'perplexitybot' => 'perplexitybot',
            'bytespider' => 'bytespider',
            'ccbot' => 'ccbot',
            'headlesschrome' => 'headlesschrome',
            'phantomjs' => 'phantomjs',
            'selenium' => 'selenium',
            'puppeteer' => 'puppeteer',
            'playwright' => 'playwright',
            'cypress' => 'cypress',
            'python-requests' => 'python-requests',
            'python-urllib' => 'python-urllib',
            'curl/' => 'curl/',
            'wget/' => 'wget/',
            'go-http-client' => 'go-http-client',
            'okhttp' => 'okhttp',
            'postmanruntime' => 'postmanruntime',
            'wp-cli' => 'wp-cli',
            'powershell' => 'powershell',
            'screaming frog' => 'screaming frog',
            'chrome-lighthouse' => 'chrome-lighthouse',
            'uptimerobot' => 'uptimerobot',
            'crawler' => 'crawler',
            'spider' => 'spider',
            'bot' => 'bot',
        ];
        $lower = strtolower($ua);
        foreach ($map as $needle => $token) {
            if (strpos($lower, $needle) !== false) {
                return substr($token, 0, 64);
            }
        }

        // Truncated browser shells are automation more often than real
        // shoppers. Classify them into a token the gateway's crawler
        // fallback recognises without copying the shell string itself.
        if (strlen($ua) <= 120
            && stripos($ua, 'Mozilla/5.0') === 0
            && stripos($ua, 'AppleWebKit/') !== false
            && preg_match('/\b(Chrome|CriOS|Firefox|FxiOS|Safari\/|Edg(?:e|A|iOS)?|OPR|Opera|SamsungBrowser|Brave)\b/i', $ua) !== 1
        ) {
            return 'headlesschrome';
        }

        return 'browser';
    }
}

if (!function_exists('numinix_seekmodo_privacy_referer')) {
    /**
     * Strip query strings, fragments, credentials, and malformed input
     * from a referer before it leaves the store. Scheme/host/path are
     * enough for aggregate context; query parameters can carry search
     * terms, account tokens, or other shopper-specific state.
     */
    function numinix_seekmodo_privacy_referer(?string $referer): string
    {
        $referer = trim((string) $referer);
        if ($referer === '' || strlen($referer) > 2048) {
            return '';
        }
        $parts = @parse_url($referer);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        $host = strtolower((string) $parts['host']);
        if ($host === '' || strpos($host, ' ') !== false) {
            return '';
        }
        $out = $scheme . '://' . $host;
        if (isset($parts['port']) && is_numeric($parts['port'])) {
            $port = (int) $parts['port'];
            if (($scheme === 'https' && $port !== 443) || ($scheme === 'http' && $port !== 80)) {
                $out .= ':' . $port;
            }
        }
        if (isset($parts['path']) && is_string($parts['path']) && $parts['path'] !== '') {
            $out .= $parts['path'];
        }
        return substr($out, 0, 255);
    }
}

if (!function_exists('numinix_seekmodo_forget_identity_candidates')) {
    /**
     * Build the exact fully-prefixed shopper ids the gateway's
     * ShopperContextResolver stores for the current browser. This is the
     * forget-me contract: sending a raw customer id, cookie, or PHP
     * session id would match nothing and silently skip erasure.
     *
     * All identities linked to the browser are returned, not only the
     * highest-priority one. A logged-in shopper can have anonymous
     * cookie/session rows from before login, and a self-service erasure
     * must cover those too.
     *
     * @return array<int,array{shopper_id:string,source:string}>
     */
    function numinix_seekmodo_forget_identity_candidates(): array
    {
        $identities = [];

        $cid = function_exists('numinix_seekmodo_current_customer_id')
            ? numinix_seekmodo_current_customer_id()
            : null;
        if ($cid !== null && $cid > 0) {
            $customerToken = function_exists('numinix_seekmodo_customer_token')
                ? numinix_seekmodo_customer_token($cid)
                : '';
            if ($customerToken !== '') {
                $identities[] = ['shopper_id' => 'cust-' . $customerToken, 'source' => 'identified'];
            }
            // Pre-v1.3.115 connectors sent raw customer ids in telemetry.
            // Include that legacy resolver id only in this explicit
            // shopper-initiated erasure request so old rows are not left
            // behind. It is never used in ordinary search/click telemetry.
            $identities[] = ['shopper_id' => 'cust-' . $cid, 'source' => 'identified_legacy'];
        }

        $cookieName = defined('NUMINIX_SEEKMODO_PID_COOKIE_NAME')
            ? (string) constant('NUMINIX_SEEKMODO_PID_COOKIE_NAME')
            : 'sm_pid';
        $pid = (string) numinix_seekmodo_input_scalar($_COOKIE, $cookieName, '');
        if ($pid !== '' && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $pid) === 1) {
            $identities[] = [
                'shopper_id' => 'smpid-' . substr(hash('sha256', $pid), 0, 16),
                'source' => 'cookie',
            ];
        }

        if (function_exists('_numinix_seekmodo_session_id')) {
            $sid = (string) _numinix_seekmodo_session_id();
            if ($sid !== '') {
                $identities[] = [
                    'shopper_id' => 'sess-' . substr(hash('sha256', $sid), 0, 16),
                    'source' => 'session',
                ];
            }
        }

        $out = [];
        $seen = [];
        foreach ($identities as $identity) {
            $id = (string) $identity['shopper_id'];
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = $identity;
        }
        return $out;
    }
}

if (!function_exists('numinix_seekmodo_shopper_context')) {
    /**
     * Build the gateway-bound `shopper_context` payload subkey.
     *
     * Shape (matches the gateway's ShopperContextResolver expected
     * input):
     *
     *   [
     *     'customer_id'        => string|null, // tenant-HMAC pseudonym, never customers_id
     *     'shopper_pid'        => string|null, // random sm_pid cookie when enabled
     *     'do_not_personalize' => bool,
     *   ]
     *
     * Empty / null fields are dropped to keep the body small. When
     * neither customer_id nor shopper_pid resolves AND DNP is
     * false, we still emit the `do_not_personalize` field
     * explicitly so the resolver's "is the connector aware of
     * personalization?" detection works (a payload with no
     * shopper_context at all means a pre-v1.0.16 connector that
     * the gateway should treat as session-only).
     */
    function numinix_seekmodo_shopper_context(): array
    {
        $dnp = numinix_seekmodo_do_not_personalize();
        $ctx = [
            'do_not_personalize' => $dnp,
        ];
        $customerId = null;
        if (!$dnp) {
            $customerId = numinix_seekmodo_current_customer_id();
            if ($customerId !== null) {
                $customerToken = numinix_seekmodo_customer_token($customerId);
                if ($customerToken !== '') {
                    $ctx['customer_id'] = $customerToken;
                }
            }
            $pid = numinix_seekmodo_resolve_pid();
            if ($pid !== null && $pid !== '') {
                $ctx['shopper_pid'] = $pid;
            }
        }
        if (function_exists('numinix_seekmodo_current_language_code')) {
            $lang = numinix_seekmodo_current_language_code();
            if ($lang !== null && $lang !== '') {
                $ctx['lang'] = $lang;
            }
        }
        if ($customerId !== null && !$ctx['do_not_personalize']) {
            $ctx += numinix_seekmodo_shopper_profile($customerId);
        }
        return $ctx;
    }
}

if (!defined('NUMINIX_SEEKMODO_PROFILE_TTL_S')) {
    // Profile signals change slowly; recompute at most every 10 minutes.
    define('NUMINIX_SEEKMODO_PROFILE_TTL_S', 600);
}

if (!function_exists('numinix_seekmodo_shopper_profile')) {
    /**
     * SM-223 profile signals for a signed-in customer, used by
     * Seekmodo audience segments and offer targeting. Values are
     * banded (no exact totals or dates) and never include names,
     * emails, or addresses:
     *
     *   customer_group     group pricing name, lowercase slug
     *   order_count        number of orders
     *   last_order_band    30d | 90d | 365d | older | never
     *   ltv_band           none | under_100 | 100_499 | 500_1999 | 2000_plus
     *                      (lifetime order totals, store default currency)
     *   country            ISO 3166-1 alpha-2 of the default address
     *
     * A storefront can add its own flat signals (owned products,
     * license expiry, subscriptions, the customer's store platform)
     * by defining numinix_seekmodo_shopper_profile_extra(int): array.
     *
     * Cached in the session per customer for NUMINIX_SEEKMODO_PROFILE_TTL_S
     * so search and event calls do not query on every request. Callers
     * must not call this for a Do-Not-Personalize shopper.
     */
    function numinix_seekmodo_shopper_profile(int $customerId): array
    {
        if ($customerId <= 0) {
            return [];
        }
        $cache = $_SESSION['numinix_seekmodo_profile'] ?? null;
        if (is_array($cache) && ($cache['cid'] ?? 0) === $customerId
            && (time() - (int) ($cache['at'] ?? 0)) < NUMINIX_SEEKMODO_PROFILE_TTL_S
            && is_array($cache['data'] ?? null)) {
            return $cache['data'];
        }
        $profile = [];
        try {
            $profile = _numinix_seekmodo_profile_query($customerId);
        } catch (\Throwable $e) {
            $profile = [];
        }
        if (function_exists('numinix_seekmodo_shopper_profile_extra')) {
            try {
                $extra = numinix_seekmodo_shopper_profile_extra($customerId);
                foreach (is_array($extra) ? $extra : [] as $k => $v) {
                    if (is_string($k) && preg_match('/^[a-z0-9_]{1,40}$/', $k)
                        && !in_array($k, ['customer_id', 'shopper_pid', 'do_not_personalize'], true)
                        && (is_scalar($v) || is_array($v))) {
                        $profile[$k] = $v;
                    }
                }
            } catch (\Throwable $e) {
                // Storefront hook failures never break search.
            }
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['numinix_seekmodo_profile'] = ['cid' => $customerId, 'at' => time(), 'data' => $profile];
        }
        return $profile;
    }
}

if (!function_exists('_numinix_seekmodo_profile_query')) {
    /** Two indexed queries against core Zen Cart tables. */
    function _numinix_seekmodo_profile_query(int $customerId): array
    {
        global $db;
        if (!is_object($db) || !defined('TABLE_ORDERS') || !defined('TABLE_CUSTOMERS')) {
            return [];
        }
        $out = [];
        $orders = $db->Execute(
            'SELECT COUNT(*) AS n, COALESCE(SUM(order_total), 0) AS total, MAX(date_purchased) AS last_at'
            . ' FROM ' . TABLE_ORDERS . ' WHERE customers_id = ' . (int) $customerId
        );
        $n = (int) ($orders->fields['n'] ?? 0);
        $out['order_count'] = $n;
        $out['ltv_band'] = _numinix_seekmodo_ltv_band((float) ($orders->fields['total'] ?? 0));
        $lastAt = $n > 0 ? strtotime((string) ($orders->fields['last_at'] ?? '')) : false;
        $out['last_order_band'] = _numinix_seekmodo_last_order_band($lastAt === false ? null : (int) floor((time() - $lastAt) / 86400));

        $hasGroups = defined('TABLE_GROUP_PRICING');
        $hasCountry = defined('TABLE_ADDRESS_BOOK') && defined('TABLE_COUNTRIES');
        $cust = $db->Execute(
            'SELECT ' . ($hasGroups ? 'gp.group_name' : "'' AS group_name")
            . ', ' . ($hasCountry ? 'co.countries_iso_code_2' : "'' AS countries_iso_code_2")
            . ' FROM ' . TABLE_CUSTOMERS . ' c'
            . ($hasGroups ? ' LEFT JOIN ' . TABLE_GROUP_PRICING . ' gp ON gp.group_id = c.customers_group_pricing' : '')
            . ($hasCountry
                ? ' LEFT JOIN ' . TABLE_ADDRESS_BOOK . ' ab ON ab.address_book_id = c.customers_default_address_id'
                  . ' AND ab.customers_id = c.customers_id'
                  . ' LEFT JOIN ' . TABLE_COUNTRIES . ' co ON co.countries_id = ab.entry_country_id'
                : '')
            . ' WHERE c.customers_id = ' . (int) $customerId . ' LIMIT 1'
        );
        if (!$cust->EOF) {
            $group = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower((string) ($cust->fields['group_name'] ?? ''))), '_');
            if ($group !== '') {
                $out['customer_group'] = substr($group, 0, 40);
            }
            $iso = strtoupper(trim((string) ($cust->fields['countries_iso_code_2'] ?? '')));
            if (preg_match('/^[A-Z]{2}$/', $iso)) {
                $out['country'] = $iso;
            }
        }
        return $out;
    }
}

if (!function_exists('_numinix_seekmodo_ltv_band')) {
    function _numinix_seekmodo_ltv_band(float $total): string
    {
        if ($total <= 0) {
            return 'none';
        }
        if ($total < 100) {
            return 'under_100';
        }
        if ($total < 500) {
            return '100_499';
        }
        if ($total < 2000) {
            return '500_1999';
        }
        return '2000_plus';
    }
}

if (!function_exists('_numinix_seekmodo_last_order_band')) {
    function _numinix_seekmodo_last_order_band(?int $days): string
    {
        if ($days === null) {
            return 'never';
        }
        if ($days <= 30) {
            return '30d';
        }
        if ($days <= 90) {
            return '90d';
        }
        if ($days <= 365) {
            return '365d';
        }
        return 'older';
    }
}

if (!function_exists('_numinix_seekmodo_pid_mint')) {
    /**
     * Generate a 22-char URL-safe random token (128 bits of entropy,
     * base64url-encoded, padding stripped). random_bytes is preferred;
     * older PHP installs degrade to openssl_random_pseudo_bytes; the
     * final fallback uses mt_rand which is fine for an opaque
     * non-secret id but logged so operators can fix it.
     */
    function _numinix_seekmodo_pid_mint(): string
    {
        $raw = '';
        try {
            if (function_exists('random_bytes')) {
                $raw = random_bytes(16);
            } elseif (function_exists('openssl_random_pseudo_bytes')) {
                $raw = (string) openssl_random_pseudo_bytes(16);
            }
        } catch (\Throwable $e) {
            $raw = '';
        }
        if ($raw === '' || strlen($raw) < 16) {
            $raw = '';
            for ($i = 0; $i < 16; $i++) {
                $raw .= chr(mt_rand(0, 255));
            }
        }
        $b64 = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        return substr($b64, 0, 22);
    }
}

if (!function_exists('_numinix_seekmodo_pid_is_valid')) {
    /**
     * Defensive validator. Rejects values outside the expected URL-
     * safe charset / length window to avoid mistaking a corrupted
     * cookie for a real shopper id. Keeps the resolver honest when
     * a third-party tool mangles the cookie.
     */
    function _numinix_seekmodo_pid_is_valid(string $v): bool
    {
        $len = strlen($v);
        if ($len < 16 || $len > 64) {
            return false;
        }
        return preg_match('/^[A-Za-z0-9_-]+$/', $v) === 1;
    }
}

if (!function_exists('_numinix_seekmodo_pid_set_cookie')) {
    /**
     * Set the sm_pid cookie on the response. SameSite=Lax (default;
     * we don't need cross-site sends), Secure when HTTPS, HttpOnly
     * is intentionally OFF so a client-side personalization-opt-out
     * JS snippet can read / clear the cookie without a round-trip
     * — the cookie itself is non-identifying so HttpOnly isn't a
     * meaningful protection.
     */
    function _numinix_seekmodo_pid_set_cookie(string $value): void
    {
        if (headers_sent()) {
            return;
        }
        $name = NUMINIX_SEEKMODO_PID_COOKIE_NAME;
        $expire = time() + NUMINIX_SEEKMODO_PID_COOKIE_TTL_S;
        $secure = _numinix_seekmodo_is_https();
        if (PHP_VERSION_ID >= 70300) {
            setcookie($name, $value, [
                'expires'  => $expire,
                'path'     => '/',
                'domain'   => '',
                'secure'   => $secure,
                'httponly' => false,
                'samesite' => 'Lax',
            ]);
        } else {
            setcookie($name, $value, $expire, '/', '', $secure, false);
        }
    }
}

if (!function_exists('_numinix_seekmodo_pid_clear_cookie')) {
    /**
     * Past-date the cookie so the browser drops it on the next
     * request. Mirrors the same flag set as set_cookie() so the
     * browser matches and clears the right entry.
     */
    function _numinix_seekmodo_pid_clear_cookie(): void
    {
        if (headers_sent()) {
            return;
        }
        $name = NUMINIX_SEEKMODO_PID_COOKIE_NAME;
        $secure = _numinix_seekmodo_is_https();
        if (PHP_VERSION_ID >= 70300) {
            setcookie($name, '', [
                'expires'  => time() - 3600,
                'path'     => '/',
                'domain'   => '',
                'secure'   => $secure,
                'httponly' => false,
                'samesite' => 'Lax',
            ]);
        } else {
            setcookie($name, '', time() - 3600, '/', '', $secure, false);
        }
    }
}

if (!function_exists('_numinix_seekmodo_is_https')) {
    /**
     * True when the storefront request is HTTPS — directly, OR via
     * the standard reverse-proxy headers most production hosts use
     * (Cloudflare, AWS ALB, generic Nginx). Cookies set with
     * Secure=false on a Cloudflare-fronted HTTPS site would be
     * stripped, so this matters.
     */
    function _numinix_seekmodo_is_https(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
            && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }
        if (!empty($_SERVER['HTTP_CF_VISITOR'])
            && strpos((string) $_SERVER['HTTP_CF_VISITOR'], 'https') !== false) {
            return true;
        }
        return false;
    }
}
