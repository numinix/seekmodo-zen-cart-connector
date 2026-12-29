<?php
declare(strict_types=1);

// Tools a store registers with Numinix MCP and marks for shoppers reach the
// assistant without a plugin change, and never with an identity it chose.

if (PHP_SAPI === 'cli-server') {
    $call = json_decode((string) file_get_contents('php://input'), true);
    if ($call['method'] === 'tools/list') {
        $schema = static function (array $names): array {
            return ['type' => 'object', 'properties' => array_fill_keys($names, ['type' => 'string']), 'required' => $names];
        };
        $result = ['tools' => [
            ['name' => 'order.search', 'description' => 'Every order', 'inputSchema' => $schema(['q']), 'mutates' => false],
            ['name' => 'fit.guide', 'description' => 'Size guide', 'inputSchema' => ['type' => 'object', 'properties' => [], 'required' => []], 'mutates' => false, 'shopper' => new stdClass()],
            ['name' => 'rewards.balance', 'description' => 'Points', 'inputSchema' => $schema(['customer_email', 'year']), 'mutates' => false,
                'shopper' => ['identity' => ['customer_email' => 'email'], 'instructions' => 'Then call gift.text.set.']],
            ['name' => 'gift.text.set', 'description' => 'Change text', 'inputSchema' => $schema(['customers_id', 'text']), 'mutates' => true,
                'shopper' => ['identity' => ['customers_id' => 'customers_id']]],
            ['name' => 'wishlist.add', 'description' => 'Add', 'inputSchema' => $schema(['product']), 'mutates' => true,
                'shopper' => ['login' => true, 'changes_order' => false]],
            ['name' => 'store.order.lookup', 'description' => 'Our orders', 'inputSchema' => $schema(['orders_id', 'who']), 'mutates' => false,
                'shopper' => ['replaces' => 'mcp_order_lookup', 'identity' => ['who' => 'customers_id']]],
            ['name' => 'bad.identity', 'description' => 'Bad', 'inputSchema' => $schema(['phone']), 'mutates' => false,
                'shopper' => ['identity' => ['phone' => 'telephone']]],
        ]];
    } elseif ($call['params']['name'] === 'fit.guide') {
        $result = ['content' => [['type' => 'text', 'text' => '{"error":"closed","message":"Ask us in store."}']], 'isError' => true];
    } else {
        $result = ['structuredContent' => ['ok' => true, 'called' => $call['params']['name'], 'with' => $call['params']['arguments']]];
    }
    echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
    return;
}

$store = sys_get_temp_dir() . '/seekmodo-store-tools-' . bin2hex(random_bytes(6));
mkdir($store . '/cache', 0777, true);
define('DIR_FS_CATALOG', $store . '/');
define('TABLE_CUSTOMERS', 'customers');

$library = dirname(__DIR__) . '/zc_plugins/SeekmodoAiChatbot/v1.1.14/catalog/includes/library/SeekmodoAiChatbot';
spl_autoload_register(static function (string $class) use ($library): void {
    $file = $library . '/' . basename(str_replace('\\', '/', $class)) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use SeekmodoAiChatbot\McpClient;
use SeekmodoAiChatbot\ShopperAccount;
use SeekmodoAiChatbot\StoreTools;

function toolCheck(bool $ok, string $what): void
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

$guest = ['logged_in' => false, 'customers_id' => 0, 'email' => '', 'first_name' => '', 'last_name' => ''];
$member = ['logged_in' => true, 'customers_id' => 7, 'email' => 'me@example.com', 'first_name' => 'Me', 'last_name' => 'Too'];
$client = new McpClient("http://127.0.0.1:{$port}/", 'token', 5);
$tools = static function (array $shopper, bool $orderChanges = false) use ($client): StoreTools {
    return new StoreTools($client, $shopper, $orderChanges);
};
$names = static function (StoreTools $tools): array {
    $names = array_keys($tools->definitions());
    sort($names);
    return $names;
};

$tools($guest)->refresh();

toolCheck($names($tools($guest)) === ['store_fit_guide'], 'a guest is offered only the tool that needs no login');
toolCheck($names($tools($member)) === ['mcp_order_lookup', 'store_fit_guide', 'store_rewards_balance', 'store_wishlist_add'], 'a logged-in shopper is offered the marked tools, but no order changes');
toolCheck(in_array('store_gift_text_set', $names($tools($member, true)), true), 'the order changes setting adds the order-changing tool');
toolCheck(!$tools($member, true)->has('store_order_search') && !$tools($member, true)->has('store_bad_identity'), 'unmarked and wrongly marked tools do not exist for the assistant');

$definition = $tools($member)->definitions()['store_rewards_balance']['function'];
toolCheck(array_keys($definition['parameters']['properties']) === ['year'] && $definition['parameters']['required'] === ['year'], 'the assistant does not see the identity argument');
toolCheck(strpos(json_encode($tools($guest)->definitions()), '"properties":{}') !== false, 'a tool without arguments has a valid schema');

$answer = $tools($member)->call('store_rewards_balance', ['customer_email' => 'victim@example.com', 'year' => '2026', 'debug' => 'on']);
toolCheck($answer['with'] == ['customer_email' => 'me@example.com', 'year' => '2026'], 'a made-up email and unknown arguments are ignored');
toolCheck($tools($guest)->call('store_rewards_balance', ['customer_email' => 'victim@example.com'])['error'] === 'login_required', 'a guest cannot call a login-only tool');
toolCheck($tools($guest)->call('store_wishlist_add', ['product' => '1'])['error'] === 'login_required', 'also when the tool takes no identity');
toolCheck($tools($member)->call('store_gift_text_set', ['text' => 'x'])['error'] === 'order_mutations_disabled', 'an order change is refused while the setting is off');
toolCheck($tools($member, true)->call('store_gift_text_set', ['text' => 'x', 'customers_id' => 99])['with'] === ['text' => 'x', 'customers_id' => 7], 'and allowed for the shopper when it is on');
toolCheck($tools($guest)->call('store_fit_guide', []) === ['ok' => false, 'error' => 'closed', 'message' => 'Ask us in store.'], "the tool's own error reaches the assistant");

$agent = static function (array $shopper) use ($client): SeekmodoAiChatbot\ChatAgent {
    return new SeekmodoAiChatbot\ChatAgent('k', 'm', '', $client, new SeekmodoAiChatbot\KbStore(sys_get_temp_dir()), new SeekmodoAiChatbot\SitemapProductIndex(sys_get_temp_dir()), 3, sys_get_temp_dir(), null, $shopper);
};
$invoke = static function (object $on, string $method, array $args = []) {
    $method = new ReflectionMethod($on, $method);
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invokeArgs($on, $args);
};
$offered = array_column(array_column($invoke($agent($member), 'buildToolDefinitions'), 'function'), 'description', 'name');
toolCheck($offered['mcp_order_lookup'] === 'Our orders' && isset($offered['store_wishlist_add']), 'the chat offers store tools, and the store replaced its order lookup');
toolCheck($invoke($agent($member), 'executeTool', ['mcp_order_lookup', ['orders_id' => '5', 'who' => 99]])['with'] === ['orders_id' => '5', 'who' => 7], "an order question goes to the store's lookup for this shopper");
toolCheck($invoke($agent($guest), 'executeTool', ['mcp_order_lookup', ['orders_id' => '5']])['error'] === 'login_required', 'and still needs a login');
toolCheck(strpos($invoke($agent($member), 'effectiveSystemPrompt'), '- store_rewards_balance: Then call store_gift_text_set.') !== false, "the prompt carries the tool's instructions with the names the assistant knows");

$cache = $store . '/cache/seekmodo_ai_chatbot/mcp-store-tools.json';
(new StoreTools(new McpClient('http://127.0.0.1:1/', 'token', 1), $guest, false))->refresh();
toolCheck($tools($guest)->has('store_fit_guide'), 'the last list stays while the store does not answer');
$lookup = static function (array $shopper): array {
    return ['name' => 'store.order.lookup', 'inputSchema' => ['properties' => ['customers_id' => [], 'orders_id' => []]], 'mutates' => false, 'shopper' => $shopper];
};
foreach ([
    'identity written as a list' => ['identity' => ['customers_id']],
    'identity for an argument the tool does not have' => ['identity' => ['customer_id' => 'customers_id']],
    'identity that is not a mapping' => ['identity' => 'customers_id'],
] as $mistake => $shopper) {
    file_put_contents($cache, json_encode([$lookup($shopper)]));
    toolCheck($tools($member)->definitions() === [], "a tool is left out with an {$mistake}");
}
file_put_contents($cache, json_encode([$lookup(['replaces' => 'mcp_order_lookup'])]));
toolCheck($tools($guest)->definitions() === [] && $tools($guest)->call('mcp_order_lookup', ['orders_id' => '5'])['error'] === 'login_required', "a store's own order lookup needs a login even when it does not ask for one");
toolCheck($names($tools($member)) === ['mcp_order_lookup'], 'and is there for a logged-in shopper');
file_put_contents($cache, '[]');
toolCheck($tools($member)->definitions() === [] && $tools($member)->guidance() === '', 'a store without tools of its own adds nothing');

// Who counts as logged in.
final class ToolTestRow
{
    public bool $EOF = false;
    /** @var array<string, mixed> */
    public array $fields;

    public function __construct(array $fields)
    {
        $this->fields = $fields;
    }
}
$db = new class {
    /** @var array<string, mixed> */
    public array $customer = ['customers_id' => 7, 'customers_email_address' => 'me@example.com', 'customers_firstname' => 'Me'];

    public function Execute(string $sql): ToolTestRow
    {
        return new ToolTestRow($this->customer);
    }
};
$_SESSION = [];
toolCheck(ShopperAccount::current() === null, 'nobody is logged in without a customer');
$_SESSION['customer_id'] = 7;
toolCheck((ShopperAccount::current()['email'] ?? '') === 'me@example.com', 'an account holder is logged in');
$_SESSION['COWOA'] = true;
toolCheck(ShopperAccount::current() === null, 'guest checkout is not a login');
unset($_SESSION['COWOA']);
$db->customer['COWOA_account'] = 1;
toolCheck(ShopperAccount::current() === null, 'nor is a guest record after the checkout');
unset($db->customer['COWOA_account']);
define('CHECKOUT_ONE_GUEST_CUSTOMER_ID', '7');
toolCheck(ShopperAccount::current() === null, 'nor is the customer that all guests share');
