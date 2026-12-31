<?php
/**
 * Test-only Seekmodo gateway stand-in copied into a disposable zctest fixture.
 *
 * This file is never shipped in the plugin artifact (zctest/ is excluded).
 * moderation_gateway_setup.php replaces __ZCTEST_TOKEN__ with a per-run token
 * before copying it to the fixture root as zctest_sm_capture.php.
 */

$stateDir = __DIR__ . '/cache/zctest-sm';
$token = '__ZCTEST_TOKEN__';
$secret = 'zctest-sm-secret';

function zctest_sm_json($payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function zctest_sm_read_captures(string $stateDir): array
{
    $rows = [];
    foreach (file($stateDir . '/captures.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $rows[] = $decoded;
        }
    }
    return $rows;
}

function zctest_sm_read_fixture_meta(string $stateDir): array
{
    $raw = is_file($stateDir . '/meta.json') ? file_get_contents($stateDir . '/meta.json') : '';
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

function zctest_sm_db(string $root)
{
    require_once $root . '/includes/configure.php';
    $db = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
    if ($db->connect_errno) {
        zctest_sm_json(['ok' => false, 'error' => 'db_connect_failed'], 500);
    }
    return $db;
}

function zctest_sm_update_config($db, string $key, string $value): bool
{
    $table = DB_PREFIX . 'configuration';
    $stmt = $db->prepare("UPDATE {$table} SET configuration_value = ? WHERE configuration_key = ?");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('ss', $value, $key);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        return false;
    }
    $check = $db->prepare("SELECT configuration_value FROM {$table} WHERE configuration_key = ? LIMIT 1");
    if (!$check) {
        return false;
    }
    $check->bind_param('s', $key);
    $check->execute();
    $row = $check->get_result()->fetch_assoc();
    $check->close();
    return is_array($row) && (string) $row['configuration_value'] === $value;
}

function zctest_sm_tail_file(string $path, int $maxBytes = 4096): string
{
    $size = filesize($path);
    if ($size === false || $size <= 0) {
        return '';
    }
    $fh = fopen($path, 'rb');
    if ($fh === false) {
        return '';
    }
    $start = max(0, $size - $maxBytes);
    if ($start > 0) {
        fseek($fh, $start);
    }
    $tail = stream_get_contents($fh);
    fclose($fh);
    return is_string($tail) ? $tail : '';
}

function zctest_sm_scan_logs(string $root): array
{
    $paths = [];
    foreach (glob($root . '/logs/*.log') ?: [] as $path) {
        if (is_file($path)) {
            $paths[$path] = 'logs/' . basename($path);
        }
    }
    foreach ([$root . '/error_log', $root . '/logs/error_log'] as $path) {
        if (is_file($path)) {
            $paths[$path] = strpos($path, '/logs/') !== false ? 'logs/error_log' : 'error_log';
        }
    }
    ksort($paths);
    $out = [];
    foreach ($paths as $path => $relative) {
        $size = filesize($path);
        $out[] = [
            'path' => $relative,
            'size' => $size === false ? null : $size,
            'mtime' => filemtime($path) ?: null,
            'sha1' => is_readable($path) ? sha1_file($path) : null,
            'tail' => is_readable($path) ? zctest_sm_tail_file($path) : '',
        ];
    }
    return $out;
}

if (!is_dir($stateDir)) {
    mkdir($stateDir, 0700, true);
}
if (!is_file($stateDir . '/captures.jsonl')) {
    file_put_contents($stateDir . '/captures.jsonl', '');
}
if (!is_file($stateDir . '/mode')) {
    file_put_contents($stateDir . '/mode', 'ok');
}

if (isset($_GET['token'])) {
    if (!is_string($_GET['token']) || !hash_equals($token, $_GET['token'])) {
        zctest_sm_json(['ok' => false, 'error' => 'forbidden'], 403);
    }

    if (isset($_GET['mode']) && is_string($_GET['mode'])) {
        $mode = preg_replace('/[^a-z0-9]/', '', $_GET['mode']);
        file_put_contents($stateDir . '/mode', $mode);
    }
    if (isset($_GET['clear'])) {
        file_put_contents($stateDir . '/captures.jsonl', '');
    }

    $config = [];
    if (isset($_GET['make_login_customer'])) {
        $loginDb = zctest_sm_db(__DIR__);
        $customersTable = DB_PREFIX . 'customers';
        $email = 'zctest-login@example.test';
        $password = password_hash('zctest-login-password', PASSWORD_DEFAULT);
        $customerId = 0;
        $stmt = $loginDb->prepare("SELECT customers_id FROM {$customersTable} WHERE customers_email_address = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $customerId = (int) ($row['customers_id'] ?? 0);
            $stmt->close();
        }
        if ($customerId > 0) {
            $stmt = $loginDb->prepare("UPDATE {$customersTable} SET customers_password = ?, customers_authorization = 0 WHERE customers_id = ?");
            if ($stmt) {
                $stmt->bind_param('si', $password, $customerId);
                $stmt->execute();
                $stmt->close();
            }
        } else {
            $first = 'Zctest';
            $last = 'Login';
            $telephone = '';
            $stmt = $loginDb->prepare(
                "INSERT INTO {$customersTable} (customers_firstname, customers_lastname, customers_email_address,"
                . " customers_telephone, customers_password, customers_authorization) VALUES (?, ?, ?, ?, ?, 0)"
            );
            if ($stmt) {
                $stmt->bind_param('sssss', $first, $last, $email, $telephone, $password);
                if ($stmt->execute()) {
                    $customerId = (int) $loginDb->insert_id;
                }
                $stmt->close();
            }
        }
        if ($customerId > 0) {
            $addressId = 0;
            $row = $loginDb->query("SELECT customers_default_address_id FROM {$customersTable} WHERE customers_id = {$customerId} LIMIT 1")->fetch_assoc();
            $defaultAddressId = (int) ($row['customers_default_address_id'] ?? 0);
            if ($defaultAddressId > 0) {
                $addressRow = $loginDb->query("SELECT address_book_id FROM " . DB_PREFIX . "address_book WHERE address_book_id = {$defaultAddressId} LIMIT 1")->fetch_assoc();
                $addressId = (int) ($addressRow['address_book_id'] ?? 0);
            }
            if ($addressId <= 0) {
                $stmt = $loginDb->prepare(
                    "INSERT INTO " . DB_PREFIX . "address_book (customers_id, entry_firstname, entry_lastname, entry_street_address,"
                    . " entry_postcode, entry_city, entry_country_id, entry_zone_id) VALUES (?, 'Zctest', 'Login', '1 Test Street', '00000', 'Testville', 223, 18)"
                );
                if ($stmt) {
                    $stmt->bind_param('i', $customerId);
                    if ($stmt->execute()) {
                        $addressId = (int) $loginDb->insert_id;
                    }
                    $stmt->close();
                }
                if ($addressId > 0) {
                    $loginDb->query("UPDATE {$customersTable} SET customers_default_address_id = {$addressId} WHERE customers_id = {$customerId}");
                }
            }
        }
        $config['login_customer'] = $customerId > 0 ? ['id' => $customerId, 'email' => $email] : null;
        $loginDb->close();
    }
    if (isset($_GET['set_mode']) || isset($_GET['set_enhanced']) || isset($_GET['set_default_sort']) || isset($_GET['set_fitment'])) {
        $db = zctest_sm_db(__DIR__);
        if (isset($_GET['set_default_sort']) && is_string($_GET['set_default_sort'])) {
            $sort = $_GET['set_default_sort'];
            $config['default_sort'] = zctest_sm_update_config($db, 'PRODUCT_LISTING_DEFAULT_SORT_ORDER', $sort) ? $sort : null;
        }
        if (isset($_GET['set_mode']) && is_string($_GET['set_mode'])) {
            $mode = strtolower(trim($_GET['set_mode']));
            if (!in_array($mode, ['off', 'shadow', 'enforce'], true)) {
                zctest_sm_json(['ok' => false, 'error' => 'bad_mode'], 400);
            }
            $config['mode'] = zctest_sm_update_config($db, 'NUMINIX_SEEKMODO_MODE', $mode) ? $mode : null;
        }
        if (isset($_GET['set_enhanced']) || isset($_GET['set_fitment'])) {
            $table = DB_PREFIX . 'configuration';
            $row = $db->query("SELECT configuration_value FROM {$table} WHERE configuration_key = 'NUMINIX_SEEKMODO_UI_CONFIG' LIMIT 1");
            $raw = $row && $row->num_rows ? (string) $row->fetch_assoc()['configuration_value'] : '';
            $decoded = $raw !== '' ? json_decode($raw, true) : [];
            if (!is_array($decoded)) {
                $decoded = [];
            }
            if (isset($_GET['set_enhanced'])) {
                $enabled = (string) $_GET['set_enhanced'] === '1';
                if (!isset($decoded['settings']) || !is_array($decoded['settings'])) {
                    $decoded['settings'] = [];
                }
                $decoded['settings']['enhanced_native'] = $enabled;
                $config['enhanced_native'] = $enabled;
            }
            if (isset($_GET['set_fitment'])) {
                $fitmentEnabled = (string) $_GET['set_fitment'] === '1';
                if (!isset($decoded['fitment']) || !is_array($decoded['fitment'])) {
                    $decoded['fitment'] = [];
                }
                $decoded['fitment']['enabled'] = $fitmentEnabled;
                $decoded['fitment']['picker_placement'] = 'header_bar';
                $config['fitment'] = $fitmentEnabled;
            }
            $encoded = json_encode($decoded, JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded) || !zctest_sm_update_config($db, 'NUMINIX_SEEKMODO_UI_CONFIG', $encoded)) {
                if (isset($config['enhanced_native'])) {
                    $config['enhanced_native'] = null;
                }
                if (isset($config['fitment'])) {
                    $config['fitment'] = null;
                }
            }
        }
        $db->close();
    }

    $apcuAction = null;
    if (isset($_GET['poison_apcu']) || isset($_GET['unpoison_apcu'])) {
        $poison = isset($_GET['poison_apcu']);
        $available = function_exists('apcu_store')
            && (bool) ini_get('apc.enabled')
            && (!function_exists('apcu_enabled') || apcu_enabled());
        $apcuAction = [
            'available' => $available,
            'action' => $poison ? 'poison' : 'unpoison',
            'written' => [],
            'deleted' => [],
        ];
        // These are the pre-v1.4.0 fixed global keys. Writing them in this
        // fixture is indistinguishable from another storefront in the same
        // PHP-FPM pool writing them. The shipping connector must ignore the
        // unscoped slots and use installation-local keys instead.
        $legacyValues = [
            'numinix.seekmodo.gateway_outage' => 1,
            'numinix.seekmodo.circuit' => [
                'failures' => 99,
                'opened_at' => time(),
                'window_started_at' => time(),
            ],
            'numinix.seekmodo.subscription_state' => 'cancelled',
            'numinix.seekmodo.over_quota' => '{"code":"trial_expired"}',
            'numinix.seekmodo.first_push_at' => (string) time(),
            'numinix.seekmodo.promotion.observed' => 9999,
            'numinix.seekmodo.promotion.errors' => 9999,
            'numinix.seekmodo.promotion.first_seen' => time(),
            'numinix.seekmodo.promotion.window' => 9999,
            'numinix.seekmodo.promotion.window_at' => time(),
            'numinix.seekmodo.rerank_reindex_check' => time(),
            'numinix.seekmodo.indexer_push_at' => time(),
            'seekmodo:browser_token:zctest-sm' => ['token' => 'zctest-poisoned-token', 'expires_at' => time() + 300],
        ];
        if ($available) {
            foreach ($legacyValues as $legacyKey => $legacyValue) {
                if ($poison) {
                    if (@apcu_store($legacyKey, $legacyValue, 600)) {
                        $apcuAction['written'][] = $legacyKey;
                    }
                } elseif (function_exists('apcu_delete') && @apcu_delete($legacyKey)) {
                    $apcuAction['deleted'][] = $legacyKey;
                }
            }
        }
    }

    zctest_sm_json([
        'ok' => true,
        'mode' => trim((string) file_get_contents($stateDir . '/mode')),
        'config' => $config,
        'apcu' => $apcuAction,
        'fixture' => zctest_sm_read_fixture_meta($stateDir),
        'captures' => zctest_sm_read_captures($stateDir),
        'logs' => isset($_GET['logs']) ? zctest_sm_scan_logs(__DIR__) : null,
    ]);
}

$mode = trim((string) @file_get_contents($stateDir . '/mode'));
$body = (string) file_get_contents('php://input');
$path = isset($_GET['p']) && is_string($_GET['p']) ? (string) $_GET['p'] : '';
$status = $mode === 'error' ? 500 : 200;

file_put_contents($stateDir . '/captures.jsonl', json_encode([
    'at' => microtime(true),
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'path' => $path,
    'tenant' => $_SERVER['HTTP_X_SEEKMODO_TENANT'] ?? '',
    'signature' => $_SERVER['HTTP_X_SEEKMODO_SIGNATURE'] ?? '',
    'timestamp' => $_SERVER['HTTP_X_SEEKMODO_TIMESTAMP'] ?? '',
    'storefront_host' => $_SERVER['HTTP_X_SEEKMODO_STOREFRONT_HOST'] ?? '',
    'body' => $body,
    'mode' => $mode,
    'answered' => $status,
], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);

if ($status !== 200) {
    zctest_sm_json(['error' => 'zctest_gateway_error'], $status);
}

if ($mode === 'slow' && $path === '/v1/suggest') {
    // Hold the answer until the test flips the mode back, but never past the
    // fixture's configured five second hot-path limit. The capture row above
    // is written before this wait, so the test can prove the endpoint really
    // reached the gateway (and had already opened the pre-login session)
    // before logging in. The fixture deliberately uses the maximum supported
    // hot-path timeout: a login on a loaded matrix host can legitimately take
    // longer than the 1.5 second default, and the session regression being
    // tested here must be impossible at every supported timeout.
    $slowDeadline = microtime(true) + 4.0;
    while (microtime(true) < $slowDeadline) {
        clearstatcache(true, $stateDir . '/mode');
        $currentMode = trim((string) @file_get_contents($stateDir . '/mode'));
        if ($currentMode !== 'slow') {
            break;
        }
        usleep(50000);
    }
}

if ($path === '/v1/search') {
    $ids = [];
    $rawIds = is_file($stateDir . '/product_ids.json') ? file_get_contents($stateDir . '/product_ids.json') : '';
    $decodedIds = is_string($rawIds) && $rawIds !== '' ? json_decode($rawIds, true) : null;
    if (is_array($decodedIds)) {
        foreach ($decodedIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
    }
    if ($ids === []) {
        $pid = (int) trim((string) @file_get_contents($stateDir . '/product_id'));
        $ids = [$pid > 0 ? $pid : 34];
    }
    $meta = zctest_sm_read_fixture_meta($stateDir);
    $names = [];
    $prices = [];
    foreach (($meta['products'] ?? []) as $label => $product) {
        if (!is_array($product)) {
            continue;
        }
        $pid = (int) ($product['id'] ?? 0);
        if ($pid > 0) {
            $names[$pid] = (string) ($product['name'] ?? ('zctest search product ' . $pid));
            $prices[$pid] = (float) ($product['price'] ?? 1.0);
        }
    }
    $hits = [];
    foreach ($ids as $pid) {
        $hits[] = [
            'document' => [
                'id' => (string) $pid,
                'products_id' => $pid,
                'name' => $names[$pid] ?? ('zctest search product ' . $pid),
                'price' => $prices[$pid] ?? 1.0,
                'in_stock' => true,
                'purchasable' => true,
            ],
        ];
    }
    zctest_sm_json([
        'results' => [
            'found' => count($hits),
            'hits' => $hits,
        ],
        'meta' => [
            'search_event_id' => 424242,
            'filters' => ['hash' => 'zctest'],
        ],
    ]);
}

if ($path === '/v1/suggest') {
    // The fixture products answer for their own shared word only.
    $products = [];
    $request = json_decode($body, true);
    if (is_array($request) && stripos((string) ($request['q'] ?? ''), 'sortprobe') !== false) {
        $base = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
        foreach ((zctest_sm_read_fixture_meta($stateDir)['products'] ?? []) as $product) {
            $products[] = [
                'id' => (string) $product['id'],
                'name' => (string) $product['name'],
                'price' => (float) $product['price'],
                'currency' => 'USD',
                'url' => $base . '/index.php?main_page=product_info&products_id=' . (int) $product['id'],
                'in_stock' => true,
                'purchasable' => true,
            ];
        }
    }
    zctest_sm_json([
        'keywords' => $products === [] ? [] : [['keyword' => 'sortprobe', 'search_count' => 3]],
        'products' => $products,
        'categories' => [],
        'recent' => [],
        'trending' => [],
        'did_you_mean' => null,
        'meta' => ['surface_id' => 'suggest', 'total' => count($products), 'counts' => ['products' => count($products)], 'search_event_id' => 424243],
    ]);
}

if ($path === '/v1/index') {
    $decoded = json_decode($body, true);
    $docs = [];
    if (is_array($decoded) && isset($decoded['documents']) && is_array($decoded['documents'])) {
        $docs = $decoded['documents'];
    } elseif (is_array($decoded) && count($decoded) > 0 && array_keys($decoded) === range(0, count($decoded) - 1)) {
        $docs = $decoded;
    }
    zctest_sm_json(['upserted' => count($docs), 'failed' => 0]);
}

if ($path === '/v1/catalog.prune') {
    zctest_sm_json(['deleted' => 0, 'scanned' => 0, 'has_more' => false, 'errors' => []]);
}

if ($path === '/v1/events') {
    zctest_sm_json(['ok' => true, 'recorded' => 1]);
}

if ($path === '/v1/tenants/token') {
    zctest_sm_json([
        'token' => 'zctest-browser-token',
        'expires_at' => time() + 300,
        'issued_at' => time(),
        'scope' => 'browser',
        'session_id' => 'zctest',
        'token_type' => 'browser',
    ]);
}

if ($path === '/v1/vehicles.picker.options') {
    $request = json_decode($body, true);
    $year = is_array($request) ? (int) ($request['year'] ?? 0) : 0;
    $make = is_array($request) ? trim((string) ($request['make'] ?? '')) : '';
    if ($year === 0) {
        zctest_sm_json([
            'years' => [
                ['value' => '2007-2008', 'label' => '2007-2008', 'type' => 'range', 'year_start' => 2007, 'year_end' => 2008],
                ['value' => '2007-2012', 'label' => '2007-2012', 'type' => 'range', 'year_start' => 2007, 'year_end' => 2012],
            ],
            'makes' => [],
            'models' => [],
            'engine_codes' => [],
        ]);
    }
    if ($make === '') {
        zctest_sm_json([
            'years' => [],
            'makes' => [['value' => 'Honda', 'label' => 'Honda']],
            'models' => [],
            'engine_codes' => [],
        ]);
    }
    zctest_sm_json([
        'years' => [],
        'makes' => [],
        'models' => [['value' => 'Civic', 'label' => 'Civic', 'seekmodo_vehicle_ids' => [901, 902]]],
        'engine_codes' => [],
    ]);
}

if ($path === '/v1/fitment.resolve') {
    zctest_sm_json([
        'resolved' => true,
        'vehicle' => [
            'vehicle_id' => 901,
            'year' => '2007-2008',
            'make' => 'Honda',
            'model' => 'Civic',
            'label' => '2007-2008 Honda Civic',
            'slug' => 'parts-for-2007-2008-honda-civic',
            'product_count' => 8,
        ],
    ]);
}

if ($path === '/v1/vehicle.taxonomy.lookup') {
    $request = json_decode($body, true);
    $vehicleId = is_array($request) ? (int) ($request['vehicle_id'] ?? 0) : 0;
    $rows = [
        901 => ['vehicle_id' => 901, 'year_start' => 2007, 'year_end' => 2008, 'make_name' => 'Honda', 'model_name' => 'Civic', 'slug' => 'parts-for-2007-2008-honda-civic', 'product_count' => 8],
        902 => ['vehicle_id' => 902, 'year_start' => 2007, 'year_end' => 2012, 'make_name' => 'Honda', 'model_name' => 'Civic', 'slug' => 'parts-for-2007-2012-honda-civic', 'product_count' => 5],
    ];
    zctest_sm_json(isset($rows[$vehicleId])
        ? ['found' => true, 'vehicle' => $rows[$vehicleId]]
        : ['found' => false, 'vehicle' => null]);
}

if (strpos($path, '/v1/restock.') === 0) {
    zctest_sm_json(['ok' => true]);
}

zctest_sm_json(['ok' => true]);
