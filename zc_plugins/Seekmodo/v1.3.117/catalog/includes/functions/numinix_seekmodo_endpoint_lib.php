<?php
/**
 * Encapsulated storefront endpoint helpers.
 *
 * Public HTTP actions are routed through Zen Cart's existing index.php
 * front controller and the plugin init system instead of copied PHP files
 * in the catalog root. The dispatcher runs after the core catalog bootstrap
 * and is responsible for endpoint-specific authentication.
 */

if (!function_exists('numinix_seekmodo_endpoint_url')) {
    /**
     * Build a root-relative storefront endpoint URL.
     *
     * @param array<string, scalar|null> $params
     */
    function numinix_seekmodo_endpoint_url(string $endpoint, array $params = []): string
    {
        $catalogPath = defined('DIR_WS_CATALOG') ? (string) constant('DIR_WS_CATALOG') : '/';
        if ($catalogPath === '') {
            $catalogPath = '/';
        }
        $base = rtrim($catalogPath, '/') . '/index.php';
        if ($base[0] !== '/') {
            $base = '/' . $base;
        }

        $query = ['seekmodo_endpoint' => $endpoint];
        foreach ($params as $key => $value) {
            if ($value === null) {
                continue;
            }
            $query[$key] = $value;
        }

        $pairs = [];
        foreach ($query as $key => $value) {
            $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
        }

        return $base . '?' . implode('&', $pairs);
    }
}

if (!function_exists('numinix_seekmodo_endpoint_absolute_url')) {
    /**
     * Build an absolute storefront endpoint URL for server-to-server callbacks.
     *
     * @param array<string, scalar|null> $params
     */
    function numinix_seekmodo_endpoint_absolute_url(string $endpoint, array $params = []): string
    {
        $path = numinix_seekmodo_endpoint_url($endpoint, $params);
        $server = '';
        foreach (['HTTPS_CATALOG_SERVER', 'HTTP_CATALOG_SERVER', 'HTTPS_SERVER', 'HTTP_SERVER'] as $const) {
            if (defined($const) && trim((string) constant($const)) !== '') {
                $server = rtrim((string) constant($const), '/');
                break;
            }
        }
        if ($server === '') {
            return $path;
        }

        return $server . $path;
    }
}

if (!function_exists('numinix_seekmodo_endpoint_json')) {
    /** Emit a JSON response and stop the request. */
    function numinix_seekmodo_endpoint_json(array $payload, int $status = 200): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');
            header('X-Robots-Tag: noindex, nofollow');
        }
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (!defined('NUMINIX_SEEKMODO_CLICK_NONCE_TTL_S')) {
    // Browser beacons should be near-immediate. Two hours covers slow tabs
    // without leaving a permanent replay token in every rendered page.
    define('NUMINIX_SEEKMODO_CLICK_NONCE_TTL_S', 7200);
}

if (!function_exists('numinix_seekmodo_click_nonce_signature')) {
    /** @internal */
    function numinix_seekmodo_click_nonce_signature(string $sessionId, int $issuedAt, string $secret): string
    {
        return substr(hash_hmac('sha256', 'seekmodo-click|' . $sessionId . '|' . $issuedAt, $secret), 0, 32);
    }
}

if (!function_exists('numinix_seekmodo_click_nonce')) {
    /**
     * Expiring session-bound nonce for browser click beacons. The HMAC
     * secret never leaves PHP, so a remote site or a visitor who only
     * knows a product id cannot inject click telemetry into another
     * shopper's session. The timestamp bounds replay of a leaked nonce.
     */
    function numinix_seekmodo_click_nonce(?int $issuedAt = null): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        $sid = (string) session_id();
        $secret = defined('NUMINIX_SEEKMODO_SHARED_SECRET')
            ? trim((string) constant('NUMINIX_SEEKMODO_SHARED_SECRET'))
            : '';
        if ($sid === '' || $secret === '') {
            return '';
        }
        $issuedAt = $issuedAt !== null ? $issuedAt : time();
        return $issuedAt . numinix_seekmodo_click_nonce_signature($sid, $issuedAt, $secret);
    }
}

if (!function_exists('numinix_seekmodo_verify_click_nonce')) {
    function numinix_seekmodo_verify_click_nonce(string $nonce, ?int $now = null): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        $sid = (string) session_id();
        $secret = defined('NUMINIX_SEEKMODO_SHARED_SECRET')
            ? trim((string) constant('NUMINIX_SEEKMODO_SHARED_SECRET'))
            : '';
        if ($sid === '' || $secret === '' || preg_match('/^(\d{9,12})([a-f0-9]{32})$/', $nonce, $m) !== 1) {
            return false;
        }
        $issuedAt = (int) $m[1];
        $now = $now !== null ? $now : time();
        if ($issuedAt > $now + 300) {
            return false;
        }
        if ($now - $issuedAt > (int) constant('NUMINIX_SEEKMODO_CLICK_NONCE_TTL_S')) {
            return false;
        }
        $expected = numinix_seekmodo_click_nonce_signature($sid, $issuedAt, $secret);
        return hash_equals($expected, $m[2]);
    }
}
