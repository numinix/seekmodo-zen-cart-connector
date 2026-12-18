<?php
declare(strict_types=1);

// Seekmodo schedules catalog pushes by calling numinix_seekmodo_index_trigger.php,
// so stores need no cron, and a store that keeps a cron points it at the
// catalog-root scripts, which must survive plugin updates.

$trees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR);
usort($trees, static fn (string $a, string $b): int => version_compare(basename($a), basename($b)));
$tree = end($trees);
$lib = $tree . '/catalog/includes/library/Numinix/Seekmodo/';
foreach (['InboxProbe', 'IndexTrigger', 'AdminApi'] as $class) {
    require_once $lib . $class . '.php';
}
use Numinix\Seekmodo\AdminApi;
use Numinix\Seekmodo\IndexTrigger;

function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
}

// --- Signed trigger -----------------------------------------------------

$tenant = 'jlew-00e070bd';
$secret = bin2hex(random_bytes(32));
$now = 1796760000;
$calls = [];
$fork = static function (string $script, array $args) use (&$calls): array {
    $calls[] = [$script, $args];
    return ['forked' => true, 'err' => null];
};
$send = static function (array $body, array $overrides = []) use ($tenant, $secret, $now, $fork): array {
    $raw = json_encode($body);
    $headers = [
        'x-seekmodo-tenant' => $tenant,
        'x-seekmodo-signature' => hash_hmac('sha256', $raw, $secret),
    ];
    $raw = $overrides['raw'] ?? $raw;
    $headers = array_merge($headers, $overrides['headers'] ?? []);
    return IndexTrigger::handle($overrides['method'] ?? 'POST', $raw, $headers, $tenant, $secret, $overrides['fork'] ?? $fork, $now);
};

$r = $send(['action' => 'full', 'ts' => $now]);
check($r['status'] === 202 && $calls === [['numinix_seekmodo_push_catalog.php', []]], 'scheduled full push forks push_catalog without --ack-quota');

$callsBeforeReplay = $calls;
$r = $send(['action' => 'full', 'ts' => $now]);
check($r['status'] === 202 && !empty($r['body']['deduplicated']) && $calls === $callsBeforeReplay, 'an exact signed replay inside the freshness window is deduplicated');
$calls = [];

$calls = [];
$r = $send(['action' => 'full', 'ts' => $now, 'ack_quota' => true]);
check($r['status'] === 202 && $calls === [['numinix_seekmodo_push_catalog.php', ['--ack-quota']]], 'manual reindex passes --ack-quota');

$calls = [];
$r = $send(['action' => 'delta', 'ts' => $now, 'ack_quota' => true]);
check($r['status'] === 202 && $calls === [['numinix_seekmodo_index_delta.php', []]], 'delta forks index_delta and ignores ack_quota');

$calls = [];
$r = $send(['action' => 'full', 'ts' => $now], ['raw' => json_encode(['action' => 'full', 'ts' => $now + 1])]);
check($r['status'] === 401 && $r['body']['error'] === 'bad_signature' && $calls === [], 'a body changed after signing is refused');

$r = $send(['action' => 'full', 'ts' => $now], ['headers' => ['x-seekmodo-tenant' => 'other-tenant']]);
check($r['status'] === 401 && $r['body']['error'] === 'tenant_mismatch' && $calls === [], 'another tenant is refused');

$r = $send(['action' => 'full', 'ts' => $now - IndexTrigger::MAX_SKEW_S]);
check($r['status'] === 202, 'a request exactly MAX_SKEW_S old is accepted');
$calls = [];
$r = $send(['action' => 'full', 'ts' => $now - IndexTrigger::MAX_SKEW_S - 1]);
check($r['status'] === 401 && $r['body']['error'] === 'stale_request' && $calls === [], 'an older request is refused');
$r = $send(['action' => 'full', 'ts' => $now + IndexTrigger::MAX_SKEW_S + 1]);
check($r['status'] === 401, 'a request from the future is refused');

$r = $send(['action' => 'reindex_everything', 'ts' => $now]);
check($r['status'] === 400 && $calls === [], 'unknown actions are refused');

$r = $send(['action' => 'full', 'ts' => $now], ['method' => 'GET']);
check($r['status'] === 405, 'GET is refused');

$r = IndexTrigger::handle('POST', '{}', [], '', '', $fork, $now);
check($r['status'] === 503 && $r['body']['error'] === 'not_paired', 'an unpaired store refuses');

$calls = [];
$r = $send(['action' => 'full', 'ts' => $now + 10], ['fork' => static fn (): array => ['forked' => false, 'err' => 'shell_exec disabled in php.ini']]);
check($r['status'] === 503 && $r['body']['detail'] === 'shell_exec disabled in php.ini', 'a fork failure reports why');
$r = $send(['action' => 'full', 'ts' => $now + 10]);
check($r['status'] === 202 && empty($r['body']['deduplicated']) && $calls === [['numinix_seekmodo_push_catalog.php', []]], 'a failed fork releases the replay claim so the gateway retry can run');

// --- Encapsulated CLI contract ----------------------------------------------

// Pre-v1.3.115 installers copied CLI scripts into the web root, where a
// missing include could accidentally expose them. The Plugins Library
// build keeps the scripts inside zc_plugins and protects every one with
// an unconditional CLI guard. The installer must not recreate root shims.
foreach (['numinix_seekmodo_push_catalog.php', 'numinix_seekmodo_index_delta.php'] as $s) {
    $src = (string) file_get_contents("$tree/catalog/$s");
    check(strpos($src, 'numinix_seekmodo_require_cli') !== false || strpos($src, "PHP_SAPI !== 'cli'") !== false, "$s has a CLI-only guard");
    check(strpos($src, 'NUMINIX_SEEKMODO_ENCAPSULATED_ENDPOINT') === false, "$s is a CLI script, not an encapsulated web endpoint");
}
$cronRenderer = (string) file_get_contents("$tree/catalog/tools/render_indexer_cron.php");
check(strpos($cronRenderer, "PHP_SAPI !== 'cli'") !== false, 'render_indexer_cron.php has an unconditional CLI-only fallback');
$installer = (string) file_get_contents("$tree/Installer/ScriptedInstaller.php");
check(strpos($installer, 'copy(') === false, 'installer does not copy endpoint or CLI files outside zc_plugins');
check(strpos($installer, 'numinix_seekmodo_reconcile_cron.php') !== false, 'installer cleans legacy cron shim copies when marker-owned');

// --- Catalog Sync health row ------------------------------------------------

$h = 3600;
$notice = "Seekmodo has not triggered a catalog push on this store yet. Until it does, add these lines with cPanel Cron Jobs or `crontab -e`:\n"
    . "# numinix-seekmodo-managed: full_push indexer_schedule=daily offset=7\n"
    . "18 3 * * * cd /home/s/public_html && /usr/bin/php /home/s/public_html/numinix_seekmodo_push_catalog.php >>/tmp/i.log 2>&1\n";

$row = AdminApi::catalogSyncCheck(true, 'daily', $now - 3 * $h, $now - 600, '', $now);
check($row['status'] === 'ok' && strpos($row['detail'], 'Seekmodo schedules pushes') !== false, 'fresh + triggered is ok and credits Seekmodo');

$row = AdminApi::catalogSyncCheck(true, 'daily', $now - 27 * $h, 0, $notice, $now);
check($row['status'] === 'warn', 'a 27-hour-old push with no trigger warns');
check(strpos($row['detail'], '18 3 * * * cd /home/s/public_html') !== false, 'the warning shows the cron line');
check(strpos($row['detail'], 'cPanel Cron Jobs') === false, 'the warning does not repeat the notice sentence as a cron line');

$row = AdminApi::catalogSyncCheck(true, 'daily', $now - 27 * $h, $now - 600, '', $now);
check($row['status'] === 'warn' && strpos($row['detail'], 'did not finish') !== false, 'triggered but stale points at the indexer log');

$row = AdminApi::catalogSyncCheck(true, 'manual', $now - 30 * 86400, 0, '', $now);
check($row['status'] === 'ok', 'a manual schedule does not warn about age');

echo "OK: index trigger, root hand-off and catalog sync checks\n";
