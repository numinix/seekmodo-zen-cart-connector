<?php

namespace Numinix\Seekmodo;

/**
 * Installation-local cache-key scope.
 *
 * APCu shared memory is shared by every vhost served from the same
 * PHP-FPM pool/user. A fixed key such as `numinix.seekmodo.gateway_outage`
 * is therefore not private to one Zen Cart installation: on a shared host
 * with two storefronts under one account, or on the zctest matrix host
 * where many fixture vhosts share a pool, one store's gateway failure can
 * pause another store. Treat every connector-owned APCu key as
 * installation-local unless the cached value is genuinely global public
 * data (for example a JWKS document keyed by URL).
 *
 * The scope intentionally uses stable installation facts: the catalog
 * filesystem path plus the database host/name/prefix. It does not use the
 * tenant id or gateway URL because those values change during initial
 * pairing; a throttle or replay key must still resolve to the same slot in
 * the pairing request that writes it. Only a hash is exposed in the final
 * APCu key, and the shared secret is never part of the hash input.
 */
final class InstallationScope
{
    /**
     * Return $base suffixed with a short installation-scope hash.
     */
    public static function key(string $base): string
    {
        return $base . '.' . self::scopeHash();
    }

    /**
     * Stable hash for this connector installation in this request.
     */
    public static function scopeHash(): string
    {
        $catalog = self::constantString('DIR_FS_CATALOG');
        if ($catalog === '') {
            // CLI/unit-test shape before Zen Cart configure.php is loaded.
            // The library file path is still installation-specific in real
            // deployments because zc_plugins lives inside the store tree.
            $catalog = __FILE__;
        } else {
            $catalog = rtrim(str_replace(chr(92), '/', $catalog), '/');
        }

        return substr(hash('sha256', implode('|', [
            $catalog,
            self::constantString('DB_SERVER'),
            self::constantString('DB_DATABASE'),
            self::constantString('DB_PREFIX'),
        ])), 0, 32);
    }

    private static function constantString(string $name): string
    {
        return defined($name) ? trim((string) constant($name)) : '';
    }
}
