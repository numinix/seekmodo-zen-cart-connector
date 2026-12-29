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

// The MCP stand-in runs as its own local process, out of reach of the
// fixture's basic auth, which would replace the chatbot's own token.
$mcp = <<<'PHP'
<?php
// Returns any order in full, as order.get does, and refuses other lookups.
$call = json_decode((string) file_get_contents('php://input'), true);
$name = (string) ($call['params']['name'] ?? '');
$args = (array) ($call['params']['arguments'] ?? []);
file_put_contents('__LOG__', json_encode(['name' => $name, 'args' => $args]) . "\n", FILE_APPEND | LOCK_EX);
$orders = json_decode((string) file_get_contents('__LOG__.orders'), true);
$order = $orders[(string) ($args['orders_id'] ?? '')] ?? null;
header('Content-Type: application/json');
if ($name === 'order.get' && $order !== null) {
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
                [$name, $arguments] = explode(' ', (string) $last['content'], 2);
                return new LlmResult(['choices' => [['message' => ['content' => '', 'tool_calls' => [
                    ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $arguments]],
                ]]]]]);
            }
        }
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

$settings = [
    'SEEKMODO_AI_CHATBOT_ENABLED' => 'true',
    'SEEKMODO_AI_CHATBOT_LLM_PROVIDER' => 'openai',
    'SEEKMODO_AI_CHATBOT_API_KEY' => 'zctest',
    'SEEKMODO_AI_CHATBOT_RATE_LIMIT_RPM' => '100000',
    'SEEKMODO_AI_CHATBOT_MCP_URL' => 'http://127.0.0.1:' . $port . '/',
    'SEEKMODO_AI_CHATBOT_MCP_TOKEN' => 'zctest',
    'SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET' => 'zctest-secret',
    // Page lookups before each answer fail at once instead of waiting.
    'SEEKMODO_AI_CHATBOT_SEEKMODO_URL' => 'http://127.0.0.1:9',
    'NUMINIX_SEEKMODO_TENANT_ID' => 'zctest-access',
    'NUMINIX_SEEKMODO_SHARED_SECRET' => 'zctest-secret',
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
$orders = [];
foreach ([700001 => $mine, 700002 => $other, 700003 => 0, 700004 => $noEmail] as $ordersId => $owner) {
    $orders[$ordersId] = ['orders_id' => $ordersId, 'customers_id' => $owner, 'orders_status' => 1];
}
file_put_contents($log . '.orders', json_encode($orders));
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
$calls = static function () use ($log): array {
    return array_map(static fn (string $line): array => json_decode($line, true), file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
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

unlink($root . '/' . $file);
@unlink($log);
unlink($log . '.orders');
unlink($log . '.php');
$db->query("DELETE FROM {$chats} WHERE session_id LIKE 'zctest\\_{$id}\\_%' OR customers_id IN ({$mine}, {$other}, {$noEmail})");
$db->query("DELETE FROM {$table('customers')} WHERE customers_id IN ({$mine}, {$other}, {$noEmail})");
foreach ($before as $key => $value) {
    $db->query($value === null
        ? "DELETE FROM {$table('configuration')} WHERE configuration_key = '{$key}'"
        : "UPDATE {$table('configuration')} SET configuration_value = '" . $db->real_escape_string($value) . "' WHERE configuration_key = '{$key}'");
}
exit($failed === 0 ? 0 : 1);
