<?php
declare(strict_types=1);

/**
 * Installation-local APCu key regressions.
 *
 * zctest runs many independent fixture vhosts through the same cPanel user /
 * PHP-FPM pool. That exposed a real shared-hosting defect: fixed APCu keys
 * let one installation's gateway outage, promotion counters, throttles, and
 * local caches leak into every other installation in the pool. These tests
 * pin both the scope primitive and its use at the reliability-critical
 * call sites. Pairing-dependent values such as tenant id and gateway URL
 * are deliberately not part of the scope: they change during the first-pair
 * request, while the installation's filesystem/database identity does not.
 */

$errors = 0;
$passed = 0;
function scopeCheck(bool $ok, string $label): void
{
    global $errors, $passed;
    if ($ok) {
        $passed++;
        echo "PASS: {$label}\n";
        return;
    }
    $errors++;
    echo "FAIL: {$label}\n";
}

$root = dirname(__DIR__);
$tree = $root . '/zc_plugins/Seekmodo/v1.6.0';
$scopeFile = $tree . '/catalog/includes/library/Numinix/Seekmodo/InstallationScope.php';
$clientFile = $tree . '/catalog/includes/library/Numinix/Seekmodo/Client.php';

scopeCheck(is_file($scopeFile), 'InstallationScope helper exists');

/**
 * Run one tiny PHP process with a distinct installation shape. Constants
 * cannot be redefined inside this test process, so each case gets a child.
 *
 * @return array<string,string>|null
 */
function scopedClientKeys(string $tenant, string $gateway, string $catalog, string $database = 'zctest_store_a', string $dbPrefix = 'zc_', string $dbServer = 'localhost'): ?array
{
    $tree = dirname(__DIR__) . '/zc_plugins/Seekmodo/v1.6.0';
    $script = sys_get_temp_dir() . '/sm-scope-' . bin2hex(random_bytes(6)) . '.php';
    $code = "<?php\n"
        . "define('NUMINIX_SEEKMODO_TENANT_ID', " . var_export($tenant, true) . ");\n"
        . "define('NUMINIX_SEEKMODO_URL', " . var_export($gateway, true) . ");\n"
        . "define('DIR_FS_CATALOG', " . var_export($catalog, true) . ");\n"
        . "define('DB_SERVER', " . var_export($dbServer, true) . ");\n"
        . "define('DB_DATABASE', " . var_export($database, true) . ");\n"
        . "define('DB_PREFIX', " . var_export($dbPrefix, true) . ");\n"
        . "require " . var_export($tree . '/catalog/includes/library/Numinix/Seekmodo/Client.php', true) . ";\n"
        . "\$out = [];\n"
        . "foreach (['circuitKey', 'outageKey', 'subscriptionKey', 'overQuotaKey'] as \$method) {\n"
        . "    \$rm = new ReflectionMethod(\Numinix\Seekmodo\Client::class, \$method);\n"
        . "    \$rm->setAccessible(true);\n"
        . "    \$out[\$method] = \$rm->invoke(null);\n"
        . "}\n"
        . "require " . var_export($tree . '/catalog/includes/functions/numinix_seekmodo_log_lib.php', true) . ";\n"
        . "\$out['procedural'] = numinix_seekmodo_installation_cache_key('numinix.seekmodo.rerank_reindex_check');\n"
        . "echo json_encode(\$out);\n";
    if (@file_put_contents($script, $code) === false) {
        return null;
    }
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1';
    $raw = shell_exec($cmd);
    @unlink($script);
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    $decoded = json_decode(trim($raw), true);
    return is_array($decoded) ? $decoded : null;
}

$baseA = scopedClientKeys('zctest-sm', 'https://zc211-php82.example.test/capture.php', '/home/zctest/store-a');
$baseARepeat = scopedClientKeys('zctest-sm', 'https://zc211-php82.example.test/capture.php', '/home/zctest/store-a');
$otherPath = scopedClientKeys('zctest-sm', 'https://zc211-php82.example.test/capture.php', '/home/zctest/store-b');
$otherDatabase = scopedClientKeys('zctest-sm', 'https://zc211-php82.example.test/capture.php', '/home/zctest/store-a', 'zctest_store_b');
$otherDbServer = scopedClientKeys('zctest-sm', 'https://zc211-php82.example.test/capture.php', '/home/zctest/store-a', 'zctest_store_a', 'zc_', 'db-server-2');
$otherPrefix = scopedClientKeys('zctest-sm', 'https://zc211-php82.example.test/capture.php', '/home/zctest/store-a', 'zctest_store_a', 'alt_');
$afterPairTenant = scopedClientKeys('paired-tenant', 'https://zc211-php82.example.test/capture.php', '/home/zctest/store-a');
$otherGateway = scopedClientKeys('zctest-sm', 'https://other-gateway.example.test/capture.php', '/home/zctest/store-a');

scopeCheck(is_array($baseA) && isset($baseA['circuitKey']), 'client scope probe executes in a child PHP process');
if (is_array($baseA) && is_array($baseARepeat) && is_array($otherPath) && is_array($otherDatabase) && is_array($otherDbServer) && is_array($otherPrefix) && is_array($afterPairTenant) && is_array($otherGateway)) {
    foreach (['circuitKey', 'outageKey', 'subscriptionKey', 'overQuotaKey', 'procedural'] as $keyName) {
        scopeCheck($baseA[$keyName] === $baseARepeat[$keyName], $keyName . ' is stable for the same installation');
        scopeCheck($baseA[$keyName] !== $otherPath[$keyName], $keyName . ' changes for a second catalog path on the same pool');
        scopeCheck($baseA[$keyName] !== $otherDatabase[$keyName], $keyName . ' changes for a second database using the same files');
        scopeCheck($baseA[$keyName] === $otherDbServer[$keyName], $keyName . ' remains stable when the database host representation changes');
        scopeCheck($baseA[$keyName] !== $otherPrefix[$keyName], $keyName . ' changes for a second table prefix in the same database');
        scopeCheck($baseA[$keyName] === $afterPairTenant[$keyName], $keyName . ' remains stable when pairing fills in the tenant id');
        scopeCheck($baseA[$keyName] === $otherGateway[$keyName], $keyName . ' remains stable when the gateway URL setting changes');
        scopeCheck(preg_match('/\.[a-f0-9]{32}$/', $baseA[$keyName]) === 1, $keyName . ' carries a 32-character scope hash');
        scopeCheck(
            strpos($baseA[$keyName], 'zctest-sm') === false
                && strpos($baseA[$keyName], 'store-a') === false
                && strpos($baseA[$keyName], 'zctest_store_a') === false,
            $keyName . ' does not expose tenant, path, or database plaintext'
        );
    }
    scopeCheck(strpos($baseA['outageKey'], 'numinix.seekmodo.gateway_outage.') === 0, 'outage key keeps its readable base plus scope suffix');
    scopeCheck(strpos($baseA['procedural'], 'numinix.seekmodo.rerank_reindex_check.') === 0, 'procedural helper keeps its readable base plus scope suffix');
}

$client = (string) file_get_contents($clientFile);
scopeCheck(strpos($client, 'breaker->state(self::circuitKey()') !== false, 'circuit breaker state lookup uses the scoped key');
scopeCheck(strpos($client, 'apcu_fetch(self::outageKey()') !== false, 'gateway outage reads use the scoped key');
scopeCheck(strpos($client, 'cacheGet(self::subscriptionKey())') !== false, 'subscription state reads use the scoped key');
scopeCheck(strpos($client, 'cacheGet(self::overQuotaKey())') !== false, 'over-quota state reads use the scoped key');
scopeCheck(strpos($client, 'breaker->state(self::CIRCUIT_KEY') === false, 'circuit breaker no longer reads the fixed global key');
scopeCheck(strpos($client, 'apcu_fetch(self::OUTAGE_KEY') === false, 'gateway outage no longer reads the fixed global key');

$promotion = (string) file_get_contents($tree . '/catalog/includes/library/Numinix/Seekmodo/PromotionStore.php');
scopeCheck(strpos($promotion, 'apcu_inc($this->apcuKey(self::KEY_OBSERVED)') !== false, 'promotion observed counter is installation-scoped');
scopeCheck(strpos($promotion, 'apcu_fetch($this->apcuKey(self::KEY_ERRORS)') !== false, 'promotion error counter is installation-scoped');
scopeCheck(strpos($promotion, 'apcu_fetch(self::KEY_OBSERVED)') === false, 'promotion counters no longer read fixed global APCu keys');
scopeCheck(strpos($promotion, 'InstallationScope::key($key)') !== false, 'APCu-less promotion fallback filenames are installation-scoped');

$pairing = (string) file_get_contents($tree . '/catalog/includes/library/Numinix/Seekmodo/Pairing.php');
scopeCheck(strpos($pairing, 'apcu_fetch(self::firstPushThrottleKey()') !== false, 'first-push throttle reads are installation-scoped');
scopeCheck(strpos($pairing, 'apcu_fetch(self::FIRST_PUSH_THROTTLE_KEY') === false, 'first-push throttle no longer reads the fixed global key');

$indexTrigger = (string) file_get_contents($tree . '/catalog/includes/library/Numinix/Seekmodo/IndexTrigger.php');
scopeCheck(substr_count($indexTrigger, "InstallationScope::key('seekmodo_index_trigger_replay_'") === 2, 'signed index-trigger replay claims are installation-scoped');

$chatbotReplay = (string) file_get_contents($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/functions/seekmodo_ai_chatbot_replay_guard.php');
scopeCheck(strpos($chatbotReplay, "seekmodo_ai_chatbot_installation_cache_key('sm_ai_inbox_replay_'") !== false, 'chatbot inbox replay claims are installation-scoped');
scopeCheck(strpos($chatbotReplay, "\$cacheKey = 'sm_ai_inbox_replay_'") === false, 'chatbot inbox replay no longer uses the fixed global key');

$suggestObserver = (string) file_get_contents($tree . '/catalog/includes/classes/observers/NuminixSeekmodoSuggestObserver.php');
scopeCheck(strpos($suggestObserver, 'InstallationScope::key($cacheKey)') !== false, 'browser-token cache is installation-scoped');
scopeCheck(strpos($suggestObserver, 'apcu_fetch($cacheKey') !== false && strpos($suggestObserver, 'apcu_store($cacheKey') !== false, 'browser-token cache uses the scoped key variable');

$serviceRegistration = (string) file_get_contents($tree . '/catalog/includes/library/Numinix/Seekmodo/ServiceEndpointRegistration.php');
scopeCheck(substr_count($serviceRegistration, 'InstallationScope::key(self::STATE_CACHE_KEY)') === 2, 'service endpoint registration APCu/file state is installation-scoped');
scopeCheck(strpos($serviceRegistration, 'InstallationScope::scopeHash()') !== false, 'service endpoint registration fallback filename is installation-scoped');
scopeCheck(strpos($serviceRegistration, 'apcu_fetch(self::STATE_CACHE_KEY') === false && strpos($serviceRegistration, 'apcu_store(self::STATE_CACHE_KEY') === false, 'service endpoint registration does not use a fixed global APCu key');

$proceduralExpectations = [
    'numinix_seekmodo_indexer_lib.php' => ['numinix.seekmodo.rerank_reindex_check'],
    'numinix_seekmodo_category_redirect_lib.php' => ['numinix_seekmodo_catredir:', 'numinix_seekmodo_catlist:'],
    'numinix_seekmodo_events_lib.php' => ['seekmodo_zc_atc_sp_', 'seekmodo_zc_atc_sess_', 'seekmodo_zc_atc_ip_'],
    'numinix_seekmodo_redirect_lib.php' => ['sm_redirect_rules_v1'],
    'numinix_seekmodo_search_lib.php' => ['sm_search_v6:'],
];
foreach ($proceduralExpectations as $file => $needles) {
    $src = (string) file_get_contents($tree . '/catalog/includes/functions/' . $file);
    foreach ($needles as $needle) {
        scopeCheck(strpos($src, 'numinix_seekmodo_installation_cache_key(\'' . $needle) !== false, $file . ' scopes ' . $needle);
    }
}

// A JWKS document is global public key material keyed by its URL+kid, so it
// intentionally remains shareable. Everything above is installation-local.
$pairingJwksPos = strpos($pairing, "'seekmodo:jwk:'");
scopeCheck($pairingJwksPos !== false, 'JWKS cache remains keyed by public URL/kid rather than tenant state');

echo "\nPassed {$passed}; failed {$errors}\n";
exit($errors === 0 ? 0 : 1);
