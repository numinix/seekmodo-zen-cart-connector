<?php
/**
 * Regression for two gateway transport rules in Client.php:
 *
 *   A. A cURL timeout (errno 28) is a slow answer from a gateway that is
 *      up. It records a normal breaker failure but must NOT call
 *      markOriginOutage(), which opens the breaker for 300 s and sends
 *      every shopper to native search. Other transport errors, status 0
 *      and 5xx still mark the outage.
 *   H. Server-to-server calls go to direct.mcp.seekmodo.com instead of
 *      the Cloudflare-proxied mcp.seekmodo.com. Only that exact host is
 *      rewritten; browser, discovery and CSP URLs keep the public host.
 *
 * Checks the highest zc_plugins/Seekmodo/v1.3.x tree. The timeout case
 * makes a real cURL call to a local socket that never answers.
 *
 *     php tests/test_gateway_timeout_direct_host.php
 */
declare(strict_types=1);

$base = dirname(__DIR__) . '/zc_plugins/Seekmodo';
$best = null;
$bestKey = [-1, -1, -1];
foreach (glob($base . '/v1.3.*', GLOB_ONLYDIR) ?: [] as $dir) {
    if (!preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', basename($dir), $m)) {
        continue;
    }
    $key = [(int) $m[1], (int) $m[2], (int) $m[3]];
    if ($key > $bestKey) {
        $bestKey = $key;
        $best = $dir;
    }
}
if ($best === null) {
    fwrite(STDERR, "No zc_plugins/Seekmodo/v1.3.* directory found\n");
    exit(1);
}

$lib = $best . '/catalog/includes/library/Numinix/Seekmodo';
require_once $lib . '/CircuitBreakerStore.php';
require_once $lib . '/ApcuCircuitBreakerStore.php';
require_once $lib . '/Client.php';

/** Records every breaker write; markOriginOutage() records threshold 1 / 300 s. */
final class RecordingBreaker implements \Numinix\Seekmodo\CircuitBreakerStore
{
    /** @var list<array{ok:bool,threshold:int,cooldown:int}> */
    public array $records = [];

    public function state(string $key, int $cooldownSeconds): array
    {
        return ['open' => false, 'opened_at' => 0, 'failures' => 0];
    }

    public function record(string $key, bool $ok, int $threshold, int $cooldownSeconds): void
    {
        $this->records[] = ['ok' => $ok, 'threshold' => $threshold, 'cooldown' => $cooldownSeconds];
    }

    public function outageMarked(): bool
    {
        foreach ($this->records as $r) {
            if (!$r['ok'] && $r['threshold'] === 1 && $r['cooldown'] === 300) {
                return true;
            }
        }
        return false;
    }

    public function normalFailures(): int
    {
        $n = 0;
        foreach ($this->records as $r) {
            if (!$r['ok'] && $r['threshold'] === 5) {
                $n++;
            }
        }
        return $n;
    }
}

/** @return array{0:RecordingBreaker,1:list<array>} */
function run_search_against(string $url): array
{
    $breaker = new RecordingBreaker();
    $logs = [];
    $client = new \Numinix\Seekmodo\Client(
        $url,
        'test-tenant',
        str_repeat('a', 64),
        \Numinix\Seekmodo\Client::MODE_ENFORCE,
        200,
        false,
        $breaker,
        static function (string $level, string $msg, array $ctx) use (&$logs): void {
            $logs[] = ['msg' => $msg, 'ctx' => $ctx];
        }
    );
    $resp = $client->search(['keyword' => 'anchor']);
    if ($resp !== null) {
        $logs[] = ['msg' => 'unexpected_success', 'ctx' => []];
    }
    return [$breaker, $logs];
}

function curl_errno_logged(array $logs): ?int
{
    foreach ($logs as $l) {
        if ($l['msg'] === 'transport_failure') {
            return (int) ($l['ctx']['curl_errno'] ?? -1);
        }
    }
    return null;
}

$checks = [];

// ---- A: classification -------------------------------------------------
$classify = new \ReflectionMethod(\Numinix\Seekmodo\Client::class, 'isOriginOutageFailure');
$classify->setAccessible(true);
$checks['A: errno 28 (timeout) is not an outage'] = $classify->invoke(null, 28, 0) === false;
$checks['A: errno 7 (connect refused) is an outage'] = $classify->invoke(null, 7, 0) === true;
$checks['A: errno 6 (DNS failure) is an outage'] = $classify->invoke(null, 6, 0) === true;
$checks['A: status 0 without errno is an outage'] = $classify->invoke(null, 0, 0) === true;
$checks['A: 502 is an outage'] = $classify->invoke(null, 0, 502) === true;
$checks['A: 429 is not an outage'] = $classify->invoke(null, 0, 429) === false;

// ---- A: real cURL calls ------------------------------------------------
if (function_exists('curl_init')) {
    // Listening socket that never accepts: TCP connect completes from the
    // backlog, then no response arrives, so cURL hits CURLOPT_TIMEOUT_MS.
    $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($server === false) {
        $checks['A: local test socket opened'] = false;
    } else {
        $addr = (string) stream_socket_get_name($server, false);
        [$breaker, $logs] = run_search_against('http://' . $addr);
        $errnoSeen = curl_errno_logged($logs);
        $checks['A: live slow gateway fails with cURL errno 28 (got ' . var_export($errnoSeen, true) . ')']
            = $errnoSeen === 28;
        $checks['A: timeout records one normal breaker failure'] = $breaker->normalFailures() === 1;
        $checks['A: timeout does not call markOriginOutage()'] = !$breaker->outageMarked();
        fclose($server);
    }

    // Unsupported scheme fails inside cURL with a non-timeout errno.
    [$breaker, $logs] = run_search_against('seekmodo-bogus://127.0.0.1');
    $errnoSeen = curl_errno_logged($logs);
    $checks['A: live transport error has a non-28 errno (got ' . var_export($errnoSeen, true) . ')']
        = $errnoSeen !== null && $errnoSeen !== 0 && $errnoSeen !== 28;
    $checks['A: transport error still calls markOriginOutage()'] = $breaker->outageMarked();
} else {
    echo "  SKIP live cURL cases (ext-curl not loaded)\n";
}

// ---- H: host rewrite ---------------------------------------------------
$cases = [
    'https://mcp.seekmodo.com'               => 'https://direct.mcp.seekmodo.com',
    'https://mcp.seekmodo.com/'              => 'https://direct.mcp.seekmodo.com',
    ' HTTPS://MCP.Seekmodo.com '             => 'HTTPS://direct.mcp.seekmodo.com',
    'https://mcp.seekmodo.com:443/base'      => 'https://direct.mcp.seekmodo.com:443/base',
    'https://direct.mcp.seekmodo.com'        => 'https://direct.mcp.seekmodo.com',
    'https://redline-001.mcp.seekmodo.com'   => 'https://redline-001.mcp.seekmodo.com',
    'https://mcp.seekmodo.com.example.test'  => 'https://mcp.seekmodo.com.example.test',
    'https://staging-mcp.seekmodo.com'       => 'https://staging-mcp.seekmodo.com',
    'http://localhost:8080'                  => 'http://localhost:8080',
    ''                                       => '',
];
foreach ($cases as $in => $want) {
    $got = \Numinix\Seekmodo\Client::serverGatewayUrl($in);
    $checks['H: serverGatewayUrl(' . var_export($in, true) . ') = ' . var_export($want, true)
        . ($got === $want ? '' : ' (got ' . var_export($got, true) . ')')] = $got === $want;
}

// fromConfiguration() hands the direct host to the HTTP client.
define('NUMINIX_SEEKMODO_URL', 'https://mcp.seekmodo.com');
define('NUMINIX_SEEKMODO_TENANT_ID', 'test-tenant');
define('NUMINIX_SEEKMODO_SHARED_SECRET', str_repeat('b', 64));
define('NUMINIX_SEEKMODO_MODE', 'enforce');
$client = \Numinix\Seekmodo\Client::fromConfiguration();
$urlProp = new \ReflectionProperty(\Numinix\Seekmodo\Client::class, 'url');
$urlProp->setAccessible(true);
$checks['H: fromConfiguration() uses direct.mcp.seekmodo.com']
    = $client !== null && $urlProp->getValue($client) === 'https://direct.mcp.seekmodo.com';

// Server-side call sites use the helper; public-host surfaces do not.
$read = static fn (string $rel): string => (string) @file_get_contents($best . '/' . $rel);
// v1.3.115 removed the remote-settings channel, the dormant bot-check
// client and the .well-known writer; they must stay absent.
$removedSites = [
    'catalog/includes/library/Numinix/Seekmodo/RemoteConfig.php',
    'catalog/includes/functions/numinix_bot_check_client.php',
    'catalog/includes/library/Numinix/Seekmodo/WellKnownWriter.php',
    'catalog/includes/library/Numinix/Seekmodo/UpdateClient.php',
    'catalog/includes/library/Numinix/Seekmodo/UpdateApplier.php',
];
foreach ($removedSites as $rel) {
    $checks['H: ' . basename($rel) . ' removed from the plugin tree']
        = !is_file($best . '/' . $rel);
}
$serverSites = [
    'catalog/includes/library/Numinix/Seekmodo/AdminApi.php',
    'catalog/numinix_seekmodo_push_restock.php',
];
foreach ($serverSites as $rel) {
    $checks['H: ' . basename($rel) . ' uses serverGatewayUrl()'] = str_contains($read($rel), 'serverGatewayUrl(');
}
$publicSites = [
    'catalog/includes/classes/observers/NuminixSeekmodoSuggestObserver.php',
    'catalog/includes/classes/observers/NuminixSeekmodoMcpDiscoveryObserver.php',
    'catalog/includes/init_includes/init_numinix_seekmodo_well_known.php',
    'catalog/includes/library/Numinix/Seekmodo/Pairing.php',
    'INSTALL/csp_seekmodo.php',
    'admin/numinix_seekmodo_connect.php',
    'catalog/numinix_seekmodo_pair_callback.php',
];
foreach ($publicSites as $rel) {
    $src = $read($rel);
    $checks['H: ' . basename($rel) . ' keeps the public host'] = $src !== ''
        && !str_contains($src, 'serverGatewayUrl(')
        && !str_contains($src, 'direct.mcp.seekmodo.com');
}

$failed = 0;
foreach ($checks as $label => $ok) {
    echo ($ok ? '  PASS ' : '  FAIL ') . $label . "\n";
    if (!$ok) {
        $failed++;
    }
}
echo 'test_gateway_timeout_direct_host (' . basename($best) . "): {$failed} failure(s).\n";
exit($failed === 0 ? 0 : 1);
