<?php
declare(strict_types=1);

// Regression test for expiring, session-bound click beacon nonces.

if (!defined('NUMINIX_SEEKMODO_SHARED_SECRET')) {
    define('NUMINIX_SEEKMODO_SHARED_SECRET', str_repeat('cd', 32));
}

$trees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR);
usort($trees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$tree = end($trees);
require_once $tree . '/catalog/includes/functions/numinix_seekmodo_endpoint_lib.php';

function click_nonce_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
session_save_path(sys_get_temp_dir());
session_id('0123456789abcdef0123456789abcdef');
session_start();

$issued = 1800000000;
$nonce = numinix_seekmodo_click_nonce($issued);
click_nonce_check(preg_match('/^1800000000[a-f0-9]{32}$/', $nonce) === 1, 'nonce embeds timestamp and 32 hex signature chars');
click_nonce_check(strpos($nonce, '0123456789abcdef0123456789abcdef') === false, 'nonce does not expose the PHP session id');
click_nonce_check(numinix_seekmodo_verify_click_nonce($nonce, $issued + 60), 'fresh nonce verifies');
click_nonce_check(numinix_seekmodo_verify_click_nonce($nonce, $issued + 7200), 'nonce verifies at TTL boundary');
click_nonce_check(!numinix_seekmodo_verify_click_nonce($nonce, $issued + 7201), 'expired nonce is rejected');
click_nonce_check(!numinix_seekmodo_verify_click_nonce($nonce, $issued - 301), 'nonce too far in the future is rejected');
click_nonce_check(!numinix_seekmodo_verify_click_nonce(substr($nonce, 0, -1) . '0', $issued + 60), 'tampered signature is rejected');
click_nonce_check(!numinix_seekmodo_verify_click_nonce('', $issued + 60), 'empty nonce is rejected');

session_write_close();
echo "OK: click nonce generation and verification\n";
