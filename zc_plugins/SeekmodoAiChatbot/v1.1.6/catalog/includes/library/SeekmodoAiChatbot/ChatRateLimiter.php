<?php

declare(strict_types=1);

namespace SeekmodoAiChatbot;

/**
 * Multi-dimensional rate limiter for the public chat endpoint.
 *
 * The limiter combines per-IP, per-chat-session, and global counters so a
 * guest cannot rotate either IPs or session ids to spend unbounded merchant
 * LLM quota. State is file-backed because the plugin must work on hosts
 * without APCu or Redis. The file is locked, pruned on every write, and
 * capped so it cannot grow indefinitely.
 */
final class ChatRateLimiter
{
    /** @var string */
    private $stateFile;

    public function __construct(?string $stateFile = null)
    {
        if ($stateFile === null || trim($stateFile) === '') {
            $cacheDir = defined('DIR_FS_CATALOG') ? rtrim((string) DIR_FS_CATALOG, '/\\') . '/cache' : sys_get_temp_dir();
            $stateFile = $cacheDir . '/seekmodo_ai_chatbot_rate_limiter.json';
        }
        $this->stateFile = $stateFile;
    }

    /**
     * Resolve the IP key used for limiting. Proxy headers are opt-in because
     * trusting them on a direct-accessible origin lets clients rotate values
     * and bypass the IP bucket entirely.
     *
     * @param array<string, mixed> $server
     */
    public static function clientIpKey(array $server, bool $trustProxyHeaders = false): string
    {
        $remote = isset($server['REMOTE_ADDR']) ? trim((string) $server['REMOTE_ADDR']) : '';
        if (!$trustProxyHeaders) {
            return self::validIpOrUnknown($remote);
        }

        $cf = isset($server['HTTP_CF_CONNECTING_IP']) ? trim((string) $server['HTTP_CF_CONNECTING_IP']) : '';
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
            return $cf;
        }
        $xff = isset($server['HTTP_X_FORWARDED_FOR']) ? (string) $server['HTTP_X_FORWARDED_FOR'] : '';
        if ($xff !== '') {
            $first = trim((string) explode(',', $xff, 2)[0]);
            if ($first !== '' && filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
        return self::validIpOrUnknown($remote);
    }

    private static function validIpOrUnknown(string $ip): string
    {
        return $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'unknown';
    }

    /**
     * Check and consume one request allowance.
     *
     * @param array<string, int> $limits Overrides:
     *   ip_per_minute, session_per_minute, session_per_day,
     *   global_per_minute, global_per_day
     * @return array{ok: bool, reason: string, retry_after: int}
     */
    public function check(string $ip, string $sessionId, string $profile = 'message', array $limits = [], ?int $now = null): array
    {
        $now = $now !== null ? $now : time();
        $ip = self::validIpOrUnknown($ip);
        if (!in_array($profile, ['message', 'read', 'control', 'contact'], true)) {
            $profile = 'message';
        }

        $defaults = [
            'ip_per_minute' => 30,
            'session_per_minute' => 8,
            'session_per_day' => 120,
            'global_per_minute' => 120,
            'global_per_day' => 500,
        ];
        foreach ($defaults as $key => $value) {
            if (isset($limits[$key]) && (int) $limits[$key] > 0) {
                $defaults[$key] = (int) $limits[$key];
            }
        }

        $multipliers = [
            'message' => ['ip' => 1, 'session' => 1, 'daily' => 1, 'global' => 1, 'globalDaily' => 1],
            // chat_status polling is frequent but does not call the LLM.
            'read' => ['ip' => 4, 'session' => 8, 'daily' => 30, 'global' => 6, 'globalDaily' => 40],
            // Resolve/reopen are rare control actions.
            'control' => ['ip' => 1, 'session' => 3, 'daily' => 10, 'global' => 2, 'globalDaily' => 10],
            // Contact capture can send email/OTP, so keep it close to the
            // message bucket while allowing the short verification flow.
            'contact' => ['ip' => 1, 'session' => 2, 'daily' => 5, 'global' => 2, 'globalDaily' => 5],
        ];
        $m = $multipliers[$profile];
        $effective = [
            'ip_per_minute' => max(1, $defaults['ip_per_minute'] * $m['ip']),
            'session_per_minute' => max(1, $defaults['session_per_minute'] * $m['session']),
            'session_per_day' => max(1, $defaults['session_per_day'] * $m['daily']),
            'global_per_minute' => max(1, $defaults['global_per_minute'] * $m['global']),
            'global_per_day' => max(1, $defaults['global_per_day'] * $m['globalDaily']),
        ];

        $result = $this->mutateState(static function (array $state) use ($ip, $sessionId, $profile, $effective, $now): array {
            $minuteCutoff = $now - 60;
            foreach (['minute'] as $bucket) {
                if (!isset($state[$bucket]) || !is_array($state[$bucket])) {
                    $state[$bucket] = [];
                }
                foreach ($state[$bucket] as $key => $timestamps) {
                    if (!is_array($timestamps)) {
                        unset($state[$bucket][$key]);
                        continue;
                    }
                    $state[$bucket][$key] = array_values(array_filter($timestamps, static function ($ts) use ($minuteCutoff): bool {
                        return is_int($ts) && $ts > $minuteCutoff;
                    }));
                    if ($state[$bucket][$key] === []) {
                        unset($state[$bucket][$key]);
                    }
                }
                // Bound distinct identities. Empty buckets are already gone;
                // slicing keeps the newest insertion order in PHP arrays.
                if (count($state[$bucket]) > 1000) {
                    $state[$bucket] = array_slice($state[$bucket], -500, null, true);
                }
            }

            $day = gmdate('Ymd', $now);
            if (!isset($state['daily']) || !is_array($state['daily'])) {
                $state['daily'] = [];
            }
            foreach (array_keys($state['daily']) as $dateKey) {
                if ((string) $dateKey !== $day) {
                    unset($state['daily'][$dateKey]);
                }
            }
            if (!isset($state['daily'][$day]) || !is_array($state['daily'][$day])) {
                $state['daily'][$day] = [];
            }

            $ipKey = 'ip:' . $profile . ':' . hash('sha256', $ip);
            // The endpoint names a request without a usable session id 'default'.
            // Count those per IP, or all shoppers would share one allowance.
            $hasSession = $sessionId !== '' && $sessionId !== 'default';
            $sessionKey = 'sess:' . $profile . ':' . hash('sha256', $hasSession ? $sessionId : 'ip:' . $ip);
            $globalKey = 'global:' . $profile;
            foreach ([$ipKey, $sessionKey, $globalKey] as $key) {
                if (!isset($state['minute'][$key]) || !is_array($state['minute'][$key])) {
                    $state['minute'][$key] = [];
                }
            }

            $checks = [
                ['reason' => 'ip_rate_limit_exceeded', 'key' => $ipKey, 'limit' => $effective['ip_per_minute']],
                ['reason' => 'session_rate_limit_exceeded', 'key' => $sessionKey, 'limit' => $effective['session_per_minute']],
                ['reason' => 'global_rate_limit_exceeded', 'key' => $globalKey, 'limit' => $effective['global_per_minute']],
            ];
            foreach ($checks as $check) {
                if (count($state['minute'][$check['key']]) >= $check['limit']) {
                    $oldest = (int) min($state['minute'][$check['key']]);
                    return [
                        'state' => $state,
                        'result' => [
                            'ok' => false,
                            'reason' => $check['reason'],
                            'retry_after' => max(1, 60 - ($now - $oldest)),
                        ],
                    ];
                }
            }

            $daily = $state['daily'][$day];
            $dailyChecks = [
                ['reason' => 'session_daily_limit_exceeded', 'key' => $sessionKey, 'limit' => $effective['session_per_day']],
                ['reason' => 'global_daily_limit_exceeded', 'key' => $globalKey, 'limit' => $effective['global_per_day']],
            ];
            foreach ($dailyChecks as $check) {
                $count = isset($daily[$check['key']]) ? (int) $daily[$check['key']] : 0;
                if ($count >= $check['limit']) {
                    return [
                        'state' => $state,
                        'result' => [
                            'ok' => false,
                            'reason' => $check['reason'],
                            'retry_after' => max(60, strtotime(gmdate('Y-m-d 00:00:00', $now + 86400)) - $now),
                        ],
                    ];
                }
            }

            foreach ([$ipKey, $sessionKey, $globalKey] as $key) {
                $state['minute'][$key][] = $now;
                $state['daily'][$day][$key] = (int) ($state['daily'][$day][$key] ?? 0) + 1;
            }

            return [
                'state' => $state,
                'result' => ['ok' => true, 'reason' => '', 'retry_after' => 0],
            ];
        });

        return is_array($result)
            ? $result
            : ['ok' => false, 'reason' => 'rate_limiter_unavailable', 'retry_after' => 30];
    }

    /**
     * @param callable(array<string, mixed>): array{state: array<string, mixed>, result: array<string, mixed>} $mutator
     * @return array<string, mixed>|null
     */
    private function mutateState(callable $mutator): ?array
    {
        $dir = dirname($this->stateFile);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return null;
        }
        $fh = @fopen($this->stateFile, 'c+b');
        if (!is_resource($fh)) {
            return null;
        }
        if (!flock($fh, LOCK_EX)) {
            fclose($fh);
            return null;
        }
        rewind($fh);
        $raw = stream_get_contents($fh);
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($state)) {
            $state = [];
        }

        $out = $mutator($state);
        $encoded = json_encode($out['state'] ?? [], JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            flock($fh, LOCK_UN);
            fclose($fh);
            return null;
        }
        rewind($fh);
        ftruncate($fh, 0);
        $written = fwrite($fh, $encoded);
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);

        return $written === strlen($encoded) && isset($out['result']) && is_array($out['result'])
            ? $out['result']
            : null;
    }
}
