<?php
/**
 * zctest custom test (remote_php): controlled fixture for the Plugins
 * Library moderation regressions.
 *
 * Runs only inside the disposable zctest fixture. It copies the capture
 * gateway into the fixture root, points the connector at that gateway, and
 * pins three real demo products to deterministic name/price/model/date/
 * sort-order values so SERP ordering assertions are meaningful on every
 * Zen Cart cell.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
$failures = 0;

function zc_mod_check(bool $ok, string $message): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $message . "\n";
    if (!$ok) {
        $failures++;
    }
}

if (!is_file($root . '/includes/configure.php')) {
    zc_mod_check(false, 'fixture configure.php exists');
    exit(1);
}
zc_mod_check(true, 'fixture configure.php exists');

$token = hash('sha256', 'sm|' . (string) $context['run_id'] . '|' . (string) $context['admin_password']);
$stateDir = $root . '/cache/zctest-sm';
if (!is_dir($stateDir) && !mkdir($stateDir, 0700, true)) {
    zc_mod_check(false, 'capture state directory created');
    exit(1);
}
file_put_contents($stateDir . '/mode', 'ok');
file_put_contents($stateDir . '/captures.jsonl', '');
zc_mod_check(is_dir($stateDir), 'capture state directory created');

$templatePath = __DIR__ . '/moderation_capture_endpoint.php';
$template = is_file($templatePath) ? file_get_contents($templatePath) : false;
zc_mod_check(is_string($template) && strpos($template, '__ZCTEST_TOKEN__') !== false, 'capture endpoint template available');
if (!is_string($template)) {
    exit(1);
}
$written = file_put_contents($root . '/zctest_sm_capture.php', str_replace('__ZCTEST_TOKEN__', $token, $template));
zc_mod_check($written !== false && is_file($root . '/zctest_sm_capture.php'), 'capture endpoint written to fixture root');

$parts = parse_url(rtrim((string) $context['base_url'], '/') . '/zctest_sm_capture.php');
$userinfo = '';
if ((string) ($context['basic_user'] ?? '') !== '') {
    $userinfo = rawurlencode((string) $context['basic_user']) . ':' . rawurlencode((string) $context['basic_password']) . '@';
}
$gateway = $parts['scheme'] . '://' . $userinfo . $parts['host']
    . (isset($parts['port']) ? ':' . $parts['port'] : '')
    . $parts['path'] . '?p=';

define('IS_ADMIN_FLAG', false);
require $root . '/includes/configure.php';
$db = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
zc_mod_check(!$db->connect_errno, 'fixture database connection opened');
if ($db->connect_errno) {
    exit(1);
}
$prefix = DB_PREFIX;

function zc_mod_config_set(mysqli $db, string $prefix, string $key, string $value, string $title = 'zctest fixture value'): bool
{
    $table = $prefix . 'configuration';
    $stmt = $db->prepare("SELECT configuration_key FROM {$table} WHERE configuration_key = ? LIMIT 1");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $exists = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($exists) {
        $stmt = $db->prepare("UPDATE {$table} SET configuration_value = ? WHERE configuration_key = ?");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ss', $value, $key);
        $ok = $stmt->execute();
        $stmt->close();
    } else {
        $stmt = $db->prepare(
            "INSERT INTO {$table} (configuration_key, configuration_value, configuration_title,"
            . " configuration_description, configuration_group_id, sort_order, date_added)"
            . " VALUES (?, ?, ?, ?, 6, 1, NOW())"
        );
        if (!$stmt) {
            return false;
        }
        $description = 'Disposable zctest fixture configuration row.';
        $stmt->bind_param('ssss', $key, $value, $title, $description);
        $ok = $stmt->execute();
        $stmt->close();
    }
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

$configValues = [
    'NUMINIX_SEEKMODO_URL' => [$gateway, 'Seekmodo: Gateway URL'],
    'NUMINIX_SEEKMODO_TENANT_ID' => ['zctest-sm', 'Seekmodo: Tenant ID'],
    'NUMINIX_SEEKMODO_SHARED_SECRET' => ['zctest-sm-secret', 'Seekmodo: Shared Secret'],
    'NUMINIX_SEEKMODO_MODE' => ['enforce', 'Seekmodo: Mode'],
    'NUMINIX_SEEKMODO_DEFAULT_MODE' => ['off', 'Seekmodo: Default Mode'],
    'NUMINIX_SEEKMODO_SEARCH_TIMEOUT_MS' => ['5000', 'Seekmodo: Search Timeout (ms)'],
    'NUMINIX_SEEKMODO_LOCKED_DOMAIN' => ['', 'Seekmodo: Locked Domain'],
    'PRODUCT_LISTING_DEFAULT_SORT_ORDER' => ['', 'Product Listing Default Sort Order'],
];
foreach ($configValues as $key => $tuple) {
    zc_mod_check(zc_mod_config_set($db, $prefix, $key, $tuple[0], $tuple[1]), "configuration {$key} set");
}

$productsTable = $prefix . 'products';
$descriptionTable = $prefix . 'products_description';
$specialsTable = $prefix . 'specials';
$result = $db->query(
    "SELECT p.products_id FROM {$productsTable} p"
    . " INNER JOIN {$descriptionTable} pd ON pd.products_id = p.products_id AND pd.language_id = 1"
    . " WHERE p.products_status = 1 AND p.products_type = 1 AND pd.products_name <> ''"
    . " ORDER BY p.products_id ASC LIMIT 3"
);
$chosen = [];
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $chosen[] = (int) $row['products_id'];
    }
}
zc_mod_check(count($chosen) === 3, 'three ordinary active demo products selected');
if (count($chosen) !== 3) {
    exit(1);
}

$specs = [
    'alpha' => [
        'id' => $chosen[0],
        'name' => 'ZCTest Alpha Sortprobe',
        'model' => 'ZCT-SORT-A',
        'price' => '50.0000',
        'date_added' => '2025-12-10 12:00:00',
        'ordered' => 10,
        'sort_order' => 30,
    ],
    'zeta' => [
        'id' => $chosen[1],
        'name' => 'ZCTest Zeta Sortprobe',
        'model' => 'ZCT-SORT-Z',
        'price' => '10.0000',
        'date_added' => '2025-12-20 12:00:00',
        'ordered' => 100,
        'sort_order' => 20,
    ],
    'beta' => [
        'id' => $chosen[2],
        'name' => 'ZCTest Beta Sortprobe',
        'model' => 'ZCT-SORT-B',
        'price' => '20.0000',
        'date_added' => '2025-12-01 12:00:00',
        'ordered' => 1,
        'sort_order' => 10,
    ],
];

foreach ($specs as $label => $spec) {
    $id = (int) $spec['id'];
    $sql = "UPDATE {$productsTable} SET"
        . " products_model = '" . $db->real_escape_string($spec['model']) . "',"
        . " products_price = '" . $db->real_escape_string($spec['price']) . "',"
        . " products_price_sorter = '" . $db->real_escape_string($spec['price']) . "',"
        . " products_date_added = '" . $db->real_escape_string($spec['date_added']) . "',"
        . " products_ordered = " . (int) $spec['ordered'] . ","
        . " products_sort_order = " . (int) $spec['sort_order'] . ","
        . " products_quantity = 50,"
        . " products_status = 1,"
        . " products_last_modified = NOW()"
        . " WHERE products_id = " . $id;
    zc_mod_check((bool) $db->query($sql), "products row {$id} pinned for {$label}");

    $name = $db->real_escape_string($spec['name']);
    $description = $db->real_escape_string('<p>Disposable zctest ordering fixture.</p>');
    $sql = "UPDATE {$descriptionTable} SET products_name = '{$name}', products_description = '{$description}'"
        . " WHERE products_id = " . $id;
    zc_mod_check((bool) $db->query($sql) && $db->affected_rows >= 0, "products_description row {$id} pinned for {$label}");

    zc_mod_check((bool) $db->query("DELETE FROM {$specialsTable} WHERE products_id = " . $id), "specials cleared for product {$id}");
}

$metaProducts = [];
foreach ($specs as $label => $spec) {
    $metaProducts[$label] = [
        'id' => (int) $spec['id'],
        'name' => $spec['name'],
        'model' => $spec['model'],
        'price' => (float) $spec['price'],
        'date_added' => $spec['date_added'],
        'ordered' => (int) $spec['ordered'],
        'sort_order' => (int) $spec['sort_order'],
    ];
}
$relevanceIds = [
    (int) $specs['zeta']['id'],
    (int) $specs['alpha']['id'],
    (int) $specs['beta']['id'],
];
$meta = [
    'keyword' => 'sortprobe',
    'products' => $metaProducts,
    'relevance' => ['zeta', 'alpha', 'beta'],
    'native' => ['beta', 'zeta', 'alpha'],
    'disp_order' => [
        '1' => ['alpha', 'beta', 'zeta'],
        '2' => ['zeta', 'beta', 'alpha'],
        '3' => ['zeta', 'beta', 'alpha'],
        '4' => ['alpha', 'beta', 'zeta'],
        '5' => ['alpha', 'beta', 'zeta'],
        '6' => ['zeta', 'alpha', 'beta'],
        '7' => ['beta', 'alpha', 'zeta'],
        '8' => ['zeta', 'alpha', 'beta'],
        '99' => ['beta', 'zeta', 'alpha'],
    ],
];
zc_mod_check(file_put_contents($stateDir . '/meta.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) !== false, 'fixture metadata written');
zc_mod_check(file_put_contents($stateDir . '/product_ids.json', json_encode($relevanceIds)) !== false, 'gateway relevance product order written');
zc_mod_check(file_put_contents($stateDir . '/product_id', (string) $relevanceIds[0]) !== false, 'legacy gateway product id written');

$ordersTable = $prefix . 'orders';
$ordersProductsTable = $prefix . 'orders_products';
$customersTable = $prefix . 'customers';

$customerInsert = "INSERT INTO {$customersTable}"
    . " (customers_gender, customers_firstname, customers_lastname, customers_email_address, customers_password)"
    . " VALUES ('m', 'ZCTest', 'Restock', 'zctest-restock@example.invalid', 'zctest-not-a-login')";
zc_mod_check((bool) $db->query($customerInsert), 'controlled restock customer inserted');
$restockCustomerId = (int) $db->insert_id;

function zc_mod_insert_restock_order(mysqli $db, string $ordersTable, string $ordersProductsTable, int $customerId, bool $guest, array $spec): int
{
    $name = $guest ? 'ZCTest Guest' : 'ZCTest Restock';
    $email = $guest ? 'zctest-restock-guest@example.invalid' : 'zctest-restock@example.invalid';
    $sql = "INSERT INTO {$ordersTable}"
        . " (customers_id, customers_name, customers_email_address, delivery_name, billing_name, date_purchased,"
        . " orders_status, currency, currency_value, order_total, payment_method, payment_module_code,"
        . " shipping_module_code, language_code)"
        . " VALUES (" . (int) $customerId . ","
        . " '" . $db->real_escape_string($name) . "',"
        . " '" . $db->real_escape_string($email) . "',"
        . " '" . $db->real_escape_string($name) . "',"
        . " '" . $db->real_escape_string($name) . "',"
        . " NOW(), 1, 'USD', 1.000000, 10.0000, 'zctest', 'zctest', 'zctest', 'en')";
    if (!$db->query($sql)) {
        return 0;
    }
    $orderId = (int) $db->insert_id;
    $productId = (int) $spec['id'];
    $model = $db->real_escape_string((string) $spec['model']);
    $productName = $db->real_escape_string((string) $spec['name']);
    $lineSql = "INSERT INTO {$ordersProductsTable}"
        . " (orders_id, products_id, products_model, products_name, products_price, final_price, products_quantity, products_prid)"
        . " VALUES ({$orderId}, {$productId}, '{$model}', '{$productName}', 10.0000, 10.0000, 1, '" . $productId . "')";
    if (!$db->query($lineSql)) {
        return 0;
    }
    return $orderId;
}

$signedOrderId = zc_mod_insert_restock_order($db, $ordersTable, $ordersProductsTable, $restockCustomerId, false, $specs['alpha']);
$guestOrderId = zc_mod_insert_restock_order($db, $ordersTable, $ordersProductsTable, 0, true, $specs['beta']);
zc_mod_check($restockCustomerId > 0 && $signedOrderId > 0, 'controlled signed-in restock order inserted');
zc_mod_check($guestOrderId > 0, 'controlled guest restock order inserted');

$dirtyJson = json_encode([(int) $specs['alpha']['id']]);
zc_mod_check(is_string($dirtyJson) && zc_mod_config_set($db, $prefix, 'NUMINIX_SEEKMODO_DIRTY_PRODUCTS', $dirtyJson, 'Seekmodo dirty products'), 'delta indexer dirty product queued');

foreach (['alpha', 'zeta', 'beta'] as $label) {
    echo "fixture_product {$label}=" . (int) $specs[$label]['id'] . "\n";
}
echo "capture endpoint written: zctest_sm_capture.php\n";
echo "gateway url configured for signed capture traffic\n";
$db->close();
exit($failures === 0 ? 0 : 1);
