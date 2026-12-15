<?php
declare(strict_types=1);

namespace Numinix\Seekmodo;

/**
 * v1.3.113 — Seekmodo-scheduled catalog pushes, so stores need no cron.
 *
 * The store publishes the URL of numinix_seekmodo_index_trigger.php in
 * every tenant.snapshot push. The gateway POSTs `{"action":"full"|"delta",
 * "ts":<unix>}` to it on the tenant's indexer schedule, signed like every
 * other gateway <-> store call (X-Seekmodo-Tenant, and X-Seekmodo-Signature
 * = HMAC-SHA256 of the raw body with the tenant shared secret). The store
 * then forks the full push or the delta indexer in the background.
 *
 * PHP 7.4-compatible.
 */
final class IndexTrigger
{
    public const SCRIPT = 'numinix_seekmodo_index_trigger.php';
    /** Unix time of the last accepted trigger. */
    public const LAST_AT_KEY = 'NUMINIX_SEEKMODO_INDEX_TRIGGER_LAST_AT';
    /** Action of the last accepted trigger ("full" or "delta"). */
    public const LAST_ACTION_KEY = 'NUMINIX_SEEKMODO_INDEX_TRIGGER_LAST_ACTION';
    /** A signed body older or newer than this is refused. */
    public const MAX_SKEW_S = 300;

    private const SCRIPTS = [
        'full' => 'numinix_seekmodo_push_catalog.php',
        'delta' => 'numinix_seekmodo_index_delta.php',
    ];

    /**
     * What the store publishes under `index_trigger` in tenant.snapshot,
     * or null when Seekmodo must not trigger pushes on this host (a
     * staging or preview copy that cannot index, no https catalog URL,
     * or the catalog-root endpoint is not deployed).
     *
     * @return array{url: string, actions: string[], plugin_version: string}|null
     */
    public static function snapshotPayload(): ?array
    {
        if (function_exists('numinix_seekmodo_can_index') && !numinix_seekmodo_can_index()) {
            return null;
        }
        $url = InboxProbe::absoluteCatalogUrl(self::SCRIPT);
        if ($url === '' || stripos($url, 'https://') !== 0) {
            return null;
        }
        return [
            'url' => $url,
            'actions' => array_keys(self::SCRIPTS),
            'plugin_version' => self::pluginVersion(),
        ];
    }

    /**
     * Verify a gateway trigger and start the matching CLI script.
     *
     * @param array<string, string> $headers Lower-case header names.
     * @param callable(string, string[]): array{forked: bool, err: ?string} $fork
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function handle(
        string $method,
        string $rawBody,
        array $headers,
        string $tenantId,
        string $secret,
        callable $fork,
        ?int $now = null
    ): array {
        if (strtoupper($method) !== 'POST') {
            return self::fail(405, 'method_not_allowed');
        }
        if ($tenantId === '' || $secret === '') {
            return self::fail(503, 'not_paired');
        }
        $headerTenant = trim((string) ($headers['x-seekmodo-tenant'] ?? ''));
        $signature = strtolower(trim((string) ($headers['x-seekmodo-signature'] ?? '')));
        if ($headerTenant === '' || !hash_equals($tenantId, $headerTenant)) {
            return self::fail(401, 'tenant_mismatch');
        }
        if ($signature === '' || !hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature)) {
            return self::fail(401, 'bad_signature');
        }

        $body = json_decode($rawBody, true);
        if (!is_array($body)) {
            return self::fail(400, 'invalid_json');
        }
        $now = $now ?? time();
        $ts = isset($body['ts']) && is_numeric($body['ts']) ? (int) $body['ts'] : 0;
        if ($ts <= 0 || abs($now - $ts) > self::MAX_SKEW_S) {
            return self::fail(401, 'stale_request');
        }
        $action = isset($body['action']) && is_string($body['action']) ? $body['action'] : '';
        if (!isset(self::SCRIPTS[$action])) {
            return self::fail(400, 'unknown_action');
        }

        // Scheduled full pushes go through the script's own indexing-quota
        // preflight. Only an operator-armed manual reindex passes ack_quota.
        $args = ($action === 'full' && !empty($body['ack_quota'])) ? ['--ack-quota'] : [];
        $res = $fork(self::SCRIPTS[$action], $args);
        if (empty($res['forked'])) {
            return [
                'status' => 503,
                'body' => [
                    'ok' => false,
                    'error' => 'fork_failed',
                    'detail' => (string) ($res['err'] ?? ''),
                    'plugin_version' => self::pluginVersion(),
                ],
            ];
        }
        return [
            'status' => 202,
            'body' => [
                'ok' => true,
                'started' => true,
                'action' => $action,
                'plugin_version' => self::pluginVersion(),
            ],
        ];
    }

    public static function pluginVersion(): string
    {
        // .../zc_plugins/Seekmodo/vX.Y.Z/catalog/includes/library/Numinix/Seekmodo
        return ltrim(basename(dirname(__DIR__, 5)), 'v');
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function fail(int $status, string $error): array
    {
        return ['status' => $status, 'body' => ['ok' => false, 'error' => $error]];
    }
}
