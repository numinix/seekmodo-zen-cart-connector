<?php
declare(strict_types=1);

// Chat product search must follow the vehicle chosen in the connector's
// picker. Otherwise the storefront correctly hides a part for another vehicle
// while chat can still recommend it.

$errors = 0;
function fitCheck(bool $ok, string $label): void
{
    global $errors;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    $errors += $ok ? 0 : 1;
}

function numinix_seekmodo_search_vehicle(): ?array
{
    return empty($GLOBALS['fitment_test_vehicle_active'])
        ? null
        : ['vehicle_id' => 5, 'label' => '2013 Ford F-150'];
}

function numinix_seekmodo_vehicle_filter_by(): string
{
    $vehicle = numinix_seekmodo_search_vehicle();
    return $vehicle === null ? '' : '(fits_vehicles:=' . $vehicle['vehicle_id'] . ' || universal_fit:=true)';
}

function numinix_seekmodo_fitment_table(): string
{
    return 'seekmodo_fitment';
}

final class FitmentTestResult
{
    public bool $EOF = false;
    /** @var array<string, mixed> */
    public array $fields = [];
    /** @var list<array<string, mixed>> */
    private array $rows;
    private int $pos = 0;

    /** @param list<int|array<string, mixed>> $rows */
    public function __construct(array $rows)
    {
        $this->rows = array_map(
            static fn ($row): array => is_array($row) ? $row : ['seekmodo_vehicle_id' => $row],
            $rows
        );
        $this->prime();
    }

    public function MoveNext(): void
    {
        $this->pos++;
        $this->prime();
    }

    private function prime(): void
    {
        $this->EOF = $this->pos >= count($this->rows);
        $this->fields = $this->EOF ? [] : $this->rows[$this->pos];
    }
}

final class FitmentTestDb
{
    /** @var array<int, list<int>> */
    public array $fitment = [
        181 => [5],
        182 => [6],
        183 => [0],
        184 => [6],
    ];

    public function Execute(string $sql): FitmentTestResult
    {
        if (preg_match('/product_id\s+IN\s*\(([^)]+)\)/i', $sql, $m)) {
            $rows = [];
            foreach (array_map('intval', explode(',', $m[1])) as $productId) {
                foreach ($this->fitment[$productId] ?? [] as $vehicleId) {
                    $rows[] = ['product_id' => $productId, 'seekmodo_vehicle_id' => $vehicleId];
                }
            }
            return new FitmentTestResult($rows);
        }
        if (!preg_match('/product_id\s*=\s*(\d+)/', $sql, $m)) {
            return new FitmentTestResult([]);
        }
        return new FitmentTestResult($this->fitment[(int) $m[1]] ?? []);
    }
}

$root = dirname(__DIR__) . '/zc_plugins/SeekmodoAiChatbot/v1.1.15';
$store = sys_get_temp_dir() . '/seekmodo-chat-fitment-' . bin2hex(random_bytes(6));
mkdir($store, 0777, true);

file_put_contents($store . '/server.php', <<<'PHP'
<?php
$body = json_decode((string) file_get_contents('php://input'), true);
header('Content-Type: application/json');
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
if ($uri === '/v1/search') {
    file_put_contents(__DIR__ . '/last-search.json', json_encode($body));
    $hits = [];
    if (($body['q'] ?? '') === 'brake primary') {
        foreach ([
            [
                'id' => '181',
                'name' => 'Front Brake Pad Set - Ford F-150',
                'model' => 'BRK-F150-13',
                'price' => 89.99,
                'currency' => 'USD',
                'in_stock' => true,
                'url' => 'https://shop.example/product/181',
                'description' => 'Semi-metallic front brake pad set.',
                'fits_vehicles' => [5],
                'universal_fit' => false,
            ],
            [
                'id' => '182',
                'name' => 'Rear Brake Pad Set - Toyota Camry',
                'model' => 'BRK-CAMRY',
                'price' => 79.99,
                'currency' => 'USD',
                'in_stock' => true,
                'url' => 'https://shop.example/product/182',
                'description' => 'Rear brake pad set for another vehicle.',
                'fits_vehicles' => [6],
                'universal_fit' => false,
            ],
            [
                'id' => '183',
                'name' => 'Universal Brake Cleaner',
                'model' => 'BRK-UNIV',
                'price' => 9.99,
                'currency' => 'USD',
                'in_stock' => true,
                'url' => 'https://shop.example/product/183',
                'description' => 'Universal brake cleaner.',
                'fits_vehicles' => [],
                'universal_fit' => true,
            ],
        ] as $document) {
            $hits[] = ['document' => $document];
        }
    }
    echo json_encode(['results' => ['found' => count($hits), 'hits' => $hits]]);
    return;
}
if ($uri === '/v1/suggest' || $uri === '/v1/resolve_redirect') {
    echo json_encode(['categories' => [], 'redirects' => []]);
    return;
}
$products = [
    ['products_id' => 181, 'products_name' => 'Front Brake Pad Set - Ford F-150', 'products_model' => 'ZCTEST-F150-BRAKE', 'products_price' => '89.9900', 'products_status' => '1'],
    ['products_id' => 182, 'products_name' => 'Rear Brake Pad Set - Toyota Camry', 'products_model' => 'ZCTEST-CAMRY-BRAKE', 'products_price' => '79.9900', 'products_status' => '1'],
    ['products_id' => 183, 'products_name' => 'Universal Brake Cleaner', 'products_model' => 'ZCTEST-UNIV-CLEANER', 'products_price' => '9.9900', 'products_status' => '1'],
    ['products_id' => 184, 'products_name' => 'Engine Oil Filter - Toyota Camry', 'products_model' => 'ZCTEST-CAMRY-OIL', 'products_price' => '12.9900', 'products_status' => '1'],
    ['products_id' => 185, 'products_name' => 'Mystery Brake Hardware', 'products_model' => 'ZCTEST-MYSTERY-BRAKE', 'products_price' => '4.9900', 'products_status' => '1'],
];
if (($body['params']['name'] ?? '') === 'product.search') {
    $name = strtolower((string) ($body['params']['arguments']['name'] ?? ''));
    $rows = array_values(array_filter($products, static function (array $row) use ($name): bool {
        return $name === '' || stripos($row['products_name'], $name) !== false;
    }));
    echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['structuredContent' => ['products' => $rows]]]);
    return;
}
if (($body['params']['name'] ?? '') === 'product.get') {
    $pid = (int) ($body['params']['arguments']['products_id'] ?? 0);
    foreach ($products as $row) {
        if ((int) $row['products_id'] === $pid) {
            $row['canonical_url'] = 'https://shop.example/index.php?main_page=product_info&products_id=' . $pid;
            echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['structuredContent' => ['product' => $row, 'categories' => []]]]);
            return;
        }
    }
}
if (($body['params']['name'] ?? '') === 'product.resolve') {
    $args = (array) ($body['params']['arguments'] ?? []);
    foreach ($products as $row) {
        if ((int) ($args['products_id'] ?? 0) === (int) $row['products_id'] || strcasecmp((string) ($args['model'] ?? ''), (string) $row['products_model']) === 0) {
            echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['structuredContent' => ['products_id' => (int) $row['products_id'], 'resolved_by' => isset($args['products_id']) ? 'products_id' : 'model']]]);
            return;
        }
    }
}
echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['structuredContent' => ['ok' => true, 'topics' => []]]]);
PHP);
$port = random_int(20000, 32767);
$null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $store . '/server.php'], [1 => $null, 2 => $null], $pipes);
for ($i = 0; $i < 50 && !($up = @fsockopen('127.0.0.1', $port)); $i++) {
    usleep(100000);
}

define('DIR_FS_CATALOG', $store . '/');
define('SEEKMODO_AI_CHATBOT_SEEKMODO_URL', 'http://127.0.0.1:' . $port);
define('SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_ID', 'fitment-test');
define('SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET', 'secret');
define('DEFAULT_CURRENCY', 'USD');
spl_autoload_register(static function (string $class) use ($root): void {
    $file = $root . '/catalog/includes/library/' . str_replace('\\', '/', $class) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

/** @return mixed */
function fitCall(object $object, string $method, array $args = [])
{
    $m = new ReflectionMethod($object, $method);
    $m->setAccessible(true);
    return $m->invokeArgs($object, $args);
}

function fitAgent(int $port, ?string $sitemapDir = null): \SeekmodoAiChatbot\ChatAgent
{
    return new \SeekmodoAiChatbot\ChatAgent(
        'k',
        'm',
        '',
        new \SeekmodoAiChatbot\McpClient('http://127.0.0.1:' . $port . '/mcp', 't'),
        new \SeekmodoAiChatbot\KbStore(sys_get_temp_dir()),
        new \SeekmodoAiChatbot\SitemapProductIndex($sitemapDir ?? sys_get_temp_dir())
    );
}

$GLOBALS['db'] = new FitmentTestDb();
$search = new \SeekmodoAiChatbot\SeekmodoProductSearch();

$GLOBALS['fitment_test_vehicle_active'] = false;
$search->search('brake primary', 8);
$last = json_decode((string) file_get_contents($store . '/last-search.json'), true);
fitCheck(($last['filter_by'] ?? '') === '', 'no vehicle selection sends no fitment filter');

$GLOBALS['fitment_test_vehicle_active'] = true;
$result = $search->search('brake primary', 8);
$last = json_decode((string) file_get_contents($store . '/last-search.json'), true);
fitCheck(($last['filter_by'] ?? '') === '(fits_vehicles:=5 || universal_fit:=true)', 'selected vehicle sends the hard fitment filter');
fitCheck(($result['vehicle']['vehicle_id'] ?? 0) === 5, 'tool result carries the selected vehicle context');
fitCheck(($result['products'][0]['fits_vehicles'] ?? []) === [5], 'indexed fitment metadata reaches the model');
fitCheck(($result['products'][0]['universal_fit'] ?? null) === false, 'universal-fit metadata reaches the model');

$search->search('', 8, true);
$last = json_decode((string) file_get_contents($store . '/last-search.json'), true);
fitCheck(($last['filter_by'] ?? '') === 'supports_photo_upload:=true && (fits_vehicles:=5 || universal_fit:=true)', 'photo and vehicle filters compose without dropping either constraint');

$prompt = fitCall(fitAgent($port), 'effectiveSystemPrompt');
fitCheck(strpos($prompt, 'Vehicle fitment: the shopper has selected vehicle_id=5') !== false, 'system prompt states the selected-vehicle rule');
fitCheck(strpos($prompt, '2013 Ford F-150') === false, 'system prompt does not elevate the editable vehicle label into instructions');

$cloudTool = fitCall(fitAgent($port), 'executeTool', ['seekmodo_product_search', ['query' => 'brake primary', 'limit' => 8]]);
$cloudNames = array_column($cloudTool['products'] ?? [], 'name');
fitCheck($cloudNames === ['Front Brake Pad Set - Ford F-150', 'Universal Brake Cleaner'], 'cloud product search is filtered again in chat even when the gateway returns another vehicle\'s part');
fitCheck(($cloudTool['found'] ?? 0) === 2 && ($cloudTool['vehicle_filter']['found_before'] ?? 0) === 3, 'cloud product search records client-side fitment enforcement');

$fallback = fitCall(fitAgent($port), 'executeTool', ['seekmodo_product_search', ['query' => 'brake']]);
$names = array_column($fallback['products'] ?? [], 'name');
fitCheck($names === ['Front Brake Pad Set - Ford F-150', 'Universal Brake Cleaner'], 'local fallback keeps exact-fit and universal products only');
fitCheck(($fallback['products'][0]['fits_vehicles'] ?? []) === [5], 'fallback exact-fit product is marked for the selected vehicle');
fitCheck(($fallback['products'][1]['universal_fit'] ?? false) === true, 'fallback universal product is marked universal');
fitCheck(($fallback['vehicle']['vehicle_id'] ?? 0) === 5, 'fallback result carries the vehicle context');

$negative = fitCall(fitAgent($port), 'executeTool', ['seekmodo_product_search', ['query' => 'oil filter']]);
fitCheck(($negative['products'] ?? []) === [], 'local fallback does not offer another vehicle\'s oil filter');
fitCheck(($negative['mcp_fallback'] ?? '') === 'empty', 'fully incompatible fallback output stays empty');

$direct = fitCall(fitAgent($port), 'executeTool', ['mcp_product_search', ['name' => 'brake', 'limit' => 5]]);
$directNames = array_column($direct['products'] ?? [], 'products_name');
fitCheck($directNames === ['Front Brake Pad Set - Ford F-150', 'Universal Brake Cleaner'], 'direct MCP product search keeps exact-fit and universal products only');
fitCheck(($direct['vehicle_filter']['products_before'] ?? 0) === 4 && ($direct['vehicle_filter']['products_after'] ?? 0) === 2, 'direct MCP product search records the hard vehicle filter');
fitCheck(($direct['vehicle_filter']['unverified_products_excluded'] ?? 0) === 1, 'direct MCP product search excludes unverified fitment fail-closed');
fitCheck(($direct['products'][0]['fits_vehicles'] ?? []) === [5] && !empty($direct['products'][1]['universal_fit']), 'direct MCP product search annotates fitment metadata');

$directNegative = fitCall(fitAgent($port), 'executeTool', ['mcp_product_search', ['name' => 'oil filter', 'limit' => 5]]);
fitCheck(($directNegative['products'] ?? null) === [], 'direct MCP product search cannot return another vehicle\'s oil filter');
$resultsShape = fitCall(fitAgent($port), 'filterProductSearchForVehicle', [[
    'products' => [
        ['products_id' => 181, 'products_name' => 'Front Brake Pad Set - Ford F-150'],
        ['products_id' => 184, 'products_name' => 'Engine Oil Filter - Toyota Camry'],
    ],
    'results' => [
        ['products_id' => 181, 'products_name' => 'Front Brake Pad Set - Ford F-150'],
        ['products_id' => 184, 'products_name' => 'Engine Oil Filter - Toyota Camry'],
        ['products_id' => 183, 'products_name' => 'Universal Brake Cleaner'],
    ],
]]);
fitCheck(array_column($resultsShape['results'] ?? [], 'products_id') === [181, 183] && array_column($resultsShape['products'] ?? [], 'products_id') === [181], 'direct MCP products/results-shaped product search is filtered too');

$directGet = fitCall(fitAgent($port), 'executeTool', ['mcp_product_get', ['products_id' => 184]]);
fitCheck(($directGet['error'] ?? '') === 'product_does_not_fit_selected_vehicle' && !isset($directGet['product']), 'direct MCP product get blocks another vehicle\'s product details');
$fitGet = fitCall(fitAgent($port), 'executeTool', ['mcp_product_get', ['products_id' => 181]]);
fitCheck(!empty($fitGet['product']['fits_selected_vehicle']) && ($fitGet['product']['fits_vehicles'] ?? []) === [5], 'direct MCP product get annotates a fitting product');

$directResolve = fitCall(fitAgent($port), 'executeTool', ['mcp_product_resolve', ['model' => 'ZCTEST-CAMRY-OIL']]);
fitCheck(($directResolve['error'] ?? '') === 'product_does_not_fit_selected_vehicle' && !isset($directResolve['product']), 'direct MCP product resolve blocks another vehicle\'s product');

$sitemapDir = $store . '/sitemap-index';
mkdir($sitemapDir, 0777, true);
$sitemapRows = [
    ['products_id' => 181, 'url' => 'https://shop.example/index.php?main_page=product_info&products_id=181', 'name' => 'Front Brake Pad Set - Ford F-150'],
    ['products_id' => 182, 'url' => 'https://shop.example/index.php?main_page=product_info&products_id=182', 'name' => 'Rear Brake Pad Set - Toyota Camry'],
    ['products_id' => 183, 'url' => 'https://shop.example/index.php?main_page=product_info&products_id=183', 'name' => 'Universal Brake Cleaner'],
];
for ($i = 0; $i < 10; $i++) {
    $sitemapRows[] = ['products_id' => 190 + $i, 'url' => 'https://shop.example/index.php?main_page=product_info&products_id=' . (190 + $i), 'name' => 'Brake Brake Brake Camry Hardware ' . $i];
}
file_put_contents($sitemapDir . '/sitemap-index.json', json_encode($sitemapRows));
$sitemap = fitCall(fitAgent($port, $sitemapDir), 'executeTool', ['sitemap_find_product', ['query' => 'brake']]);
$sitemapNames = array_column($sitemap['results'] ?? [], 'name');
sort($sitemapNames);
fitCheck($sitemapNames === ['Front Brake Pad Set - Ford F-150', 'Universal Brake Cleaner'], 'sitemap product lookup keeps exact-fit and universal products only');
fitCheck(($sitemap['total'] ?? 0) === 2 && ($sitemap['vehicle_filter']['results_before'] ?? 0) === 13, 'sitemap product lookup records the hard vehicle filter');
fitCheck(($sitemap['vehicle_filter']['results_after'] ?? 0) === 2, 'sitemap fitment filtering runs before the ten-result display limit');

$agent = fitAgent($port, $sitemapDir);
$unsafeReply = '1. [Engine Oil Filter - Toyota Camry](https://shop.example/index.php?main_page=product_info&products_id=184)' . "\n" . 'Price: $12.99';
$guarded = fitCall($agent, 'replaceUnverifiedVehicleProductLinks', [$unsafeReply]);
fitCheck(strpos($guarded, 'Camry') === false && strpos($guarded, 'products_id=184') === false && strpos($guarded, 'not verified to fit') !== false, 'final reply guard removes another vehicle\'s linked oil filter');
$safeReply = '[Front Brake Pad Set - Ford F-150](https://shop.example/index.php?main_page=product_info&products_id=181)';
fitCheck(fitCall($agent, 'replaceUnverifiedVehicleProductLinks', [$safeReply]) === $safeReply, 'final reply guard preserves a fitting product link');

proc_terminate($server);
proc_close($server);
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($files as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
@rmdir($store);
exit($errors === 0 ? 0 : 1);
