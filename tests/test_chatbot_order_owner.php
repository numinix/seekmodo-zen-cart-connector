<?php
declare(strict_types=1);

// A logged-in shopper sees only their own orders. order.get returns any order
// in full, whoever placed it, so the chatbot itself must check the owner.

if (PHP_SAPI === 'cli-server') {
    $call = json_decode((string) file_get_contents('php://input'), true);
    $name = $call['params']['name'] ?? '';
    $id = (int) ($call['params']['arguments']['orders_id'] ?? 0);
    $owners = [555 => 99, 556 => 7, 557 => 0];
    if ($name === 'order.get' && isset($owners[$id])) {
        $result = ['structuredContent' => [
            'order' => ['orders_id' => $id, 'customers_id' => $owners[$id], 'orders_status' => 2, 'customers_email_address' => 'secret@example.com',
                'delivery_street_address' => '1 Private Road', 'cc_number' => '4111XXXX1111', 'ip_address' => '10.0.0.1'],
            'products' => [['orders_products_id' => 1, 'products_name' => 'Mug', 'products_quantity' => 2, 'products_customily_meta' => 'internal']],
            'status_history' => [
                ['orders_status_id' => 2, 'customer_notified' => '1', 'comments' => 'On its way'],
                ['orders_status_id' => 1, 'customer_notified' => '-1', 'comments' => 'Staff only note'],
            ],
        ]];
    } else {
        $result = ['content' => [['type' => 'text', 'text' => '{"error":"order_customer_mismatch"}']], 'isError' => true];
    }
    echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
    return;
}

$library = dirname(__DIR__) . '/zc_plugins/SeekmodoAiChatbot/v1.1.14/catalog/includes/library/SeekmodoAiChatbot';
foreach (['ChatbotException', 'McpClient', 'KbStore', 'SitemapProductIndex', 'SeekmodoProductSearch', 'SeekmodoTenantChatTools', 'StoreTools', 'ChatAgent'] as $class) {
    require_once $library . '/' . $class . '.php';
}

function ownerCheck(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL {$what}\n");
        exit(1);
    }
    echo "PASS {$what}\n";
}

$port = random_int(20000, 32767);
$null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", __FILE__], [1 => $null, 2 => $null], $pipes);
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
});
for ($i = 0; $i < 50 && !($up = @fsockopen('127.0.0.1', $port)); $i++) {
    usleep(100000);
}

define('TABLE_ORDERS_STATUS', 'orders_status');
$db = new class {
    public function Execute(string $sql): object
    {
        return new class {
            public bool $EOF = false;
            /** @var array<string, mixed> */
            public array $fields = ['orders_status_id' => '2', 'orders_status_name' => 'Shipped'];

            public function MoveNext(): void
            {
                $this->EOF = true;
            }
        };
    }
};

$lookup = static function (int $ordersId) use ($port): array {
    $agent = new SeekmodoAiChatbot\ChatAgent(
        'k',
        'm',
        '',
        new SeekmodoAiChatbot\McpClient("http://127.0.0.1:{$port}/", 'token', 5),
        new SeekmodoAiChatbot\KbStore(sys_get_temp_dir()),
        new SeekmodoAiChatbot\SitemapProductIndex(sys_get_temp_dir()),
        3,
        sys_get_temp_dir(),
        null,
        ['logged_in' => true, 'customers_id' => 7, 'email' => 'me@example.com']
    );
    $method = new ReflectionMethod($agent, 'executeTool');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invoke($agent, 'mcp_order_lookup', ['orders_id' => $ordersId]);
};

$missing = ['ok' => false, 'error' => 'order_not_found_for_account', 'message' => 'Could not find that order on the logged-in account.'];
ownerCheck($lookup(555) === $missing, "another customer's order is not shown");
ownerCheck($lookup(557) === $missing, 'an order without an account is not shown');
ownerCheck($lookup(558) === $missing, 'an unknown order gets the same answer');

$own = $lookup(556);
ownerCheck($own['ok'] === true && $own['verify']['orders_id'] === 556, "the shopper's own order is shown");
ownerCheck($own['lines']['lines'] === [['orders_products_id' => 1, 'products_name' => 'Mug', 'products_quantity' => 2]], 'with its lines');
ownerCheck($own['verify']['orders_status_name'] === 'Shipped' && $own['verify']['status_history'][0]['orders_status_name'] === 'Shipped', "with the store's name for its status");
$text = json_encode($own);
ownerCheck(strpos($text, 'On its way') !== false, 'with comments the store sent the shopper');
ownerCheck(!preg_match('/Staff only|Private Road|4111|10\.0\.0\.1|internal/', $text), 'without staff notes, addresses or payment details');
