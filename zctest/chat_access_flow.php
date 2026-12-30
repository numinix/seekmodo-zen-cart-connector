<?php
/**
 * zctest custom test (remote_php): each shopper reaches only their own records.
 *
 * Sends real chat and portal-token requests to the fixture store as each kind
 * of shopper. Only two outside services are replaced: the AI provider, whose
 * stand-in calls the tool the message names and replies with that tool's
 * result, and the MCP server, whose stand-in holds the test orders.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
$base = rtrim((string) $context['base_url'], '/');
$token = bin2hex(random_bytes(16));
$id = bin2hex(random_bytes(6));
$file = 'zctest_chat_access_' . $id . '.php';
$log = $root . '/cache/zctest_chat_access_' . $id . '.jsonl';
$fakeAutoLoader = $root . '/includes/auto_loaders/config.zctest_chat_access_fake.php';
$fakeInit = $root . '/includes/init_includes/zctest_chat_access_fake_adapter.php';

// The MCP stand-in runs as its own local process, out of reach of the
// fixture's basic auth, which would replace the chatbot's own token.
$mcp = <<<'PHP'
<?php
// Returns any order in full, as order.get does, and refuses other lookups.
$rawBody = (string) file_get_contents('php://input');
$call = json_decode($rawBody, true);
$name = (string) ($call['params']['name'] ?? '');
$args = (array) ($call['params']['arguments'] ?? []);
$requestPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
if (strpos($requestPath, '/v1/') === 0) {
    // The same local server also stands in for Seekmodo. It deliberately
    // ignores the vehicle filter in results while the log records the exact
    // filter the chatbot sent, proving chat itself enforces fitment again.
    $body = json_decode($rawBody, true);
    $body = is_array($body) ? $body : [];
    file_put_contents('__LOG__', json_encode(['name' => $requestPath, 'args' => $body]) . "\n", FILE_APPEND | LOCK_EX);
    header('Content-Type: application/json');
    if ($requestPath === '/v1/search') {
        $docs = [
            ['id' => '9101', 'name' => 'Oil Filter - Ford F-150', 'model' => 'ZCTEST-F150', 'price' => 12.99, 'currency' => 'USD', 'url' => '/index.php?main_page=product_info&products_id=9101', 'fits_vehicles' => [5], 'universal_fit' => false],
            ['id' => '9102', 'name' => 'Oil Filter - Toyota Camry', 'model' => 'ZCTEST-CAMRY', 'price' => 12.99, 'currency' => 'USD', 'url' => '/index.php?main_page=product_info&products_id=9102', 'fits_vehicles' => [6], 'universal_fit' => false],
            ['id' => '9103', 'name' => 'Universal Oil Drain Plug Gasket', 'model' => 'ZCTEST-UNIV', 'price' => 2.99, 'currency' => 'USD', 'url' => '/index.php?main_page=product_info&products_id=9103', 'fits_vehicles' => [], 'universal_fit' => true],
        ];
        $mode = is_file('__LOG__.searchmode') ? trim((string) file_get_contents('__LOG__.searchmode')) : 'cloud';
        $hits = [];
        if ($mode !== 'empty') {
            foreach ($docs as $doc) {
                $hits[] = ['document' => $doc];
            }
        }
        echo json_encode(['results' => ['found' => count($hits), 'hits' => $hits]]);
    } elseif ($requestPath === '/v1/policy.search') {
        echo json_encode(['hits' => []]);
    } elseif ($requestPath === '/v1/suggest') {
        echo json_encode(['keywords' => [], 'products' => [], 'categories' => [], 'redirects' => []]);
    } elseif ($requestPath === '/v1/resolve_redirect') {
        echo json_encode(['redirect' => null]);
    } else {
        echo json_encode(['ok' => true]);
    }
    exit;
}
file_put_contents('__LOG__', json_encode(['name' => $name, 'args' => $args]) . "\n", FILE_APPEND | LOCK_EX);
if ((int) ($args['orders_id'] ?? 0) === 700099 || ($name === 'coupon.validate' && ($args['code'] ?? '') === 'ZC-SLOW')) {
    // The test releases this answer only after login completes. The log row
    // above first proves that the chat request reached its tool call, so the
    // endpoint had already opened the pre-login session.
    $release = '__LOG__.release';
    $deadline = microtime(true) + 8;
    while (!is_file($release) && microtime(true) < $deadline) {
        usleep(50000);
    }
}
$orders = json_decode((string) file_get_contents('__LOG__.orders'), true);
$order = $orders[(string) ($args['orders_id'] ?? '')] ?? null;
header('Content-Type: application/json');
$testProducts = [
    ['products_id' => 9101, 'name' => 'Oil Filter - Ford F-150', 'model' => 'ZCTEST-F150', 'price' => 12.99, 'currency' => 'USD', 'url' => '/index.php?main_page=product_info&products_id=9101', 'products_status' => '1'],
    ['products_id' => 9102, 'name' => 'Oil Filter - Toyota Camry', 'model' => 'ZCTEST-CAMRY', 'price' => 12.99, 'currency' => 'USD', 'url' => '/index.php?main_page=product_info&products_id=9102', 'products_status' => '1'],
    ['products_id' => 9103, 'name' => 'Universal Oil Drain Plug Gasket', 'model' => 'ZCTEST-UNIV', 'price' => 2.99, 'currency' => 'USD', 'url' => '/index.php?main_page=product_info&products_id=9103', 'products_status' => '1'],
];
if ($name === 'product.search') {
    $nameFilter = strtolower((string) ($args['name'] ?? ''));
    $terms = array_filter(preg_split('/\s+/', $nameFilter) ?: []);
    $rows = array_values(array_filter($testProducts, static function (array $row) use ($nameFilter, $terms): bool {
        if ($nameFilter === '') {
            return true;
        }
        foreach ($terms as $term) {
            if (stripos((string) $row['name'], $term) !== false || stripos((string) $row['model'], $term) !== false) {
                return true;
            }
        }
        return false;
    }));
    $result = ['structuredContent' => ['products' => $rows]];
} elseif ($name === 'product.get') {
    $pid = (int) ($args['products_id'] ?? 0);
    $row = null;
    foreach ($testProducts as $candidate) {
        if ((int) $candidate['products_id'] === $pid) {
            $row = $candidate;
            break;
        }
    }
    $result = ['structuredContent' => $row === null ? ['product' => null, 'categories' => []] : ['product' => $row + ['canonical_url' => $row['url']], 'categories' => []]];
} elseif ($name === 'product.resolve') {
    $row = null;
    foreach ($testProducts as $candidate) {
        if ((int) ($args['products_id'] ?? 0) === (int) $candidate['products_id'] || strcasecmp((string) ($args['model'] ?? ''), (string) $candidate['model']) === 0) {
            $row = $candidate;
            break;
        }
    }
    $result = ['structuredContent' => $row === null ? ['error' => 'product_not_found'] : ['products_id' => (int) $row['products_id'], 'resolved_by' => isset($args['products_id']) ? 'products_id' : 'model']];
} elseif ($name === 'order.get' && $order !== null) {
    $result = ['structuredContent' => [
        'order' => $order + ['delivery_street_address' => 'zz-private-address', 'cc_number' => 'zz-private-card', 'ip_address' => 'zz-private-ip'],
        'products' => [['orders_products_id' => 1, 'products_name' => 'zz-product-' . $order['orders_id'], 'products_quantity' => 1]],
        'status_history' => [
            ['orders_status_id' => 1, 'customer_notified' => 1, 'comments' => 'zz-sent-comment'],
            ['orders_status_id' => 1, 'customer_notified' => -1, 'comments' => 'zz-private-staff-note'],
        ],
    ]];
} elseif ($name === 'order.get' || strpos($name, 'kip.order.verify') === 0 || strpos($name, 'kip.order.lines') === 0) {
    $result = ['isError' => true, 'content' => [['type' => 'text', 'text' => 'refused']]];
} else {
    $result = ['structuredContent' => ['ok' => true]];
}
echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
PHP;
$endpoint = <<<'PHP'
<?php
namespace {
    if (!hash_equals('__TOKEN__', (string) ($_GET['token'] ?? ''))) {
        http_response_code(403);
        exit;
    }
    $step = (string) ($_GET['step'] ?? '');

    // Limits meant for the public would stop this test's quick requests.
    foreach (['SESSION_RPM', 'SESSION_DAILY', 'GLOBAL_RPM', 'GLOBAL_DAILY'] as $limit) {
        define('SEEKMODO_AI_CHATBOT_RATE_LIMIT_' . $limit, 100000);
    }
    define('SEEKMODO_AI_CHATBOT_ALLOW_ORDER_MUTATIONS', 'true');
    require 'includes/application_top.php';

    if ($step === 'login') {
        foreach (['customer_id', 'COWOA', 'zctest_guest_notifier', 'seekmodo_ai_owned_sessions'] as $key) {
            unset($_SESSION[$key]);
        }
        foreach ((array) json_decode((string) ($_GET['session'] ?? '[]'), true) as $key => $value) {
            $_SESSION[$key] = $value;
        }
        echo 'ok';
        session_write_close();
        exit;
    }

}


namespace {
    if (!empty($_SESSION['zctest_guest_notifier'])) {
        // A checkout that marks its guests the way Zen Cart itself defines.
        $zctestGuest = new class extends base {
            public function __construct()
            {
                $this->attach($this, ['NOTIFY_ZEN_IN_GUEST_CHECKOUT']);
            }

            public function update(&$class, $eventID, $p1, &$inGuestCheckout)
            {
                $inGuestCheckout = true;
            }
        };
    }
    define('SEEKMODO_AI_CHATBOT_ENCAPSULATED_ENDPOINT', true);
    require DIR_FS_CATALOG . 'zc_plugins/SeekmodoAiChatbot/__VERSION__/catalog/'
        . ($step === 'portal' ? 'seekmodo_ai_chatbot_portal_token.php' : 'seekmodo_ai_chat.php');
    exit;
}
PHP;

define('IS_ADMIN_FLAG', false);
require $root . '/includes/configure.php';
$db = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
$table = static fn (string $name): string => DB_PREFIX . $name;

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . ($ok || $detail === '' ? '' : ' got ' . substr($detail, 0, 400)) . "\n";
    $failed += $ok ? 0 : 1;
};

$version = (string) ($db->query("SELECT version FROM {$table('plugin_control')} WHERE unique_key = 'SeekmodoAiChatbot'")->fetch_assoc()['version'] ?? '');
$check('the chatbot is installed', $version !== '');

// Install the deterministic AI adapter through Zen Cart's own auto-loader.
// The access probes above use the local backdoor for controlled session
// setup, but the login race below must run through the real encapsulated
// index.php endpoint. Defining the adapter only in the backdoor process
// would leave that production request on the real provider and make the
// race nondeterministic.
$fakeAdapter = <<<'PHP'
<?php
namespace {
    $zctestLlmDir = DIR_FS_CATALOG . 'zc_plugins/SeekmodoAiChatbot/__VERSION__/catalog/includes/library/SeekmodoAiChatbot/Llm/';
    if (is_file($zctestLlmDir . 'LlmResult.php')) {
        require_once $zctestLlmDir . 'LlmResult.php';
    }
    if (is_file($zctestLlmDir . 'ProviderAdapter.php')) {
        require_once $zctestLlmDir . 'ProviderAdapter.php';
    }
}

namespace SeekmodoAiChatbot\Llm {
    if (!class_exists(OpenAiCompatibleAdapter::class, false)) {
        final class OpenAiCompatibleAdapter implements ProviderAdapter
        {
            public function __construct(string $apiKey, string $baseUrl = '', string $providerName = 'openai')
            {
            }

            public function name(): string
            {
                return 'openai';
            }

            public function chat(string $model, array $messages, array $tools, array $opts = []): LlmResult
            {
                $last = end($messages);
                if (($last['role'] ?? '') === 'tool') {
                    return new LlmResult(['choices' => [['message' => ['content' => (string) $last['content']]]]]);
                }
                $content = (string) ($last['content'] ?? '');
                if ($content === 'zctest_policy_contact_answer') {
                    return new LlmResult(['choices' => [['message' => ['content' => 'Our refund policy allows returns within 30 days of delivery for physical products in their original packaging. To cancel an order, please contact us before the order ships.']]]]);
                }
                if ($content === 'zctest_contact_only_answer') {
                    return new LlmResult(['choices' => [['message' => ['content' => 'I don\'t know. Please contact our support team.']]]]);
                }
                if ($content === 'zctest_fitment_camry_link_answer') {
                    return new LlmResult(['choices' => [['message' => ['content' => '1. [Oil Filter - Toyota Camry](https://store.example/index.php?main_page=product_info&products_id=9102)' . "\n" . 'Price: $12.99']]]]);
                }
                [$name, $arguments] = explode(' ', $content, 2);
                return new LlmResult(['choices' => [['message' => ['content' => '', 'tool_calls' => [
                    ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $arguments]],
                ]]]]]);
            }
        }
    }
}
PHP;
$fakeAutoLoaderWritten = file_put_contents($fakeAutoLoader, <<<'PHP'
<?php
// Test-only deterministic AI adapter for chat-access-flow. Removed by that test.
$autoLoadConfig[89][] = [
    'autoType' => 'init_script',
    'loadFile' => 'zctest_chat_access_fake_adapter.php',
];
PHP
);
$fakeInitWritten = file_put_contents($fakeInit, str_replace('__VERSION__', $version, $fakeAdapter));
$check('the deterministic AI stand-in is registered for production endpoint requests', $fakeAutoLoaderWritten !== false && $fakeInitWritten !== false);

file_put_contents($log . '.php', str_replace('__LOG__', $log, $mcp));
// Linux gives ports from 32768 up to outgoing connections.
$port = random_int(20000, 32767);
$null = ['file', '/dev/null', 'w'];
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $log . '.php'], [1 => $null, 2 => $null], $pipes);
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
});
for ($i = 0; $i < 50 && !($up = @fsockopen('127.0.0.1', $port)); $i++) {
    usleep(100000);
}
$check('the MCP stand-in is running', !empty($up));

$uiRow = $db->query("SELECT configuration_value FROM {$table('configuration')} WHERE configuration_key = 'NUMINIX_SEEKMODO_UI_CONFIG'")->fetch_assoc();
$uiConfig = json_decode((string) ($uiRow['configuration_value'] ?? ''), true);
if (!is_array($uiConfig)) {
    $uiConfig = [];
}
$fitmentConfig = isset($uiConfig['fitment']) && is_array($uiConfig['fitment']) ? $uiConfig['fitment'] : [];
$fitmentConfig['enabled'] = true;
$uiConfig['fitment'] = $fitmentConfig;
$gatewayUrl = 'http://127.0.0.1:' . $port . '/';
$settings = [
    'SEEKMODO_AI_CHATBOT_ENABLED' => 'true',
    'SEEKMODO_AI_CHATBOT_LLM_PROVIDER' => 'openai',
    'SEEKMODO_AI_CHATBOT_API_KEY' => 'zctest',
    'SEEKMODO_AI_CHATBOT_RATE_LIMIT_RPM' => '100000',
    'SEEKMODO_AI_CHATBOT_MCP_URL' => $gatewayUrl,
    'SEEKMODO_AI_CHATBOT_MCP_TOKEN' => 'zctest',
    'SEEKMODO_AI_CHATBOT_SUPPORT_EMAIL' => 'support@example.com',
    'SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET' => 'zctest-secret',
    'SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_ID' => 'zctest-access',
    // Page/search lookups stay in the fixture and answer immediately.
    'SEEKMODO_AI_CHATBOT_SEEKMODO_URL' => $gatewayUrl,
    'NUMINIX_SEEKMODO_MODE' => 'enforce',
    'NUMINIX_SEEKMODO_URL' => $gatewayUrl,
    'NUMINIX_SEEKMODO_TENANT_ID' => 'zctest-access',
    'NUMINIX_SEEKMODO_SHARED_SECRET' => 'zctest-secret',
    'NUMINIX_SEEKMODO_UI_CONFIG' => json_encode($uiConfig),
];
$before = [];
foreach ($settings as $key => $value) {
    $row = $db->query("SELECT configuration_value FROM {$table('configuration')} WHERE configuration_key = '{$key}'")->fetch_assoc();
    $before[$key] = $row['configuration_value'] ?? null;
    if ($row === null) {
        $db->query("INSERT INTO {$table('configuration')} (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, date_added) VALUES ('zctest', '{$key}', '" . $db->real_escape_string($value) . "', 'zctest', 6, NOW())");
    } else {
        $db->query("UPDATE {$table('configuration')} SET configuration_value = '" . $db->real_escape_string($value) . "' WHERE configuration_key = '{$key}'");
    }
}

$customer = static function (string $email) use ($db, $table): int {
    $db->query("INSERT INTO {$table('customers')} (customers_firstname, customers_lastname, customers_email_address, customers_telephone, customers_password) VALUES ('Zctest', 'Access', '{$email}', '', '')");
    return (int) $db->insert_id;
};
$mine = $customer("me-{$id}@example.com");
$other = $customer("other-{$id}@example.com");
$noEmail = $customer('');
$loginEmail = "login-{$id}@example.com";
$loginPassword = 'zctest-login-password';
$loginCustomer = $customer($loginEmail);
$db->query("UPDATE {$table('customers')} SET customers_password = '" . $db->real_escape_string(password_hash($loginPassword, PASSWORD_DEFAULT)) . "' WHERE customers_id = {$loginCustomer}");
$db->query("INSERT INTO {$table('address_book')} (customers_id, entry_firstname, entry_lastname, entry_street_address, entry_postcode, entry_city, entry_country_id, entry_zone_id) VALUES ({$loginCustomer}, 'Zctest', 'Login', '1 Test Street', '00000', 'Testville', 223, 18)");
$loginAddressId = (int) $db->insert_id;
$db->query("UPDATE {$table('customers')} SET customers_default_address_id = {$loginAddressId} WHERE customers_id = {$loginCustomer}");
$orders = [];
foreach ([700001 => $mine, 700002 => $other, 700003 => 0, 700004 => $noEmail] as $ordersId => $owner) {
    $orders[$ordersId] = ['orders_id' => $ordersId, 'customers_id' => $owner, 'orders_status' => 1];
}
file_put_contents($log . '.orders', json_encode($orders));
file_put_contents($log . '.searchmode', 'cloud');
// A synced fitment copy. Vehicle 5 is the selected Ford, vehicle 6 is the
// other vehicle whose part chat must not recommend, and vehicle 0 is universal.
$fitmentTable = $table('seekmodo_fitment');
$db->query('CREATE TABLE IF NOT EXISTS ' . $fitmentTable . ' (product_id INT UNSIGNED NOT NULL, seekmodo_vehicle_id INT UNSIGNED NOT NULL, PRIMARY KEY (product_id, seekmodo_vehicle_id))');
$db->query('INSERT IGNORE INTO ' . $fitmentTable . ' (product_id, seekmodo_vehicle_id) VALUES (9101, 5), (9102, 6), (9103, 0)');
file_put_contents($root . '/' . $file, strtr($endpoint, ['__TOKEN__' => $token, '__LOG__' => $log, '__VERSION__' => $version]));

$cookies = '';
$request = static function (string $step, array $query = [], ?array $body = null) use ($base, $file, $token, $context, &$cookies): array {
    $headers = [];
    $curl = curl_init($base . '/' . $file . '?' . http_build_query(['token' => $token, 'step' => $step] + $query));
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (zctest chat access)',
        CURLOPT_COOKIE => $cookies,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
            if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $line, $match)) {
                $headers[$match[1]] = $match[2];
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    }
    if ((string) ($context['basic_user'] ?? '') !== '') {
        curl_setopt($curl, CURLOPT_USERPWD, $context['basic_user'] . ':' . ($context['basic_password'] ?? ''));
    }
    $raw = (string) curl_exec($curl);
    if ($step === 'login') {
        $cookies = implode('; ', array_map(static fn ($k, $v): string => $k . '=' . $v, array_keys($headers), $headers));
    }
    return ['status' => (int) curl_getinfo($curl, CURLINFO_HTTP_CODE), 'raw' => $raw, 'json' => json_decode($raw, true)];
};
/** Start a new visit as this shopper. */
$as = static function (array $session) use ($request, &$cookies, $check): void {
    $cookies = '';
    $answer = $request('login', ['session' => json_encode($session)]);
    if (trim($answer['raw']) !== 'ok') {
        $check('a test visit starts', false, $answer['raw']);
    }
};
$n = 0;
/** Have the assistant call one tool; returns the tool's own result. */
$tool = static function (string $name, array $arguments) use ($request, $id, &$n): array {
    $answer = $request('chat', [], ['session_id' => "zctest_{$id}_" . ++$n, 'message' => $name . ' ' . json_encode($arguments)]);
    $result = json_decode((string) ($answer['json']['reply'] ?? ''), true);
    return is_array($result) ? $result : ['no_tool_result' => $answer['raw']];
};

// One stored chat for each customer.
$chats = $table('seekmodo_ai_chatbot_chats');
$as(['customer_id' => $mine]);
$tool('mcp_order_lookup', ['orders_id' => 700001]);
$mineChat = "zctest_{$id}_{$n}";
$as(['customer_id' => $other]);
$tool('mcp_order_lookup', ['orders_id' => 700002]);
$otherChat = "zctest_{$id}_{$n}";
$stored = $db->query("SELECT COUNT(*) AS n FROM {$chats} WHERE (session_id = '{$mineChat}' AND customers_id = {$mine}) OR (session_id = '{$otherChat}' AND customers_id = {$other})")->fetch_assoc();
$check('each customer has a stored chat', (int) $stored['n'] === 2, (string) $stored['n']);

// A signed-in customer.
$as(['customer_id' => $mine]);
$own = $tool('mcp_order_lookup', ['orders_id' => 700001]);
$text = json_encode($own);
$check('customer: own order is shown', strpos($text, 'zz-product-700001') !== false && strpos($text, 'zz-sent-comment') !== false, $text);
$check('customer: own order leaves out staff notes and private fields', strpos($text, 'zz-private') === false, $text);
$answers = [];
foreach ([700002 => "another customer's order", 700003 => 'an order without an account', 799999 => 'an unknown order'] as $ordersId => $what) {
    $answers[$what] = json_encode($tool('mcp_order_lookup', ['orders_id' => $ordersId, 'customers_id' => $other, 'customer_email' => "other-{$id}@example.com"]));
    $check("customer: {$what} is refused", strpos($answers[$what], 'order_not_found_for_account') !== false && strpos($answers[$what], 'zz-') === false, $answers[$what]);
}
$check('customer: every refusal reads the same', count(array_unique($answers)) === 1, json_encode($answers));

// Tools that leave the owner check to the server must name the session's customer.
file_put_contents($log, '');
$delivery = ['street_address' => '1 Test St', 'city' => 'Test', 'postcode' => 'A1A 1A1', 'country' => 'Canada'];
$extra = ['orders_id' => 700002, 'customers_id' => $other, 'customer_email' => "other-{$id}@example.com", 'email' => "other-{$id}@example.com",
    'module' => 'flat', 'method' => 'flat', 'reason' => 'zctest', 'confirm' => true, 'confirmed' => true, 'subscribed' => true,
    'old_text' => 'a', 'new_text' => 'b', 'contact_email' => "other-{$id}@example.com", 'quantity' => '5', 'logo_notes' => 'zctest', 'issue_summary' => 'zctest'] + $delivery + ['delivery' => $delivery];
$tools = ['mcp_shipping_upgrade_options', 'mcp_shipping_upgrade_start', 'mcp_shipping_upgrade_status', 'mcp_order_address_change_preview',
    'mcp_order_address_change_start', 'mcp_order_address_change_status', 'mcp_order_cancel_capabilities', 'mcp_order_cancel_request',
    'mcp_order_confirmation_resend', 'mcp_return_request', 'mcp_store_credit_balance', 'mcp_newsletter_set',
    'mcp_bulk_request', 'mcp_warranty_request'];
$reached = [];
$allCalls = static function () use ($log): array {
    return array_map(static fn (string $line): array => json_decode($line, true), file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
};
// The access assertions audit store/MCP tool calls. Seekmodo's own policy
// lookup is expected before every answer and is not store data access.
$calls = static function () use ($allCalls): array {
    return array_values(array_filter($allCalls(), static fn (array $call): bool => strpos((string) ($call['name'] ?? ''), '/v1/') !== 0));
};
foreach ($tools as $name) {
    $seen = count($calls());
    $result = $tool($name, $extra);
    $new = array_slice($calls(), $seen);
    $identity = array_filter($new, static fn (array $c): bool => isset($c['args']['customers_id']) || isset($c['args']['customer_email']));
    $wrong = array_filter($identity, static fn (array $c): bool => (int) ($c['args']['customers_id'] ?? $mine) !== $mine
        || ($c['args']['customer_email'] ?? "me-{$id}@example.com") !== "me-{$id}@example.com");
    $check("customer: {$name} names only the signed-in customer", $identity !== [] && $wrong === [], json_encode([$new, $result]));
}

// Chats and the portal token.
$portal = static function () use ($request): array {
    return $request('portal', [], []);
};
$sessions = static function (array $answer, string $list): array {
    return array_column((array) ($answer['json'][$list] ?? [['session_id' => 'no list']]), 'session_id');
};
foreach (['list_chats' => 'chats', 'list_tickets' => 'tickets'] as $action => $list) {
    $answer = $request('chat', [], ['action' => $action]);
    $found = $sessions($answer, $list);
    $check("customer: {$action} holds own chats only", in_array($mineChat, $found, true) && !in_array($otherChat, $found, true), $answer['raw']);
}
$answer = $request('chat', [], ['action' => 'chat_status', 'session_id' => $otherChat]);
$check("customer: another customer's chat is not opened", ($answer['json'] ?? null) === ['chat_found' => false], $answer['raw']);
foreach (['resolve_chat', 'reopen_chat'] as $action) {
    $answer = $request('chat', [], ['action' => $action, 'session_id' => $otherChat]);
    $check("customer: {$action} refuses another customer's chat", $answer['status'] === 404, $answer['raw']);
}
$answer = $request('chat', [], ['session_id' => $otherChat, 'message' => 'mcp_order_lookup {"orders_id":700001}']);
$check("customer: a message to another customer's chat starts a new one", ($answer['json']['session_id'] ?? $otherChat) !== $otherChat, $answer['raw']);
$answer = $portal();
$check('customer: the portal token is for the own address', ($answer['json']['email'] ?? '') === "me-{$id}@example.com", $answer['raw']);

// Shoppers who are not signed in to an account.
foreach ([
    'visitor' => [],
    'guest checkout with a typed address' => ['customer_id' => $other, 'COWOA' => true],
    'guest checkout marked through Zen Cart' => ['customer_id' => $other, 'zctest_guest_notifier' => true],
    'guest checkout with a shared customer' => ['customer_id' => $noEmail],
] as $who => $session) {
    $as($session);
    $theirs = $who === 'guest checkout with a shared customer' ? 700004 : 700002;
    $result = json_encode($tool('mcp_order_lookup', ['orders_id' => $theirs]));
    $check("{$who}: order details need a login", strpos($result, 'login_required') !== false && strpos($result, 'zz-') === false, $result);
    file_put_contents($log, '');
    foreach (['mcp_order_cancel_request', 'mcp_order_address_change_start', 'mcp_order_confirmation_resend', 'mcp_return_request', 'mcp_store_credit_balance'] as $name) {
        $tool($name, $extra);
    }
    $check("{$who}: no order or account request reaches the store", $calls() === [], json_encode($calls()));
    foreach (['list_chats' => 'chats', 'list_tickets' => 'tickets'] as $action => $list) {
        $answer = $request('chat', [], ['action' => $action]);
        $check("{$who}: {$action} is empty", $sessions($answer, $list) === [], $answer['raw']);
    }
    $answer = $request('chat', [], ['action' => 'chat_status', 'session_id' => $otherChat]);
    $check("{$who}: a customer's chat is not opened", ($answer['json'] ?? null) === ['chat_found' => false], $answer['raw']);
    $answer = $portal();
    $check("{$who}: no portal token", !isset($answer['json']['token']) && in_array($answer['status'], [401, 403], true), $answer['raw']);
}

// The widget asks for the chat's status on every page. Hold that request open
// while the shopper adds a product: the cart must still have it afterwards.
$product = $db->query("SELECT p.products_id FROM {$table('products')} p
    LEFT JOIN {$table('products_attributes')} a ON a.products_id = p.products_id
    WHERE p.products_status = 1 AND p.products_type = 1 AND p.products_price > 0 AND p.products_quantity > 1 AND p.products_quantity_order_min = 1
      AND p.product_is_call = 0 AND p.product_is_free = 0 AND a.products_id IS NULL ORDER BY p.products_id LIMIT 1")->fetch_assoc();
$jar = $log . '.cookies';
$visit = static function (string $query, ?array $body = null) use ($base, $jar, $context) {
    // From 2.2.3 Zen Cart takes cart links from the store's own pages only.
    $curl = curl_init($base . '/index.php?' . $query);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_REFERER => $base . '/', CURLOPT_USERAGENT => 'Mozilla/5.0 (zctest chat access)']);
    if ($body !== null) {
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    }
    if ((string) ($context['basic_user'] ?? '') !== '') {
        curl_setopt($curl, CURLOPT_USERPWD, $context['basic_user'] . ':' . ($context['basic_password'] ?? ''));
    }
    return $curl;
};
$page = static function (string $query) use ($visit): string {
    $curl = $visit($query);
    $html = (string) curl_exec($curl);
    unset($curl);
    return $html;
};
// An empty cart page can name the product too, so look for the cart line.
$inCart = static fn (): bool => preg_match('/<input[^>]*name="products_id\[\]"[^>]*value="' . (int) $product['products_id'] . '"/', $page('main_page=shopping_cart')) === 1;
$page('main_page=index');
$background = curl_multi_init();
$status = $visit('seekmodo_ai_chatbot_endpoint=chat', ['action' => 'chat_status', 'session_id' => "zctest_{$id}_beside"]);
curl_setopt($status, CURLOPT_COOKIEJAR, null);
curl_multi_add_handle($background, $status);
$wait = static function (float $seconds) use ($background, &$running): void {
    for ($end = microtime(true) + $seconds; microtime(true) < $end && $running !== 0;) {
        curl_multi_exec($background, $running);
        usleep(20000);
    }
};
$running = null;
$db->query("LOCK TABLES {$chats} WRITE");
$wait(2);
$check('the chat request is still running', $running === 1);
$page("main_page=index&action=buy_now&products_id={$product['products_id']}");
$held = $inCart();
$wait(0.1);
$check('the product is in the cart while the chat request runs', $held && $running === 1);
$db->query('UNLOCK TABLES');
$wait(30);
$check('the chat request answers', (json_decode((string) curl_multi_getcontent($status), true) ?? null) === ['chat_found' => false], (string) curl_multi_getcontent($status));
$check('a chat request does not undo a change to the cart', $inCart());
// Starting a chat is the one thing the chat adds to the session.
$new = $visit('seekmodo_ai_chatbot_endpoint=chat', ['session_id' => "zctest_{$id}_beside", 'action' => 'decline_offline_ticket']);
curl_exec($new);
unset($new);
$check('starting a chat keeps the cart', $inCart());
@unlink($jar);

// Cookie-accurate browser for overlapping-response tests. Each request sends
// the cookies current when it starts; Set-Cookie is merged only when that
// response finishes. curl's shared cookie-jar file cannot represent that race.
final class ZctestCookieBrowser
{
    private array $cookies = [];
    private string $base;
    private string $auth;

    public function __construct(string $base, string $auth)
    {
        $this->base = rtrim($base, '/') . '/';
        $this->auth = $auth;
    }

    public function cookie(string $name): string
    {
        return (string) ($this->cookies[$name] ?? '');
    }

    public function setCookie(string $name, string $value): void
    {
        $this->cookies[$name] = $value;
    }

    /** @return array{handle: CurlHandle, set_cookies: ArrayObject} */
    public function prepare(string $path, string $method = 'GET', ?string $body = null, string $contentType = '', array $headers = []): array
    {
        $setCookies = new ArrayObject();
        $headerLines = new ArrayObject();
        $cookieHeader = implode('; ', array_map(
            static fn (string $name, string $value): string => $name . '=' . $value,
            array_keys($this->cookies),
            $this->cookies
        ));
        $curl = curl_init($this->base . ltrim($path, '/'));
        $requestHeaders = [];
        foreach ($headers as $name => $value) {
            $requestHeaders[] = $name . ': ' . $value;
        }
        if ($contentType !== '') {
            $requestHeaders[] = 'Content-Type: ' . $contentType;
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (zctest chat access)',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use ($setCookies, $headerLines): int {
                $headerLines[] = trim($line);
                if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $line, $match)) {
                    $setCookies[$match[1]] = $match[2];
                }
                return strlen($line);
            },
        ];
        if ($cookieHeader !== '') {
            $options[CURLOPT_COOKIE] = $cookieHeader;
        }
        if ($method !== 'GET') {
            $options[CURLOPT_CUSTOMREQUEST] = $method;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if ($requestHeaders !== []) {
            $options[CURLOPT_HTTPHEADER] = $requestHeaders;
        }
        if ($this->auth !== '') {
            $options[CURLOPT_USERPWD] = $this->auth;
        }
        curl_setopt_array($curl, $options);
        return ['handle' => $curl, 'set_cookies' => $setCookies, 'header_lines' => $headerLines];
    }

    /** @param array{handle: CurlHandle, set_cookies: ArrayObject} $pending */
    public function finish(array $pending, ?string $raw = null): array
    {
        if ($raw === null) {
            $raw = (string) curl_exec($pending['handle']);
        }
        $sent = [];
        foreach ($pending['set_cookies'] as $name => $value) {
            $this->cookies[$name] = $value;
            $sent[$name] = $value;
        }
        return [
            'status' => (int) curl_getinfo($pending['handle'], CURLINFO_HTTP_CODE),
            'raw' => $raw,
            'json' => json_decode($raw, true),
            'set_cookies' => $sent,
            'header_lines' => array_values(iterator_to_array($pending['header_lines'])),
        ];
    }

    public function request(string $path, string $method = 'GET', ?string $body = null, string $contentType = '', array $headers = []): array
    {
        return $this->finish($this->prepare($path, $method, $body, $contentType, $headers));
    }
}

$browserAuth = (string) ($context['basic_user'] ?? '') !== ''
    ? $context['basic_user'] . ':' . ($context['basic_password'] ?? '')
    : '';
$browser = new ZctestCookieBrowser($base, $browserAuth);
$browser->request('index.php?main_page=index');
$preLoginZenid = $browser->cookie('zenid');
$check('login race: pre-login Zen Cart session cookie established', $preLoginZenid !== '');
$browser->request("index.php?main_page=index&action=buy_now&products_id={$product['products_id']}", 'GET', null, '', ['Referer' => $base . '/']);
$loginPage = $browser->request('index.php?main_page=login');
$tokenMatch = [];
if (preg_match('/name=["\']securityToken["\'][^>]*value=["\']([^"\']+)/', $loginPage['raw'], $tokenMatch) !== 1) {
    preg_match('/value=["\']([^"\']+)["\'][^>]*name=["\']securityToken["\']/', $loginPage['raw'], $tokenMatch);
}
$check('login race: login form security token found', isset($tokenMatch[1]));

$raceChatId = "zctest_{$id}_loginrace";
$raceChat = $browser->prepare(
    'index.php?seekmodo_ai_chatbot_endpoint=chat',
    'POST',
    json_encode(['session_id' => $raceChatId, 'message' => 'mcp_coupon_validate {"code":"ZC-SLOW"}']),
    'application/json'
);
@unlink($log . '.release');
$raceMulti = curl_multi_init();
curl_multi_add_handle($raceMulti, $raceChat['handle']);
$raceRunning = null;
$slowToolStarted = false;
for ($end = microtime(true) + 3; microtime(true) < $end;) {
    curl_multi_exec($raceMulti, $raceRunning);
    clearstatcache(true, $log);
    if (is_file($log) && strpos((string) file_get_contents($log), 'ZC-SLOW') !== false) {
        $slowToolStarted = true;
        break;
    }
    usleep(20000);
}
$loginResponse = isset($tokenMatch[1])
    ? $browser->request(
        'index.php?main_page=login&action=process',
        'POST',
        http_build_query([
            'email_address' => $loginEmail,
            'password' => $loginPassword,
            'securityToken' => $tokenMatch[1],
        ]),
        'application/x-www-form-urlencoded'
    )
    : ['status' => 0, 'raw' => 'missing security token'];
$postLoginZenid = $browser->cookie('zenid');
curl_multi_exec($raceMulti, $raceRunning);
$chatWasInFlight = $raceRunning === 1;
file_put_contents($log . '.release', '1');
curl_multi_exec($raceMulti, $raceRunning);
while ($raceRunning !== 0) {
    curl_multi_exec($raceMulti, $raceRunning);
    usleep(20000);
}
$raceAnswer = $browser->finish($raceChat, (string) curl_multi_getcontent($raceChat['handle']));
curl_multi_remove_handle($raceMulti, $raceChat['handle']);
curl_multi_close($raceMulti);
$check('login race: storefront login succeeded', in_array((int) $loginResponse['status'], [301, 302, 303], true), 'status ' . (string) $loginResponse['status']);
$check('login race: login regenerated the Zen Cart session cookie', $postLoginZenid !== '' && $postLoginZenid !== $preLoginZenid, $preLoginZenid . ' -> ' . $postLoginZenid);
$check('login race: slow tool call reached the MCP stand-in before login', $slowToolStarted);
$check('login race: first chat answer was still in flight when login completed', $chatWasInFlight);
$raceCookies = (array) ($raceAnswer['set_cookies'] ?? []);
$check('login race: late first chat answer does not send a session cookie', !isset($raceCookies['zenid']), json_encode($raceCookies));
$check('login race: browser remains on the post-login session', $browser->cookie('zenid') === $postLoginZenid, $browser->cookie('zenid') . ' != ' . $postLoginZenid);
$check('login race: first chat answer completed', trim((string) ($raceAnswer['json']['reply'] ?? '')) !== '', $raceAnswer['raw']);
$responseLocation = static function (array $response): string {
    foreach ((array) ($response['header_lines'] ?? []) as $line) {
        if (preg_match('/^Location:\s*(\S+)/i', (string) $line, $match) === 1) {
            return $match[1];
        }
    }
    return '';
};
// Inspect the stored post-login row before any later endpoint request can
// touch it. The details make a rerace failure distinguishable: an absent row,
// an expired row, or a row that really lost customer_id/cart serialization.
$sessionTable = $table('sessions');
$escapedPostLoginZenid = $db->real_escape_string($postLoginZenid);
$raceSessionRow = $postLoginZenid !== ''
    ? $db->query("SELECT expiry, value FROM {$sessionTable} WHERE sesskey = '{$escapedPostLoginZenid}'")->fetch_assoc()
    : null;
$raceSessionValue = is_array($raceSessionRow) ? (string) base64_decode((string) $raceSessionRow['value'], true) : '';
$raceSessionDetail = 'row ' . (is_array($raceSessionRow) ? 'present' : 'missing')
    . ', expiry ' . (is_array($raceSessionRow) ? (string) $raceSessionRow['expiry'] : '-')
    . ', now ' . time()
    . ', customer_id marker ' . ($raceSessionValue !== '' && strpos($raceSessionValue, 'customer_id|') !== false ? 'present' : 'missing')
    . ', cart marker ' . ($raceSessionValue !== '' && strpos($raceSessionValue, 'cart|') !== false ? 'present' : 'missing')
    . ', login location ' . $responseLocation($loginResponse);
$raceStatus = $browser->request(
    'index.php?seekmodo_ai_chatbot_endpoint=chat',
    'POST',
    json_encode(['action' => 'chat_status', 'session_id' => $raceChatId]),
    'application/json'
);
$check('login race: post-login session still owns the first chat', (string) ($raceStatus['json']['session_id'] ?? '') === $raceChatId, $raceStatus['raw']);
$account = $browser->request('index.php?main_page=account');
$raceSessionDetail .= ', account location ' . $responseLocation($account);
$check('login race: next account page load is still logged in', (int) $account['status'] === 200, 'status ' . (string) $account['status'] . '; ' . $raceSessionDetail);
$raceCart = $browser->request('index.php?main_page=shopping_cart');
$check('login race: cart contents survive the late first chat answer', preg_match('/<input[^>]*name="products_id\[\]"[^>]*value="' . (int) $product['products_id'] . '"/', $raceCart['raw']) === 1, $raceSessionDetail);

// A status poll extends only the expiry of the still-valid session row. It
// must not write the row's contents: that is what keeps chat traffic from
// overwriting a cart or login change made by another page.
$currentZenid = $db->real_escape_string($browser->cookie('zenid'));
$sessionRow = $browser->cookie('zenid') !== ''
    ? $db->query("SELECT expiry, value FROM {$sessionTable} WHERE sesskey = '{$currentZenid}'")->fetch_assoc()
    : null;
$check('chat keepalive: current session row exists', is_array($sessionRow));
if (is_array($sessionRow)) {
    $storedValue = (string) $sessionRow['value'];
    $shortExpiry = time() + 120;
    $db->query("UPDATE {$sessionTable} SET expiry = {$shortExpiry} WHERE sesskey = '{$currentZenid}'");
    $pollStarted = time();
    $statusAnswer = $browser->request(
        'index.php?seekmodo_ai_chatbot_endpoint=chat',
        'POST',
        json_encode(['action' => 'chat_status', 'session_id' => $raceChatId]),
        'application/json'
    );
    $pollFinished = time();
    $after = $db->query("SELECT expiry, value FROM {$sessionTable} WHERE sesskey = '{$currentZenid}'")->fetch_assoc();
    $lifetimeRow = $db->query("SELECT configuration_value FROM {$table('configuration')} WHERE configuration_key = 'SESSION_TIMEOUT_CATALOG'")->fetch_assoc();
    $lifetime = (int) ($lifetimeRow['configuration_value'] ?? 0);
    if ($lifetime <= 120) {
        $lifetime = 1440;
    }
    $expiry = is_array($after) ? (int) $after['expiry'] : 0;
    $check(
        'chat keepalive: status poll extends the stored session expiry',
        is_array($after) && $expiry >= $pollStarted + $lifetime - 2 && $expiry <= $pollFinished + $lifetime + 2,
        'expiry ' . $expiry . ', expected around ' . ($pollStarted + $lifetime)
    );
    $check('chat keepalive: status poll does not rewrite the stored session contents', is_array($after) && (string) $after['value'] === $storedValue);
    $check('chat keepalive: status request still answers', in_array((int) $statusAnswer['status'], [200, 404], true), 'status ' . (string) $statusAnswer['status']);
}

// If the row is already gone (logoff or garbage collection), the same poll
// must not recreate it merely by extending or saving the aborted session.
$expiredZenid = 'zctestexpired' . preg_replace('/[^a-zA-Z0-9]/', '', $id);
$expiredBrowser = new ZctestCookieBrowser($base, $browserAuth);
$expiredBrowser->setCookie('zenid', $expiredZenid);
$db->query("DELETE FROM {$sessionTable} WHERE sesskey = '" . $db->real_escape_string($expiredZenid) . "'");
$expiredBrowser->request(
    'index.php?seekmodo_ai_chatbot_endpoint=chat',
    'POST',
    json_encode(['action' => 'chat_status', 'session_id' => 'zctest_missing_chat']),
    'application/json'
);
$recreated = $db->query("SELECT expiry FROM {$sessionTable} WHERE sesskey = '" . $db->real_escape_string($expiredZenid) . "'")->fetch_assoc();
$check('chat keepalive: a missing session row is not recreated', !is_array($recreated));

// Vehicle fitment must follow chat into Seekmodo product search, direct MCP
// product lookups, the local MCP fallback, and the final product links. The
// stand-in returns the Camry part even when the chatbot sends the vehicle
// filter, so these checks cannot pass by trusting the gateway.
$searchCalls = static function () use ($allCalls): array {
    return array_values(array_filter($allCalls(), static fn (array $call): bool => ($call['name'] ?? '') === '/v1/search'));
};
$fitmentChat = static function (ZctestCookieBrowser $fitmentBrowser, string $sessionId, string $message = 'seekmodo_product_search {"query":"oil filter","limit":5}') use ($check): array {
    $answer = $fitmentBrowser->request(
        'index.php?seekmodo_ai_chatbot_endpoint=chat',
        'POST',
        json_encode(['session_id' => $sessionId, 'message' => $message]),
        'application/json'
    );
    $result = json_decode((string) ($answer['json']['reply'] ?? ''), true);
    if (!is_array($result)) {
        $check('fitment: chat returns a product-search tool result', false, $answer['raw']);
        return [];
    }
    return $result;
};
$productNames = static fn (array $result): array => array_column((array) ($result['products'] ?? []), 'name');
$vehicleJson = rawurlencode((string) json_encode(['vehicle_id' => 5, 'label' => '2013 Ford F-150']));

file_put_contents($log . '.searchmode', 'cloud');
$vehicleBrowser = new ZctestCookieBrowser($base, $browserAuth);
$vehicleBrowser->setCookie('seekmodo_vehicle', $vehicleJson);
$vehicleBrowser->request('index.php?main_page=index');
$beforeSearchCalls = count($searchCalls());
$cloud = $fitmentChat($vehicleBrowser, "zctest_{$id}_fitmentcloud");
$vehicleSearchCalls = array_slice($searchCalls(), $beforeSearchCalls);
$vehicleFilter = (string) ($vehicleSearchCalls[0]['args']['filter_by'] ?? '');
$check('fitment: selected vehicle reaches cloud product search as a hard filter', $vehicleFilter === '(fits_vehicles:=5 || universal_fit:=true)', json_encode($vehicleSearchCalls));
$check('fitment: cloud tool result carries the selected vehicle', (int) ($cloud['vehicle']['vehicle_id'] ?? 0) === 5, json_encode($cloud));
$cloudNames = $productNames($cloud);
$check('fitment: cloud results keep exact-fit and universal products', in_array('Oil Filter - Ford F-150', $cloudNames, true) && in_array('Universal Oil Drain Plug Gasket', $cloudNames, true), json_encode($cloud));
$check('fitment: cloud results do not offer the Camry-only oil filter for the selected Ford', !in_array('Oil Filter - Toyota Camry', $cloudNames, true), json_encode($cloud));
$cloudProducts = array_column((array) ($cloud['products'] ?? []), null, 'products_id');
$check('fitment: indexed fitment metadata reaches the model', ($cloudProducts[9101]['fits_vehicles'] ?? []) === [5] && !empty($cloudProducts[9103]['universal_fit']), json_encode($cloud));

$plainBrowser = new ZctestCookieBrowser($base, $browserAuth);
$plainBrowser->request('index.php?main_page=index');
$beforeSearchCalls = count($searchCalls());
$unfiltered = $fitmentChat($plainBrowser, "zctest_{$id}_fitmentplain");
$plainSearchCalls = array_slice($searchCalls(), $beforeSearchCalls);
$check('fitment: no selected vehicle sends no fitment filter', (($plainSearchCalls[0]['args']['filter_by'] ?? '') === ''), json_encode($plainSearchCalls));
$check('fitment: unfiltered cloud search can still show the Camry part', in_array('Oil Filter - Toyota Camry', $productNames($unfiltered), true), json_encode($unfiltered));

file_put_contents($log . '.searchmode', 'empty');
$fallback = $fitmentChat($vehicleBrowser, "zctest_{$id}_fitmentfallback");
$fallbackNames = $productNames($fallback);
$check('fitment: empty cloud search uses the MCP fallback', ($fallback['source'] ?? '') === 'mcp_product_search_fallback', json_encode($fallback));
$check('fitment: MCP fallback keeps exact-fit and universal products', in_array('Oil Filter - Ford F-150', $fallbackNames, true) && in_array('Universal Oil Drain Plug Gasket', $fallbackNames, true), json_encode($fallback));
$check('fitment: MCP fallback does not offer the Camry-only oil filter for the selected Ford', !in_array('Oil Filter - Toyota Camry', $fallbackNames, true), json_encode($fallback));
$fallbackProducts = array_column((array) ($fallback['products'] ?? []), null, 'products_id');
$check('fitment: MCP fallback annotates fitment metadata and vehicle context', ($fallbackProducts[9101]['fits_vehicles'] ?? []) === [5]
    && !empty($fallbackProducts[9103]['universal_fit'])
    && (int) ($fallback['vehicle']['vehicle_id'] ?? 0) === 5, json_encode($fallback));

$sitemapKbDir = rtrim((string) DIR_FS_CATALOG, '/\\') . '/cache/seekmodo_ai_chatbot/kb';
if (!is_dir($sitemapKbDir)) {
    mkdir($sitemapKbDir, 0755, true);
}
$sitemapIndexFile = $sitemapKbDir . '/sitemap-index.json';
file_put_contents($sitemapIndexFile, json_encode([
    ['products_id' => 9101, 'url' => '/index.php?main_page=product_info&products_id=9101', 'name' => 'Oil Filter - Ford F-150'],
    ['products_id' => 9102, 'url' => '/index.php?main_page=product_info&products_id=9102', 'name' => 'Oil Filter - Toyota Camry'],
    ['products_id' => 9103, 'url' => '/index.php?main_page=product_info&products_id=9103', 'name' => 'Universal Oil Drain Plug Gasket'],
]));
$sitemap = $fitmentChat($vehicleBrowser, "zctest_{$id}_fitmentsitemap", 'sitemap_find_product {"query":"oil"}');
$sitemapNames = array_column((array) ($sitemap['results'] ?? []), 'name');
$check('fitment: sitemap product lookup keeps exact-fit and universal products', in_array('Oil Filter - Ford F-150', $sitemapNames, true) && in_array('Universal Oil Drain Plug Gasket', $sitemapNames, true), json_encode($sitemap));
$check('fitment: sitemap product lookup does not offer the Camry-only oil filter for the selected Ford', !in_array('Oil Filter - Toyota Camry', $sitemapNames, true), json_encode($sitemap));
$check('fitment: sitemap product lookup records the hard vehicle filter', ($sitemap['vehicle_filter']['results_before'] ?? 0) === 3 && ($sitemap['vehicle_filter']['results_after'] ?? 0) === 2, json_encode($sitemap));

$directMcp = $fitmentChat($vehicleBrowser, "zctest_{$id}_fitmentdirectmcp", 'mcp_product_search {"name":"oil","limit":5}');
$directMcpNames = $productNames($directMcp);
$check('fitment: direct MCP product search keeps exact-fit and universal products', in_array('Oil Filter - Ford F-150', $directMcpNames, true) && in_array('Universal Oil Drain Plug Gasket', $directMcpNames, true), json_encode($directMcp));
$check('fitment: direct MCP product search does not offer the Camry-only oil filter for the selected Ford', !in_array('Oil Filter - Toyota Camry', $directMcpNames, true), json_encode($directMcp));
$check('fitment: direct MCP product search records the hard vehicle filter', ($directMcp['vehicle_filter']['products_before'] ?? 0) === 3 && ($directMcp['vehicle_filter']['products_after'] ?? 0) === 2, json_encode($directMcp));
$directMcpProducts = array_column((array) ($directMcp['products'] ?? []), null, 'products_id');
$check('fitment: direct MCP product search annotates fitment metadata', ($directMcpProducts[9101]['fits_vehicles'] ?? []) === [5] && !empty($directMcpProducts[9103]['universal_fit']), json_encode($directMcp));

$directCamry = $fitmentChat($vehicleBrowser, "zctest_{$id}_fitmentdirectcamry", 'mcp_product_search {"name":"Camry","limit":5}');
$check('fitment: direct MCP product search leaves another vehicle\'s part out even when it is the only raw match', ($directCamry['products'] ?? null) === [] && ($directCamry['vehicle_filter']['products_before'] ?? 0) === 1, json_encode($directCamry));

$directGet = $fitmentChat($vehicleBrowser, "zctest_{$id}_fitmentdirectget", 'mcp_product_get {"products_id":9102}');
$check('fitment: direct MCP product get blocks another vehicle\'s product details', ($directGet['error'] ?? '') === 'product_does_not_fit_selected_vehicle' && !isset($directGet['product']), json_encode($directGet));
$directResolve = $fitmentChat($vehicleBrowser, "zctest_{$id}_fitmentdirectresolve", 'mcp_product_resolve {"model":"ZCTEST-CAMRY"}');
$check('fitment: direct MCP product resolve blocks another vehicle\'s product', ($directResolve['error'] ?? '') === 'product_does_not_fit_selected_vehicle', json_encode($directResolve));

$badLinkProbe = $vehicleBrowser->request(
    'index.php?seekmodo_ai_chatbot_endpoint=chat',
    'POST',
    json_encode(['session_id' => "zctest_{$id}_fitmentbadlink", 'message' => 'zctest_fitment_camry_link_answer']),
    'application/json'
);
$badLinkReply = (string) ($badLinkProbe['json']['reply'] ?? '');
$check(
    'fitment: final reply guard removes a linked Camry-only oil filter for the selected Ford',
    strpos($badLinkReply, 'Camry') === false
        && strpos($badLinkReply, 'products_id=9102') === false
        && strpos($badLinkReply, 'not verified to fit') !== false,
    $badLinkProbe['raw']
);

// A correct answer may quote the policy's own contact instruction. Only a
// contact-only deflection is a bot failure that asks for ticket verification.
$escalationBrowser = new ZctestCookieBrowser($base, $browserAuth);
$escalationBrowser->request('index.php?main_page=index');
$policyContactChat = "zctest_{$id}_policycontact";
$policyProbe = $escalationBrowser->request(
    'index.php?seekmodo_ai_chatbot_endpoint=chat',
    'POST',
    json_encode(['session_id' => $policyContactChat, 'message' => 'zctest_policy_contact_answer']),
    'application/json'
);
$policyReply = (string) ($policyProbe['json']['reply'] ?? '');
$policyReplyLower = strtolower($policyReply);
$check(
    'contact escalation: substantive contact wording is not treated as failure',
    strpos($policyReplyLower, '30 days') !== false
        && strpos($policyReplyLower, 'contact us') !== false
        && strpos($policyReplyLower, 'verify your email') === false
        && strpos($policyReplyLower, 'support ticket') === false,
    $policyProbe['raw']
);
$escapedPolicyChat = $db->real_escape_string($policyContactChat);
$policyChatRow = $db->query("SELECT status, handed_off_at FROM {$chats} WHERE session_id = '{$escapedPolicyChat}' ORDER BY chat_id DESC LIMIT 1")->fetch_assoc();
$check(
    'contact escalation: substantive answer leaves the chat unhanded-off',
    is_array($policyChatRow)
        && strtolower((string) ($policyChatRow['status'] ?? '')) !== 'handed_off'
        && trim((string) ($policyChatRow['handed_off_at'] ?? '')) === '',
    json_encode($policyChatRow)
);

$contactOnlyChat = "zctest_{$id}_contactonly";
$contactProbe = $escalationBrowser->request(
    'index.php?seekmodo_ai_chatbot_endpoint=chat',
    'POST',
    json_encode(['session_id' => $contactOnlyChat, 'message' => 'zctest_contact_only_answer']),
    'application/json'
);
$contactReplyLower = strtolower((string) ($contactProbe['json']['reply'] ?? ''));
$check(
    'contact escalation: contact-only deflection still asks for ticket verification',
    strpos($contactReplyLower, 'contact our support team') !== false
        && strpos($contactReplyLower, 'verify your email') !== false,
    $contactProbe['raw']
);

unlink($root . '/' . $file);
@unlink($fakeAutoLoader);
@unlink($fakeInit);
@unlink($log);
@unlink($log . '.release');
@unlink($log . '.searchmode');
if (isset($sitemapIndexFile)) {
    @unlink($sitemapIndexFile);
}
unlink($log . '.orders');
unlink($log . '.php');
$db->query('DELETE FROM ' . $fitmentTable . ' WHERE product_id IN (9101, 9102, 9103)');
$db->query("DELETE FROM {$chats} WHERE session_id LIKE 'zctest\\_{$id}\\_%' OR customers_id IN ({$mine}, {$other}, {$noEmail}, {$loginCustomer})");
$db->query("DELETE FROM {$table('address_book')} WHERE customers_id IN ({$mine}, {$other}, {$noEmail}, {$loginCustomer})");
$db->query("DELETE FROM {$table('customers')} WHERE customers_id IN ({$mine}, {$other}, {$noEmail}, {$loginCustomer})");
foreach ($before as $key => $value) {
    $db->query($value === null
        ? "DELETE FROM {$table('configuration')} WHERE configuration_key = '{$key}'"
        : "UPDATE {$table('configuration')} SET configuration_value = '" . $db->real_escape_string($value) . "' WHERE configuration_key = '{$key}'");
}
exit($failed === 0 ? 0 : 1);
