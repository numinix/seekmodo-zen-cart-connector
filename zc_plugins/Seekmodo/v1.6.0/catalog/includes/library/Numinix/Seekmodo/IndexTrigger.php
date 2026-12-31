<?php
declare(strict_types=1);

namespace Numinix\Seekmodo;

require_once __DIR__ . '/InstallationScope.php';

/**
 * v1.3.113 — Seekmodo-scheduled catalog pushes, so stores need no cron.
 *
 * The gateway may POST `{"action":"full"|"delta", "ts":<unix>}` to this
 * endpoint on the tenant's indexer schedule, signed like every other
 * gateway <-> store call (X-Seekmodo-Tenant, and X-Seekmodo-Signature =
 * HMAC-SHA256 of the raw body with the tenant shared secret). The store
 * then forks the full push or the delta indexer in the background.
 *
 * Plugins Library trust boundary: this build does not publish broad tenant
 * snapshots or accept remote settings. Endpoint metadata is built locally
 * and may be registered one-way with the paired service; merchants can also
 * use the admin push action or local cron.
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
    /** Exact signed requests are single-use inside the replay window. */
    private const REPLAY_TTL_S = 600;

    private const SCRIPTS = [
        'full' => 'numinix_seekmodo_push_catalog.php',
        'delta' => 'numinix_seekmodo_index_delta.php',
    ];

    /**
     * Local capability description for the signed trigger endpoint, or
     * null when Seekmodo must not trigger pushes on this host (a staging
     * or preview copy that cannot index, no https catalog URL, or the
     * encapsulated endpoint is not deployed). This value is transmitted only
     * as part of the narrow endpoint registration payload.
     *
     * @return array{url: string, actions: string[], plugin_version: string}|null
     */
    public static function snapshotPayload(): ?array
    {
        if (function_exists('numinix_seekmodo_can_index') && !numinix_seekmodo_can_index()) {
            return null;
        }
        $url = function_exists('numinix_seekmodo_endpoint_absolute_url')
            ? numinix_seekmodo_endpoint_absolute_url('index-trigger')
            : '';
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

        // The timestamp check bounds passive replay to five minutes, but it
        // does not stop a captured request being replayed inside that window.
        // Claim the exact signature before forking an indexer. A duplicate is
        // reported as accepted-but-deduplicated so a legitimate gateway retry
        // after a lost response does not look like a permanent failure.
        $replayKey = $tenantId . '|' . $signature;
        $replayStatus = self::claimReplay($replayKey, self::REPLAY_TTL_S);
        if ($replayStatus === 'error') {
            return self::fail(503, 'replay_guard_unavailable');
        }
        if ($replayStatus === 'duplicate') {
            return [
                'status' => 202,
                'body' => [
                    'ok' => true,
                    'started' => false,
                    'deduplicated' => true,
                    'action' => $action,
                    'plugin_version' => self::pluginVersion(),
                ],
            ];
        }

        // Scheduled full pushes go through the script's own indexing-quota
        // preflight. Only an operator-armed manual reindex passes ack_quota.
        $args = ($action === 'full' && !empty($body['ack_quota'])) ? ['--ack-quota'] : [];
        $res = $fork(self::SCRIPTS[$action], $args);
        if (empty($res['forked'])) {
            self::releaseReplay($replayKey);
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


    /**
     * Claim a replay key atomically. APCu is preferred; the file fallback
     * lives in Zen Cart's normal cache directory and is pruned on every use.
     * Fail closed: a signed management endpoint must not become replayable
     * merely because the cache is unavailable.
     *
     * @return 'claimed'|'duplicate'|'error'
     */
    private static function claimReplay(string $key, int $ttlSeconds): string
    {
        if ($key === '') {
            return 'error';
        }
        $cacheKey = InstallationScope::key('seekmodo_index_trigger_replay_' . hash('sha256', $key));
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_add')) {
            if ((bool) apcu_add($cacheKey, 1, max(30, $ttlSeconds))) {
                return 'claimed';
            }
            return function_exists('apcu_exists') && apcu_exists($cacheKey) ? 'duplicate' : 'error';
        }

        $path = self::replayCacheFile();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return 'error';
        }
        $fh = @fopen($path, 'c+b');
        if (!is_resource($fh)) {
            return 'error';
        }
        if (!flock($fh, LOCK_EX)) {
            fclose($fh);
            return 'error';
        }

        rewind($fh);
        $raw = stream_get_contents($fh);
        $items = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($items)) {
            $items = [];
        }
        $now = time();
        foreach ($items as $itemKey => $itemExpires) {
            if (!is_string($itemKey) || !is_numeric($itemExpires) || (int) $itemExpires <= $now) {
                unset($items[$itemKey]);
            }
        }
        if (count($items) > 1000) {
            asort($items, SORT_NUMERIC);
            $items = array_slice($items, -500, null, true);
        }

        if (isset($items[$cacheKey])) {
            flock($fh, LOCK_UN);
            fclose($fh);
            return 'duplicate';
        }
        $items[$cacheKey] = $now + max(30, $ttlSeconds);
        $encoded = json_encode($items, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            flock($fh, LOCK_UN);
            fclose($fh);
            return 'error';
        }
        rewind($fh);
        ftruncate($fh, 0);
        $written = fwrite($fh, $encoded);
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);

        return $written === strlen($encoded) ? 'claimed' : 'error';
    }

    /** Release a pre-fork claim when the fork itself could not start. */
    private static function releaseReplay(string $key): void
    {
        $cacheKey = InstallationScope::key('seekmodo_index_trigger_replay_' . hash('sha256', $key));
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_delete')) {
            @apcu_delete($cacheKey);
            return;
        }
        $path = self::replayCacheFile();
        if (!is_file($path)) {
            return;
        }
        $fh = @fopen($path, 'c+b');
        if (!is_resource($fh) || !flock($fh, LOCK_EX)) {
            if (is_resource($fh)) {
                fclose($fh);
            }
            return;
        }
        rewind($fh);
        $raw = stream_get_contents($fh);
        $items = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (is_array($items) && isset($items[$cacheKey])) {
            unset($items[$cacheKey]);
            $encoded = json_encode($items, JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                rewind($fh);
                ftruncate($fh, 0);
                fwrite($fh, $encoded);
                fflush($fh);
            }
        }
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    private static function replayCacheFile(): string
    {
        $base = defined('DIR_FS_CATALOG') && is_string(DIR_FS_CATALOG) && DIR_FS_CATALOG !== ''
            ? rtrim(str_replace('\\', '/', (string) DIR_FS_CATALOG), '/') . '/cache'
            : rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        return $base . '/numinix_seekmodo/index_trigger_replay.json';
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
