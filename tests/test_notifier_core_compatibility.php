<?php
declare(strict_types=1);

/**
 * Regression coverage for Zen Cart core notifier compatibility in the
 * shipping v1.3.116/v1.1.3 trees.
 *
 * Stock cores use NOTIFIER_CART_ADD_CART_END (not the NOTIFY_* spelling),
 * stock templates fire NOTIFY_FOOTER_END (not NOTIFY_FOOTER_SCRIPTS), and
 * Zen Cart 1.5.7 lacks NOTIFY_SEARCH_RESULTS. This test verifies the
 * connector attaches the stock spellings and that the 1.5.7 fallback
 * rewrites $GLOBALS['listing_sql'] before splitPageResults is constructed.
 *
 *     php tests/test_notifier_core_compatibility.php
 */

$errors = 0;
$passed = 0;
function notifierCheck(bool $ok, string $label): void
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

if (!class_exists('base')) {
    abstract class base
    {
        /** @var array<int, array{0:string}> */
        public array $attached = [];

        public function attach($observer, array $eventIDs): void
        {
            foreach ($eventIDs as $eventID) {
                $this->attached[] = [(string) $eventID];
            }
        }
    }
}

if (!defined('PROJECT_VERSION_MAJOR')) {
    define('PROJECT_VERSION_MAJOR', '1');
}
if (!defined('PROJECT_VERSION_MINOR')) {
    define('PROJECT_VERSION_MINOR', '5.7c');
}
if (!defined('TABLE_PRODUCTS')) {
    define('TABLE_PRODUCTS', 'products');
    define('TABLE_PRODUCTS_DESCRIPTION', 'products_description');
    define('TABLE_MANUFACTURERS', 'manufacturers');
    define('TABLE_SPECIALS', 'specials');
}
if (!defined('MAX_DISPLAY_PRODUCTS_LISTING')) {
    define('MAX_DISPLAY_PRODUCTS_LISTING', 20);
}
if (!defined('NUMINIX_SEEKMODO_DEBUG')) {
    define('NUMINIX_SEEKMODO_DEBUG', 'false');
}

$GLOBALS['test_run_search_calls'] = [];
$GLOBALS['test_add_to_cart_calls'] = [];

function numinix_seekmodo_enabled(): bool
{
    return true;
}

function numinix_seekmodo_run_search(array $params): ?array
{
    $GLOBALS['test_run_search_calls'][] = $params;
    return [
        'products' => [42, 17, 88],
        'total' => 3,
    ];
}

function numinix_seekmodo_mirror_add_to_cart(int $productsId, array $opts = []): void
{
    $GLOBALS['test_add_to_cart_calls'][] = [
        'products_id' => $productsId,
        'opts' => $opts,
    ];
}

require_once __DIR__ . '/../zc_plugins/Seekmodo/v1.3.116/catalog/includes/classes/observers/NuminixSeekmodoObserver.php';

if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

$observer = new NuminixSeekmodoObserver();
$attached = array_map(static function (array $row): string {
    return $row[0];
}, $observer->attached);

notifierCheck(
    in_array('NOTIFIER_CART_ADD_CART_END', $attached, true),
    'connector attaches stock NOTIFIER_CART_ADD_CART_END'
);
notifierCheck(
    !in_array('NOTIFY_CART_ADD_CART_END', $attached, true),
    'connector does not attach nonexistent NOTIFY_CART_ADD_CART_END'
);
notifierCheck(
    in_array('NOTIFY_SEARCH_ORDERBY_STRING', $attached, true),
    'connector attaches zc157 search fallback hook'
);
notifierCheck(
    in_array('NOTIFY_SEARCH_RESULTS', $attached, true),
    'connector retains zc158/zc200 search results hook'
);

// Zen Cart 1.5.7 fallback: NOTIFY_SEARCH_ORDERBY_STRING fires before
// splitPageResults. Rewriting the global listing SQL there means the real
// constructor paginates the gateway/enhanced-native query itself.
$_GET = ['keyword' => 'awning'];
$_POST = [];
$_SESSION = ['languages_id' => 1];
$nativeSql = 'SELECT p.products_id FROM products p WHERE p.products_status = 1 ORDER BY p.products_sort_order';
$GLOBALS['listing_sql'] = $nativeSql;
$param1 = $nativeSql;
$param2 = null;
$param3 = null;
$emitter = new class extends base {};
$observer->update($emitter, 'NOTIFY_SEARCH_ORDERBY_STRING', $param1, $param2, $param3);

$rewritten = (string) ($GLOBALS['listing_sql'] ?? '');
notifierCheck(
    count($GLOBALS['test_run_search_calls']) === 1,
    'zc157 fallback calls search helper once'
);
notifierCheck(
    $rewritten !== $nativeSql && strpos($rewritten, '/* numinix_seekmodo_observer */') !== false,
    'zc157 fallback rewrites global listing SQL before pagination'
);
notifierCheck(
    strpos($rewritten, 'p.products_id IN (42,17,88)') !== false,
    'zc157 rewritten SQL preserves ranked product id order'
);
notifierCheck(
    strpos($rewritten, 'ORDER BY FIELD(p.products_id, 42,17,88)') !== false,
    'zc157 rewritten SQL preserves relevance ordering'
);
notifierCheck(
    ($_SESSION['_numinix_seekmodo_serp_positions'][42] ?? 0) === 1,
    'zc157 fallback seeds click position map'
);

// Stock notifier shape across zc157/zc158/zc201:
// notify(NOTIFIER_CART_ADD_CART_END, null, products_id, qty, ...).
$_GET = ['products_id' => '1231'];
$_POST = ['products_id' => '1231', 'cart_quantity' => '1'];
$nullParam = null;
$productsParam = 1231;
$qtyParam = 2;
$observer->update($emitter, 'NOTIFIER_CART_ADD_CART_END', $nullParam, $productsParam, $qtyParam);
notifierCheck(
    count($GLOBALS['test_add_to_cart_calls']) === 1,
    'stock cart notifier emits one add_to_cart event'
);
notifierCheck(
    ($GLOBALS['test_add_to_cart_calls'][0]['products_id'] ?? 0) === 1231,
    'stock cart notifier keeps products_id distinct from qty'
);
notifierCheck(
    ($GLOBALS['test_add_to_cart_calls'][0]['opts']['qty'] ?? null) === 2,
    'stock cart notifier uses notifier qty rather than SEO request state'
);

// Fork legacy shape: (products_id, qty). This remains supported without
// reintroducing the nonexistent NOTIFY_-prefixed stock hook.
$GLOBALS['test_add_to_cart_calls'] = [];
$_GET = ['products_id' => '77'];
$_POST = ['cart_quantity' => '3'];
$legacyProductsParam = 77;
$legacyQtyParam = 3;
$unusedParam = null;
$observer->update($emitter, 'NOTIFIER_CART_ADD_CART_END', $legacyProductsParam, $legacyQtyParam, $unusedParam);
notifierCheck(
    count($GLOBALS['test_add_to_cart_calls']) === 1
    && ($GLOBALS['test_add_to_cart_calls'][0]['products_id'] ?? 0) === 77
    && ($GLOBALS['test_add_to_cart_calls'][0]['opts']['qty'] ?? null) === 3,
    'legacy fork cart notifier arity still resolves product and qty'
);

$chatbotObserver = (string) file_get_contents(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v1.1.3/catalog/includes/classes/observers/ChatbotWidgetObserver.php');
$chatbotGenesis = (string) file_get_contents(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v1.1.3/catalog/includes/templates/genesis/jscript/seekmodo_ai_chatbot.php');
notifierCheck(
    strpos($chatbotObserver, "'NOTIFY_FOOTER_END'") !== false,
    'chatbot widget attaches stock NOTIFY_FOOTER_END fallback'
);
notifierCheck(
    strpos($chatbotObserver, "'NOTIFY_FOOTER_SCRIPTS'") === false
    && strpos($chatbotGenesis, "'NOTIFY_FOOTER_SCRIPTS'") === false,
    'chatbot widget no longer invokes nonexistent NOTIFY_FOOTER_SCRIPTS'
);

$forbiddenHooks = [
    'NOTIFY_CART_ADD_CART_END',
    'NOTIFY_FOOTER_SCRIPTS',
    'NOTIFY_NEW_PLUGIN_RELEASE',
];
$forbiddenHits = [];
foreach (['zc_plugins/Seekmodo/v1.3.116', 'zc_plugins/SeekmodoAiChatbot/v1.1.3'] as $root) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
            continue;
        }
        $text = (string) file_get_contents($file->getPathname());
        foreach ($forbiddenHooks as $hook) {
            if (strpos($text, $hook) !== false) {
                $forbiddenHits[] = $hook . ' in ' . $file->getPathname();
            }
        }
    }
}
notifierCheck(
    $forbiddenHits === [],
    'shipping PHP contains none of the nonexistent stock notifier names'
    . ($forbiddenHits === [] ? '' : ': ' . implode(', ', $forbiddenHits))
);

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
