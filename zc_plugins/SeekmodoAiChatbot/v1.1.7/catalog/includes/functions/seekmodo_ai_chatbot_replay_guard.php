<?php
/**
 * Small replay cache for authenticated chatbot API requests.
 *
 * APCu is used when available. The file fallback lives in Zen Cart's normal
 * cache directory and is pruned on every claim so old request signatures do
 * not accumulate indefinitely.
 */

if (!function_exists('seekmodo_ai_chatbot_installation_cache_key')) {
    /**
     * Installation-local APCu/cache key. PHP-FPM pools can share APCu across
     * storefront vhosts, so replay claims must not be fixed global keys. The
     * tenant/shared secret is deliberately excluded: catalog path plus the
     * database identity is stable through pairing and does not expose secrets.
     */
    function seekmodo_ai_chatbot_installation_cache_key(string $base): string
    {
        $catalog = defined('DIR_FS_CATALOG') && is_string(DIR_FS_CATALOG) && DIR_FS_CATALOG !== ''
            ? rtrim(str_replace(chr(92), '/', (string) DIR_FS_CATALOG), '/')
            : __FILE__;
        $identity = $catalog . '|'
            . (defined('DB_DATABASE') ? (string) constant('DB_DATABASE') : '') . '|'
            . (defined('DB_PREFIX') ? (string) constant('DB_PREFIX') : '');
        return $base . '.' . substr(hash('sha256', $identity), 0, 32);
    }
}

if (!function_exists('seekmodo_ai_chatbot_replay_cache_file')) {
    function seekmodo_ai_chatbot_replay_cache_file(): string
    {
        $base = defined('DIR_FS_CATALOG') && is_string(DIR_FS_CATALOG) && DIR_FS_CATALOG !== ''
            ? rtrim(str_replace(chr(92), '/', (string) DIR_FS_CATALOG), '/') . '/cache'
            : rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        return $base . '/seekmodo_ai_chatbot/inbox_replay.json';
    }
}

if (!function_exists('seekmodo_ai_chatbot_replay_claim')) {
    /**
     * Claim a replay key for $ttlSeconds. Returns false when the same key was
     * already seen or when the replay cache cannot be written safely.
     */
    function seekmodo_ai_chatbot_replay_claim(string $key, int $ttlSeconds = 600): bool
    {
        if ($key === '') {
            return false;
        }
        $cacheKey = seekmodo_ai_chatbot_installation_cache_key('sm_ai_inbox_replay_' . hash('sha256', $key));
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_add')) {
            return (bool) apcu_add($cacheKey, 1, max(30, $ttlSeconds));
        }

        $path = seekmodo_ai_chatbot_replay_cache_file();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }
        $fh = @fopen($path, 'c+b');
        if (!is_resource($fh)) {
            return false;
        }
        if (!flock($fh, LOCK_EX)) {
            fclose($fh);
            return false;
        }

        rewind($fh);
        $raw = stream_get_contents($fh);
        $items = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($items)) {
            $items = [];
        }

        $now = time();
        $expiresAt = $now + max(30, $ttlSeconds);
        foreach ($items as $itemKey => $itemExpires) {
            if (!is_string($itemKey) || !is_numeric($itemExpires) || (int) $itemExpires <= $now) {
                unset($items[$itemKey]);
            }
        }
        if (count($items) > 1000) {
            asort($items, SORT_NUMERIC);
            $items = array_slice($items, -500, null, true);
        }

        $claimed = !isset($items[$cacheKey]);
        if ($claimed) {
            $items[$cacheKey] = $expiresAt;
        }

        $encoded = json_encode($items, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            flock($fh, LOCK_UN);
            fclose($fh);
            return false;
        }
        rewind($fh);
        ftruncate($fh, 0);
        $written = fwrite($fh, $encoded);
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);

        return $claimed && $written === strlen($encoded);
    }
}
