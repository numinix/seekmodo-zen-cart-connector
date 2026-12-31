<?php

declare(strict_types=1);

namespace Numinix\Seekmodo;

require_once dirname(__DIR__, 3) . '/functions/numinix_seekmodo_php74_polyfills.php';
require_once __DIR__ . '/InstallationScope.php';

/**
 * Narrow one-way service registration for the Plugins Library build.
 *
 * The centralized Seekmodo admin cannot use a storefront inbox or signed
 * index-trigger endpoint until the paired service knows where those
 * endpoints are. This class publishes only that service-required endpoint
 * metadata and catalog-push completion state through the tenant-authenticated
 * service API. It deliberately does not send merchant settings, PHP/server
 * environment inventory, promotion state, or search-mode control data, and
 * it never reads or applies a remote settings response.
 *
 * PHP 7.4-compatible.
 */
final class ServiceEndpointRegistration
{
    /** Re-send unchanged metadata often enough for the service seen_at freshness. */
    private const REFRESH_TTL_S = 21600; // 6 hours
    /** A failing registration must not add a blocking call to every index batch. */
    private const FAILURE_TTL_S = 600;   // 10 minutes
    private const STATE_CACHE_KEY = 'numinix.seekmodo.service_endpoint_registration';

    /**
     * Build the exact service-registration payload. Keys are intentionally
     * limited to the gateway's endpoint-discovery and catalog-sync fields.
     *
     * @param array<string, mixed> $extra Optional completed/skipped push fields.
     * @return array<string, mixed>
     */
    public static function payload(array $extra = []): array
    {
        $payload = [];

        $lastFullPushAt = self::positiveIntField($extra, 'last_full_push_at');
        if ($lastFullPushAt === null && defined('NUMINIX_SEEKMODO_LAST_FULL_PUSH_AT')) {
            $lastFullPushAt = max(0, (int) constant('NUMINIX_SEEKMODO_LAST_FULL_PUSH_AT'));
        }
        if ($lastFullPushAt !== null && $lastFullPushAt > 0) {
            $payload['last_full_push_at'] = $lastFullPushAt;
        }

        $duration = self::positiveIntField($extra, 'last_full_push_duration_s', true);
        if ($duration === null && defined('NUMINIX_SEEKMODO_LAST_FULL_PUSH_DURATION_S')) {
            $duration = max(0, (int) constant('NUMINIX_SEEKMODO_LAST_FULL_PUSH_DURATION_S'));
        }
        if ($duration !== null) {
            $payload['last_full_push_duration_s'] = $duration;
        }

        $docCount = self::positiveIntField($extra, 'last_full_push_doc_count', true);
        if ($docCount === null && defined('NUMINIX_SEEKMODO_LAST_FULL_PUSH_DOC_COUNT')) {
            $docCount = max(0, (int) constant('NUMINIX_SEEKMODO_LAST_FULL_PUSH_DOC_COUNT'));
        }
        if ($docCount !== null) {
            $payload['last_full_push_doc_count'] = $docCount;
        }

        if (array_key_exists('last_full_push_skipped_reason', $extra)) {
            if ($extra['last_full_push_skipped_reason'] === null) {
                $payload['last_full_push_skipped_reason'] = null;
            } else {
                $reason = is_scalar($extra['last_full_push_skipped_reason'])
                    ? trim((string) $extra['last_full_push_skipped_reason'])
                    : '';
                if ($reason !== '') {
                    $payload['last_full_push_skipped_reason'] = substr($reason, 0, 64);
                }
            }
        }

        if (class_exists(InboxProbe::class)) {
            try {
                $inbox = InboxProbe::current();
                if (is_array($inbox) && $inbox !== []) {
                    $payload['inbox'] = $inbox;
                }
            } catch (\Throwable $e) {
                // Best-effort registration; endpoint detection must never break indexing.
            }
        }

        if (class_exists(IndexTrigger::class)) {
            try {
                $trigger = IndexTrigger::snapshotPayload();
                if (is_array($trigger) && $trigger !== []) {
                    $payload['index_trigger'] = $trigger;
                }
            } catch (\Throwable $e) {
                // Best-effort registration; endpoint detection must never break indexing.
            }
        }

        return $payload;
    }

    /**
     * Publish the current endpoint metadata through the tenant HMAC service
     * API. Returns true when unchanged metadata was recently accepted.
     *
     * @param array<string, mixed> $extra
     */
    public static function push(string $reason = 'explicit', array $extra = [], bool $force = false, int $timeoutMs = 5000, ?array $credentials = null): bool
    {
        unset($reason); // Diagnostic only; intentionally not transmitted.
        $payload = self::payload($extra);
        if ($payload === []) {
            return false;
        }
        $client = is_array($credentials)
            ? self::clientFromCredentials($credentials, $timeoutMs)
            : self::controlPlaneClient($timeoutMs);
        if ($client === null) {
            return false;
        }

        $hash = self::payloadHash($payload);
        if (!$force) {
            $state = self::readState();
            $now = time();
            $failedAt = isset($state['failed_at']) && is_numeric($state['failed_at']) ? (int) $state['failed_at'] : 0;
            if ($failedAt > 0 && ($now - $failedAt) < self::FAILURE_TTL_S) {
                return false;
            }
            $acceptedAt = isset($state['accepted_at']) && is_numeric($state['accepted_at']) ? (int) $state['accepted_at'] : 0;
            $acceptedHash = isset($state['accepted_hash']) && is_string($state['accepted_hash']) ? $state['accepted_hash'] : '';
            if ($acceptedHash === $hash && $acceptedAt > 0 && ($now - $acceptedAt) < self::REFRESH_TTL_S) {
                return true;
            }
        }

        $response = null;
        try {
            $response = $client->tool('tenant.snapshot', ['push' => $payload], $timeoutMs);
        } catch (\Throwable $e) {
            $response = null;
        }
        $ok = is_array($response) && !isset($response['error']);
        self::writeState($hash, $ok);
        return $ok;
    }

    /**
     * Service-control-plane client. MODE is intentionally shadow rather than
     * the merchant's search mode: this is not a search request, and the
     * merchant-local search mode must not decide whether the paired inbox
     * endpoint can be discovered. Credentials still come only from Zen Cart's
     * local configuration and the same HMAC trust boundary as catalog sync.
     */
    private static function controlPlaneClient(int $timeoutMs): ?Client
    {
        if (!class_exists(Client::class)) {
            return null;
        }
        return self::clientFromCredentials([
            'mcp_url' => self::configString('NUMINIX_SEEKMODO_URL'),
            'tenant_id' => self::configString('NUMINIX_SEEKMODO_TENANT_ID'),
            'shared_secret' => self::configString('NUMINIX_SEEKMODO_SHARED_SECRET'),
        ], $timeoutMs);
    }

    /**
     * Build a client from explicitly supplied pairing credentials. The pair
     * callback needs this because Zen Cart configuration constants are loaded
     * before the callback writes the new credentials and cannot be redefined
     * during that request.
     *
     * @param array<string, mixed> $credentials
     */
    private static function clientFromCredentials(array $credentials, int $timeoutMs): ?Client
    {
        if (!class_exists(Client::class)) {
            return null;
        }
        $url = isset($credentials['mcp_url']) && is_scalar($credentials['mcp_url'])
            ? trim((string) $credentials['mcp_url'])
            : (isset($credentials['url']) && is_scalar($credentials['url']) ? trim((string) $credentials['url']) : '');
        $tenant = isset($credentials['tenant_id']) && is_scalar($credentials['tenant_id'])
            ? trim((string) $credentials['tenant_id'])
            : (isset($credentials['sub']) && is_scalar($credentials['sub']) ? trim((string) $credentials['sub']) : '');
        $secret = isset($credentials['shared_secret']) && is_scalar($credentials['shared_secret'])
            ? trim((string) $credentials['shared_secret'])
            : '';
        if ($url === '' || $tenant === '' || $secret === '' || !function_exists('curl_init')) {
            return null;
        }
        $timeoutMs = max(1000, min(5000, $timeoutMs));
        return new Client(
            Client::serverGatewayUrl($url),
            $tenant,
            $secret,
            Client::MODE_SHADOW,
            $timeoutMs,
            false,
            null,
            null,
            $timeoutMs
        );
    }

    private static function configString(string $key): string
    {
        return defined($key) ? trim((string) constant($key)) : '';
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function positiveIntField(array $extra, string $key, bool $allowZero = false): ?int
    {
        if (!array_key_exists($key, $extra) || !is_numeric($extra[$key])) {
            return null;
        }
        $value = (int) $extra[$key];
        if ($value < 0 || (!$allowZero && $value === 0)) {
            return null;
        }
        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function payloadHash(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return hash('sha256', is_string($json) ? $json : serialize($payload));
    }

    /** @return array<string, mixed> */
    private static function readState(): array
    {
        $key = InstallationScope::key(self::STATE_CACHE_KEY);
        if (function_exists('apcu_fetch')) {
            $ok = false;
            $state = @apcu_fetch($key, $ok);
            if ($ok && is_array($state)) {
                return $state;
            }
        }
        $path = self::stateFilePath(false);
        if ($path === '' || !is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function writeState(string $payloadHash, bool $accepted): void
    {
        $state = self::readState();
        $now = time();
        if ($accepted) {
            $state['accepted_hash'] = $payloadHash;
            $state['accepted_at'] = $now;
            unset($state['failed_at']);
        } else {
            $state['failed_at'] = $now;
        }

        $key = InstallationScope::key(self::STATE_CACHE_KEY);
        if (function_exists('apcu_store')) {
            @apcu_store($key, $state, self::REFRESH_TTL_S + 3600);
        }
        $path = self::stateFilePath(true);
        if ($path !== '') {
            @file_put_contents($path, json_encode($state, JSON_UNESCAPED_SLASHES), LOCK_EX);
        }
    }

    private static function stateFilePath(bool $create): string
    {
        $dirs = [];
        if (defined('DIR_FS_CATALOG')) {
            $dirs[] = rtrim((string) constant('DIR_FS_CATALOG'), '/\\') . '/cache/numinix_seekmodo';
        }
        if (defined('DIR_FS_SQL_CACHE')) {
            $dirs[] = rtrim((string) constant('DIR_FS_SQL_CACHE'), '/\\') . '/numinix_seekmodo';
        }
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                if (!$create || !@mkdir($dir, 0775, true)) {
                    continue;
                }
            }
            if (!is_writable($dir)) {
                continue;
            }
            return $dir . '/service_endpoint_registration_' . InstallationScope::scopeHash() . '.json';
        }
        return '';
    }
}
