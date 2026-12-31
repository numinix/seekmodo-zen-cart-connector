<?php

declare(strict_types=1);

// SM-283: the copy of the store's vehicle list, uploads that carry it, and
// searches narrowed to the shopper's vehicle. The gateway answers below have
// the shape of TenantFitmentStore::changesSince(): a boolean `deleted`, and no
// cursor on the last page.

const TABLE_CONFIGURATION = 'zen_configuration';
const DB_PREFIX = 'zen_';
const NUMINIX_SEEKMODO_TENANT_ID = 'tenant-a';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn () => '2026-12-27 00:00:00', 0);
$pdo->exec('CREATE TABLE zen_configuration (configuration_key TEXT, configuration_value TEXT, configuration_title TEXT,'
    . ' configuration_description TEXT, configuration_group_id INT, sort_order INT, date_added TEXT)');

final class FitmentRows
{
    public bool $EOF = true;
    public array $fields = [];

    public function __construct(private array $rows)
    {
        $this->MoveNext();
    }

    public function MoveNext(): void
    {
        $row = array_shift($this->rows);
        $this->EOF = $row === null;
        $this->fields = $row ?? [];
    }
}

$db = new class ($pdo) {
    public array $sql = [];

    public function __construct(private PDO $pdo)
    {
    }

    public function Execute(string $sql): FitmentRows
    {
        $this->sql[] = $sql;
        return new FitmentRows($this->pdo->query(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql))->fetchAll(PDO::FETCH_ASSOC));
    }
};

function zen_db_input(string $value): string
{
    return str_replace("'", "''", $value);
}

$fitment = ['enabled' => true];
$mode = 'enforce';
$attempt = true;
$answers = [];
$calls = [];
function numinix_seekmodo_ui_config(?string $section = null): array
{
    return $section === 'fitment' ? $GLOBALS['fitment'] : [];
}
function numinix_seekmodo_effective_mode(): string
{
    return $GLOBALS['mode'];
}
function numinix_seekmodo_should_attempt_gateway_search(): bool
{
    return $GLOBALS['attempt'];
}
function numinix_seekmodo_tool(string $name, array $body, ?int $timeoutMs = null): ?array
{
    $GLOBALS['calls'][] = [$name, $body];
    return array_shift($GLOBALS['answers']);
}

$trees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR);
usort($trees, static fn ($a, $b) => version_compare(basename($a), basename($b)));
$functions = end($trees) . '/catalog/includes/functions/';
foreach (['log', 'search', 'indexer', 'vehicle'] as $lib) {
    require $functions . 'numinix_seekmodo_' . $lib . '_lib.php';
}

$count = 0;
function check($expected, $actual, string $what): void
{
    $GLOBALS['count']++;
    if ($expected !== $actual) {
        throw new RuntimeException($what . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function row(int $product, int $vehicle, string $at, bool $deleted = false): array
{
    return ['product_id' => $product, 'seekmodo_vehicle_id' => $vehicle, 'engine_trans_code' => null,
        'source' => 'csv', 'deleted' => $deleted, 'updated_at' => $at];
}
function queued(bool $empty = true): array
{
    $ids = _numinix_seekmodo_config_json_queue_read('NUMINIX_SEEKMODO_DIRTY_PRODUCTS');
    if ($empty) {
        _numinix_seekmodo_config_json_queue_write('NUMINIX_SEEKMODO_DIRTY_PRODUCTS', []);
    }
    sort($ids);
    return $ids;
}
function stamp(array $products): array
{
    return numinix_seekmodo_fitment_stamp($products);
}

// A store that never switches fitment on: no request, no table, no extra fields.
$fitment = ['enabled' => false];
check(['ok' => true, 'rows' => 0, 'queued' => 0], numinix_seekmodo_fitment_sync(), 'off: sync');
check([], $calls, 'off: no request');
check([['id' => '10']], stamp([['id' => '10']]), 'off: product unchanged');
check([], array_values(array_filter($db->sql, static fn ($s) => str_contains($s, 'seekmodo_fitment'))), 'off: table untouched');

// First sync, two pages.
$fitment = ['enabled' => true];
$answers = [
    ['rows' => [row(10, 5, '2026-12-01 00:00:00'), row(10, 6, '2026-12-01 00:00:00')], 'next_cursor' => '2026-12-01 00:00:00|6|10', 'has_more' => true],
    ['rows' => [row(11, 0, '2026-12-02 00:00:00'), row(12, 5, '2026-12-02 00:00:00')], 'next_cursor' => null, 'has_more' => false],
];
check(['ok' => true, 'rows' => 4, 'queued' => 3], numinix_seekmodo_fitment_sync(), 'first sync');
check(false, isset($calls[0][1]['cursor']), 'first page has no cursor');
check('2026-12-01 00:00:00|6|10', $calls[1][1]['cursor'], 'second page cursor');
check([10, 11, 12], queued(), 'changed products queued');
check(
    [
        ['id' => '10', 'fits_vehicles' => [5, 6], 'universal_fit' => false],
        ['products_id' => 11, 'fits_vehicles' => [], 'universal_fit' => true],
        ['id' => '99', 'fits_vehicles' => [], 'universal_fit' => false],
        ['id' => '10', 'fits_vehicles' => [77]],
    ],
    stamp([['id' => '10'], ['products_id' => 11], ['id' => '99'], ['id' => '10', 'fits_vehicles' => [77]]]),
    'uploads carry vehicles'
);

// The next run starts at the last second and queues only what changed.
$answers = [['rows' => [row(11, 0, '2026-12-02 00:00:00'), row(12, 5, '2026-12-02 00:00:00'), row(10, 6, '2026-12-03 00:00:00', true)],
    'next_cursor' => null, 'has_more' => false]];
numinix_seekmodo_fitment_sync();
check('2026-12-02 00:00:00|0|0', end($calls)[1]['cursor'], 'continues at the last second');
check([10], queued(), 'only the changed product queued');
check([5], stamp([['id' => '10']])[0]['fits_vehicles'], 'removed vehicle is gone');

// A failed request keeps the position.
$answers = [null];
check('gateway_failure', numinix_seekmodo_fitment_sync()['error'] ?? null, 'failure reported');
$answers = [['rows' => [], 'next_cursor' => null, 'has_more' => false]];
numinix_seekmodo_fitment_sync();
check('2026-12-03 00:00:00|0|0', end($calls)[1]['cursor'], 'position kept after a failure');

// Switched off again: uploads still carry vehicles.
$fitment = ['enabled' => false];
check([5], stamp([['id' => '10']])[0]['fits_vehicles'], 'off: vehicles kept');
$fitment = ['enabled' => true];

// Another Seekmodo account: old rows go, and their products are uploaded again.
$pdo->exec("UPDATE zen_configuration SET configuration_value = '{\"tenant\":\"tenant-b\",\"cursor\":\"x|0|0\"}'"
    . " WHERE configuration_key = 'NUMINIX_SEEKMODO_FITMENT_STATE'");
check([['id' => '10']], stamp([['id' => '10']]), 'another account: its rows are not used');
$answers = [['rows' => [row(20, 8, '2026-12-05 00:00:00')], 'next_cursor' => null, 'has_more' => false]];
numinix_seekmodo_fitment_sync();
check(false, isset(end($calls)[1]['cursor']), 'another account: starts over');
check([10, 11, 12, 20], queued(), 'another account: old and new products queued');
check([], stamp([['id' => '10']])[0]['fits_vehicles'], 'another account: old rows dropped');

// A large import does not outgrow the queue, and keeps what was waiting.
_numinix_seekmodo_config_json_queue_write('NUMINIX_SEEKMODO_DIRTY_PRODUCTS', [7]);
$answers = [];
for ($page = 0; $page < 6; $page++) {
    $rows = [];
    for ($i = 1; $i <= 1000; $i++) {
        $rows[] = row(1000 + $page * 1000 + $i, 5, '2026-12-06 00:00:00');
    }
    $answers[] = ['rows' => $rows, 'next_cursor' => $page < 5 ? "2026-12-06 00:00:00|5|$page" : null, 'has_more' => $page < 5];
}
check(4999, numinix_seekmodo_fitment_sync()['queued'], 'queue is capped');
check(true, in_array(7, queued(), true), 'waiting product kept');
check([5], stamp([['id' => '7000']])[0]['fits_vehicles'], 'products past the cap still get vehicles on upload');

// The shopper's vehicle.
$fits = '(fits_vehicles:=5 || universal_fit:=true)';
$_COOKIE = ['seekmodo_vehicle' => '{"vehicle_id":5,"label":"2013 Ford F-150"}'];
check(['vehicle_id' => 5, 'label' => '2013 Ford F-150'], numinix_seekmodo_search_vehicle(), 'vehicle read from the cookie');
$payload = _numinix_seekmodo_build_search_payload(['keyword' => 'brake']);
check($fits, $payload['filter_by'], 'search filter');
$payload = _numinix_seekmodo_build_search_payload(['keyword' => 'brake', 'pfrom' => '10']);
check(true, str_ends_with($payload['filter_by'], ' && ' . $fits) && str_contains($payload['filter_by'], 'price'), 'price and vehicle both apply');
check($fits, substr(_numinix_seekmodo_build_suggest_payload('brake')['serp_passthrough']['filter_by'], 1, -1), 'suggestion filter');
$suggest = _numinix_seekmodo_build_suggest_payload('4-6340-20');
check(true, str_contains($suggest['serp_passthrough']['filter_by'], 'model:=')
    && str_ends_with($suggest['serp_passthrough']['filter_by'], ') && (' . $fits . ')'), 'part number and vehicle both apply');

$none = static function (string $what): void {
    check(null, numinix_seekmodo_search_vehicle(), $what);
    check(false, isset(_numinix_seekmodo_build_search_payload(['keyword' => 'brake'])['filter_by']), $what . ': no filter');
};
$_COOKIE['seekmodo_vehicle_off'] = '1';
$none('search all products');
unset($_COOKIE['seekmodo_vehicle_off']);
$_GET = ['seekmodo_no_vehicle_filter' => '1'];
$none('search all products link');
$_GET = [];
$mode = 'shadow';
$none('shadow mode');
$mode = 'enforce';
$attempt = false;
$none('unpaired or plan lapsed');
$attempt = true;
$fitment = ['enabled' => false];
$none('fitment off');
$fitment = ['enabled' => true];
$GLOBALS['_numinix_seekmodo_vehicle_unavailable'] = true;
$none('no answer from Seekmodo');
unset($GLOBALS['_numinix_seekmodo_vehicle_unavailable']);
foreach (['junk', '{"vehicle_id":"5 || price:>0"}', '{"vehicle_id":[5]}', '{"vehicle_id":-5}', '[]', '7'] as $cookie) {
    $_COOKIE['seekmodo_vehicle'] = $cookie;
    $id = numinix_seekmodo_search_vehicle()['vehicle_id'] ?? 0;
    check(true, $id === 0 || $id === 5, 'cookie ' . $cookie);
    check(false, str_contains(numinix_seekmodo_vehicle_filter_by(), 'price'), 'cookie cannot add a filter: ' . $cookie);
}
$_COOKIE = ['seekmodo_vehicle' => ['x']];
$none('array cookie');

// Lookups.
$vehicle = ['vehicle_id' => 5, 'year' => '2009-2014', 'make' => 'Ford', 'model' => 'F-150', 'product_count' => 3];
$answers = [['resolved' => true, 'vehicle' => $vehicle]];
check(['ok' => true, 'vehicle' => ['vehicle_id' => 5, 'label' => '2013 Ford F-150']], numinix_seekmodo_vehicle_resolve(2013, 'ford', 'f-150'), 'resolve');
$answers = [['resolved' => true, 'vehicle' => ['product_count' => 0] + $vehicle], ['resolved' => false, 'vehicle' => null], null];
check('no_parts_for_vehicle', numinix_seekmodo_vehicle_resolve(2013, 'Ford', 'F-150')['error'], 'vehicle without parts');
check('no_parts_for_vehicle', numinix_seekmodo_vehicle_resolve(2013, 'Ford', 'Pinto')['error'], 'unknown vehicle');
check('vehicle_unavailable', numinix_seekmodo_vehicle_resolve(2013, 'Ford', 'F-150')['error'], 'no answer');
$clearPickerCache = static function (array $narrow): void {
    $key = _numinix_seekmodo_vehicle_cache_key('picker', $narrow);
    $dir = _numinix_seekmodo_search_cache_dir();
    if ($dir !== null) {
        @unlink($dir . '/' . sha1($key) . '.cache');
    }
    if (function_exists('apcu_delete')) {
        @apcu_delete($key);
    }
};
$toolNames = static function (int $from): array {
    return array_map(static fn ($call) => $call[0], array_slice($GLOBALS['calls'], $from));
};

$clearPickerCache(['year' => 2007, 'make' => 'honda']);
$answers = [
    ['resolved' => true, 'vehicle' => ['vehicle_id' => 901, 'year' => '2007-2008', 'make' => 'Honda', 'model' => 'Civic', 'product_count' => 8]],
    ['models' => [['value' => 'Civic', 'label' => 'Civic', 'seekmodo_vehicle_ids' => [901, 902]]]],
    ['found' => true, 'vehicle' => ['vehicle_id' => 901, 'year_start' => 2007, 'year_end' => 2008, 'make_name' => 'Honda', 'model_name' => 'Civic', 'product_count' => 8]],
    ['found' => true, 'vehicle' => ['vehicle_id' => 902, 'year_start' => 2007, 'year_end' => 2012, 'make_name' => 'Honda', 'model_name' => 'Civic', 'product_count' => 5]],
];
$before = count($calls);
check(
    ['ok' => true, 'vehicle' => ['vehicle_id' => 902, 'label' => '2007-2012 Honda Civic']],
    numinix_seekmodo_vehicle_resolve(2007, 'honda', 'civic', 2012),
    'overlapping range resolves to the selected end year'
);
check(
    ['fitment.resolve', 'vehicles.picker.options', 'vehicle.taxonomy.lookup', 'vehicle.taxonomy.lookup'],
    $toolNames($before),
    'overlapping range verifies candidate taxonomy rows'
);

$clearPickerCache(['year' => 2013, 'make' => 'honda']);
$answers = [
    ['resolved' => true, 'vehicle' => ['vehicle_id' => 903, 'year' => '2013-2015', 'make' => 'Honda', 'model' => 'Civic', 'product_count' => 8]],
    ['models' => [['value' => 'Civic', 'label' => 'Civic', 'seekmodo_vehicle_ids' => [903, 904]]]],
    ['found' => true, 'vehicle' => ['vehicle_id' => 903, 'year_start' => 2013, 'year_end' => 2015, 'make_name' => 'Honda', 'model_name' => 'Civic', 'product_count' => 8]],
    ['found' => true, 'vehicle' => ['vehicle_id' => 904, 'year_start' => 2013, 'year_end' => null, 'make_name' => 'Honda', 'model_name' => 'Civic', 'product_count' => 5]],
];
check(
    ['ok' => true, 'vehicle' => ['vehicle_id' => 904, 'label' => '2013 Honda Civic']],
    numinix_seekmodo_vehicle_resolve(2013, 'honda', 'civic', 2013),
    'single-year picker row stays exact'
);

$answers = [['resolved' => true, 'vehicle' => ['vehicle_id' => 905, 'year' => '2009-2011', 'make' => 'Ford', 'model' => 'Focus', 'product_count' => 4]]];
$before = count($calls);
check(
    ['ok' => true, 'vehicle' => ['vehicle_id' => 905, 'label' => '2009-2011 Ford Focus']],
    numinix_seekmodo_vehicle_resolve(2009, 'ford', 'focus', 2011),
    'exact first resolver answer is used'
);
check(['fitment.resolve'], $toolNames($before), 'exact first resolver answer needs no taxonomy lookups');

$clearPickerCache(['year' => 2001, 'make' => 'honda']);
$answers = [
    ['resolved' => true, 'vehicle' => ['vehicle_id' => 906, 'year' => '2001-2003', 'make' => 'Honda', 'model' => 'Civic', 'product_count' => 3]],
    ['models' => [['value' => 'Civic', 'label' => 'Civic', 'seekmodo_vehicle_ids' => [906]]]],
    ['found' => true, 'vehicle' => ['vehicle_id' => 906, 'year_start' => 2001, 'year_end' => 2003, 'make_name' => 'Honda', 'model_name' => 'Civic', 'product_count' => 3]],
];
check('no_parts_for_vehicle', numinix_seekmodo_vehicle_resolve(2001, 'honda', 'civic', 2005)['error'], 'overlapping vehicle is not borrowed');

$before = count($calls);
foreach (['short', '1FTFW1ET5DFC10I12', ''] as $vin) {
    check('invalid_vin', numinix_seekmodo_vehicle_from_vin($vin)['error'], 'VIN ' . $vin);
}
check($before, count($calls), 'an invalid VIN is not looked up');

// Suggestions are off here, as they always are on the command line. The picker
// must still show, or a remembered vehicle would filter with no way to remove it.
class base
{
    public function attach(...$args): void
    {
    }
}
function numinix_seekmodo_endpoint_url(string $endpoint): string
{
    return '/index.php?seekmodo_endpoint=' . $endpoint;
}
require dirname($functions) . '/classes/observers/NuminixSeekmodoSuggestObserver.php';
$head = static function (): string {
    $page = null;
    ob_start();
    (new NuminixSeekmodoSuggestObserver())->update($page, 'NOTIFY_HTML_HEAD_END');
    return (string) ob_get_clean();
};
$pickerHead = $head();
check(true, str_contains($pickerHead, 'Remove vehicle'), 'suggestions off: picker shown');
check(true, str_contains($pickerHead, 'item.year_start'), 'picker reads the gateway range-start field');
$fitment = ['enabled' => false];
check('', $head(), 'suggestions and fitment off: nothing printed');

echo "PASS vehicle fitment ($count checks)\n";
