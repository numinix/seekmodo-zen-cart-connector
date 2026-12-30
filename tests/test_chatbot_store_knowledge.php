<?php
declare(strict_types=1);

/**
 * The chatbot answers from the store's own website, with rules that fit any
 * shop: each message brings the matching pages into the prompt, gift shop
 * rules appear only for a store that publishes those topics, the store's own
 * search stands in when Seekmodo finds no product, and an upgrade replaces the
 * old default rules unless the merchant edited them. Run:
 *
 *     php tests/test_chatbot_store_knowledge.php
 */

$errors = 0;
function skCheck(bool $ok, string $label): void
{
    global $errors;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    $errors += $ok ? 0 : 1;
}

$plugins = dirname(__DIR__) . '/zc_plugins/SeekmodoAiChatbot';
$root = $plugins . '/v1.1.15';
$store = sys_get_temp_dir() . '/seekmodo-store-knowledge-' . bin2hex(random_bytes(6));
mkdir($store . '/cache', 0777, true);

// One local server stands in for the Seekmodo gateway and the store's MCP.
file_put_contents($store . '/server.php', <<<'PHP'
<?php
$body = json_decode((string) file_get_contents('php://input'), true);
header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] === '/v1/policy.search') {
    file_put_contents(__DIR__ . '/asked.json', json_encode($body));
    echo json_encode(['hits' => strpos($body['q'], 'nothing') !== false ? [] : [
        ['id' => 'a', 'title' => 'Care plans', 'excerpt' => 'The Basic plan costs $90 a month.', 'source_url' => 'https://shop.example/plans'],
    ]]);
    return;
}
if ($_SERVER['REQUEST_URI'] === '/v1/search' && $body['q'] === '*') {
    // A store whose index has no photo field: the gateway drops the filter and returns everything.
    $docs = [['id' => '3', 'name' => 'Site Security'], ['id' => '4', 'name' => 'Photo Mug', 'supports_photo_upload' => true]];
    echo json_encode(['results' => ['found' => 2, 'hits' => array_map(static fn(array $doc): array => ['document' => $doc], is_file(__DIR__ . '/photo-store') ? $docs : [$docs[0]])]]);
    return;
}
if (($body['params']['name'] ?? '') === 'product.search') {
    // Like the real tool: only a name filters, and without one the newest products come back.
    $name = $body['params']['arguments']['name'] ?? '';
    $rows = array_values(array_filter([
        ['products_id' => '3', 'products_name' => 'Site Security', 'products_price' => '500.0000', 'products_status' => '1'],
        ['products_id' => '2', 'products_name' => 'Payment Module Pro', 'products_price' => '75.0000', 'products_status' => '0'],
        ['products_id' => '1', 'products_name' => 'Payment Module', 'products_price' => '20.0000', 'products_status' => '1'],
    ], static fn(array $row): bool => $name === '' || stripos($row['products_name'], $name) !== false));
    echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['structuredContent' => ['products' => $rows]]]);
    return;
}
$topics = json_decode((string) file_get_contents(__DIR__ . '/topics.json'), true);
echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['structuredContent' => ['ok' => true, 'topics' => $topics]]]);
PHP);
$port = random_int(20000, 32767);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $store . '/server.php'], [1 => ['file', $store . '/out.log', 'w'], 2 => ['file', $store . '/err.log', 'w']], $pipes);
for ($i = 0; $i < 50 && !($up = @fsockopen('127.0.0.1', $port)); $i++) {
    usleep(100000);
}

define('DIR_FS_CATALOG', $store . '/');
define('SEEKMODO_AI_CHATBOT_SEEKMODO_URL', 'http://127.0.0.1:' . $port);
define('SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_ID', 'shop');
define('SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET', 'secret');
define('SEEKMODO_AI_CHATBOT_STORE_CONTEXT', 'Store name: Shop');
define('TABLE_CONFIGURATION', 'configuration');
define('DEFAULT_CURRENCY', 'CAD');
spl_autoload_register(static function (string $class) use ($root): void {
    $file = $root . '/catalog/includes/library/' . str_replace('\\', '/', $class) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

/** @return mixed */
function skCall(object $object, string $method, array $args = [])
{
    $m = new ReflectionMethod($object, $method);
    $m->setAccessible(true);
    return $m->invokeArgs($object, $args);
}
function skAgent(string $store, int $port): \SeekmodoAiChatbot\ChatAgent
{
    return new \SeekmodoAiChatbot\ChatAgent('k', 'm', '', new \SeekmodoAiChatbot\McpClient('http://127.0.0.1:' . $port . '/mcp', 't'), new \SeekmodoAiChatbot\KbStore($store . '/kb'), new \SeekmodoAiChatbot\SitemapProductIndex($store . '/kb'));
}
/** The prompt the agent would send for a conversation, for a store with these topics. */
function skPrompt(string $store, int $port, array $topics, array $conversation): string
{
    file_put_contents($store . '/topics.json', json_encode($topics));
    @unlink($store . '/cache/seekmodo_ai_chatbot/mcp-topics.json');
    $agent = skAgent($store, $port);
    $messages = array_map(static fn(string $text): array => ['role' => 'user', 'content' => $text], $conversation);
    $passages = new ReflectionProperty($agent, 'websitePassages');
    $passages->setAccessible(true);
    $passages->setValue($agent, skCall($agent, 'searchKnowledge', [skCall($agent, 'knowledgeQuery', [$messages])]));
    return skCall($agent, 'effectiveSystemPrompt');
}

$prompt = skPrompt($store, $port, [], ['How much are your care plans?']);
$asked = json_decode((string) file_get_contents($store . '/asked.json'), true);
skCheck(strpos($prompt, 'The Basic plan costs $90 a month.') !== false && strpos($prompt, 'https://shop.example/plans') !== false, 'the matching page and its address are in the prompt');
skCheck($asked === ['q' => 'How much are your care plans?', 'per_page' => 8, 'full_text' => true], 'the lookup asks for the passage that answers the question');
skCheck(preg_match('/engrav|gift wrap|photo upload|jewellery|shopify/i', $prompt) === 0, 'a store without gift topics gets no gift shop or platform rules');

skPrompt($store, $port, [], ['Do you sell a PayPal module?', 'How much is it?']);
$asked = json_decode((string) file_get_contents($store . '/asked.json'), true);
skCheck($asked['q'] === 'Do you sell a PayPal module? How much is it?', 'a short follow-up is looked up with the question before it');

$prompt = skPrompt($store, $port, [['id' => 'personalisation', 'title' => 'Personalising a product'], ['id' => 'returns', 'title' => 'Returns']], ['Can I upload a photo?']);
skCheck(strpos($prompt, 'Returns (returns)') !== false && strpos($prompt, 'photo_upload_only=true') !== false, 'a gift store keeps its topics and photo rules');
skCheck(strpos($prompt, 'gift-packaging') === false, 'a topic the store does not publish is not mentioned');

mkdir($store . '/kb');
file_put_contents($store . '/kb/kb-index.json', '[{"slug":"local","title":"Local page","url":"https://shop.example/local"}]');
file_put_contents($store . '/kb/local.md', 'nothing here but the local page');
$prompt = skPrompt($store, $port, [], ['nothing known']);
skCheck(strpos($prompt, 'nothing here but the local page') !== false, 'the Rebuild KB folder answers when Seekmodo has no page');
skCheck(strpos($prompt, 'Page: https://shop.example/local') !== false, 'a Rebuild KB answer carries the page address the shopper can open');

$agent = skAgent($store, $port);
$agentSource = (string) file_get_contents($root . '/catalog/includes/library/SeekmodoAiChatbot/ChatAgent.php');
skCheck(strpos($agentSource, chr(0)) === false && strpos($agentSource, chr(127)) === false, 'ChatAgent source stays text-clean');
skCall($agent, 'searchKnowledge', ['nothing known']);
$grounded = skCall($agent, 'groundWebsitePassageLinks', ['See [Local page](https://shop.example/wrong-page?id=2) for details.']);
skCheck($grounded === 'See [Local page](https://shop.example/local) for details.', 'a wrong address on a named store-page link is corrected');
$grounded = skCall($agent, 'groundWebsitePassageLinks', ['See [our full Local page](https://shop.example/wrong-page?id=2) for details.']);
skCheck($grounded === 'See [our full Local page](https://shop.example/local) for details.', 'a wordier label for the same store page is still grounded');
$grounded = skCall($agent, 'groundWebsitePassageLinks', ['Read the Local page for details.']);
skCheck($grounded === 'Read the [Local page](https://shop.example/local) for details.', 'a plain-text page title becomes a link');
$grounded = skCall($agent, 'groundWebsitePassageLinks', ['Compare [Local page](https://shop.example/local) with [Another page](https://shop.example/other).']);
skCheck($grounded === 'Compare [Local page](https://shop.example/local) with [Another page](https://shop.example/other).', 'correct and unrelated links are unchanged');
skCheck(skCall($agent, 'passageLabelMatches', ['Shipping Module', 'Shipping']) === false, 'a one-word page title does not rewrite a product-like label');
skCheck(skCall($agent, 'passageLabelMatches', ['Shipping', 'Shipping']) === true, 'an exact one-word page title still matches');

// Seekmodo finds no product here, so the store's own search answers.
$found = skCall(skAgent($store, $port), 'executeTool', ['seekmodo_product_search', ['query' => 'payment module']])['products'] ?? [];
skCheck(array_column($found, 'products_id') === [1] && (float) $found[0]['price'] === 20.0, 'the store search looks for the product asked about, and leaves out disabled ones');
skCheck(($found[0]['currency'] ?? '') === 'CAD', 'a price without a currency is in the store\'s own currency');
$found = skCall(skAgent($store, $port), 'executeTool', ['seekmodo_product_search', ['photo_upload_only' => true]])['products'] ?? [];
skCheck($found === [], 'products without photo upload are not offered as products with it');
touch($store . '/photo-store');
$found = skCall(skAgent($store, $port), 'executeTool', ['seekmodo_product_search', ['photo_upload_only' => true]])['products'] ?? [];
skCheck(array_column($found, 'name') === ['Photo Mug'], 'a store with photo products gets only those');

proc_terminate($server);
proc_close($server);

// Upgrade: a store that never edited the old default gets the new one.
eval('namespace Zencart\PluginSupport; class ScriptedInstaller { public $dbConn; }');
require $root . '/Installer/ScriptedInstaller.php';
final class SkDb
{
    public ?string $saved = null;
    private string $rules;
    public function __construct(string $rules)
    {
        $this->rules = $rules;
    }
    public function prepareInput($value)
    {
        return addslashes((string) $value);
    }
    public function Execute($sql)
    {
        if (strpos($sql, 'UPDATE') === 0) {
            $this->saved = $sql;
        }
        return (object) ['EOF' => false, 'fields' => ['configuration_value' => $this->rules]];
    }
}
$upgrade = static function (string $stored): ?string {
    $installer = new ScriptedInstaller();
    $installer->dbConn = new SkDb($stored);
    skCall($installer, 'replaceUneditedRules');
    return $installer->dbConn->saved;
};
$old = [];
foreach (['Installer/ScriptedInstaller.php', 'admin/seekmodo_ai_chatbot_settings.php'] as $file) {
    preg_match("/<<<'TXT'\r?\n(- Answer inquiries.*?)\r?\nTXT;/s", (string) file_get_contents($plugins . '/v1.1.7/' . $file), $m);
    $old[] = $m[1];
}
$new = \SeekmodoAiChatbot\DefaultRules::TEXT;
foreach ($old as $i => $rules) {
    $ascii = str_replace("\u{2014}", ' - ', $rules);
    $saved = $upgrade($rules);
    skCheck($saved !== null && strpos($saved, addslashes($new)) !== false && $upgrade($ascii) !== null, 'an unedited old default is replaced, whichever way its dashes were stored (' . ($i + 1) . ')');
    skCheck($upgrade($rules . "\n- Mention our spring sale.") === null, 'edited rules stay as they are (' . ($i + 1) . ')');
}
skCheck($upgrade($new) === null && $upgrade('') === null, 'new or empty rules are left alone');

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($files as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
@rmdir($store);
exit($errors === 0 ? 0 : 1);
