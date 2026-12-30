<?php
declare(strict_types=1);

/**
 * Chat knowledge refresh triggers: EZ-Page and define-page saves map to
 * storefront URLs and POST them to the gateway's knowledge.refresh tool;
 * 409 is silent and every failure is logged without throwing. The last
 * section signs a real POST against a local capture server. Run:
 *
 *     php tests/test_chatbot_knowledge_refresh.php
 */

$errors = 0;
$passed = 0;
function krCheck(bool $ok, string $label): void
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

$root = dirname(__DIR__) . '/zc_plugins/SeekmodoAiChatbot/v1.1.15';

define('IS_ADMIN_FLAG', true);
define('HTTP_CATALOG_SERVER', 'http://shop.example');
define('HTTPS_CATALOG_SERVER', 'https://shop.example');
define('DIR_WS_CATALOG', '/store/');
define('DIR_WS_HTTPS_CATALOG', '/store/');
define('ENABLE_SSL_CATALOG', 'true');
define('FILENAME_EZPAGES', 'page');
define('FILENAME_EZPAGES_ADMIN', 'ezpages');
define('FILENAME_DEFINE_PAGES_EDITOR', 'define_pages_editor');

class base
{
    /** @var list<string> */
    public $attached = [];

    public function attach($observer, array $events): void
    {
        $this->attached = $events;
    }
}

/** Stand-in for Zen Cart's admin helper, including its &amp; output. */
function zen_catalog_href_link($page = '', $parameters = '', $connection = 'NONSSL')
{
    $base = $connection === 'SSL' ? HTTPS_CATALOG_SERVER . DIR_WS_HTTPS_CATALOG : HTTP_CATALOG_SERVER . DIR_WS_CATALOG;
    $link = $base . 'index.php?main_page=' . $page . ($parameters !== '' ? '&' . $parameters : '');
    return str_replace('&', '&amp;', $link);
}

function zen_catalog_base_link($connection = '')
{
    return $connection === 'SSL' ? HTTPS_CATALOG_SERVER . DIR_WS_HTTPS_CATALOG : HTTP_CATALOG_SERVER . DIR_WS_CATALOG;
}

$logFile = tempnam(sys_get_temp_dir(), 'kr-log');
ini_set('log_errors', '1');
ini_set('error_log', $logFile);
function krLog(): string
{
    global $logFile;
    clearstatcache();
    return (string) file_get_contents($logFile);
}

require_once $root . '/admin/includes/classes/observers/zcObserverSeekmodoAiChatbotKnowledgeRefresh.php';

use SeekmodoAiChatbot\KnowledgeRefresh;

// --- URL mapping ------------------------------------------------------
$_SERVER['REQUEST_METHOD'] = 'GET';
$observer = new zcObserverSeekmodoAiChatbotKnowledgeRefresh();
krCheck(
    $observer->attached === ['NOTIFY_ADMIN_EZPAGES_UPDATE_LANG_INSERT', 'NOTIFY_ADMIN_EZPAGES_UPDATE_LANG_UPDATE'],
    'observer attaches to the EZ-Page language insert/update notifiers'
);
require_once $root . '/catalog/includes/library/SeekmodoAiChatbot/SeekmodoTickets.php';
require_once $root . '/catalog/includes/library/SeekmodoAiChatbot/SeekmodoProductSearch.php';
require_once $root . '/catalog/includes/library/SeekmodoAiChatbot/KnowledgeRefresh.php';

krCheck(KnowledgeRefresh::ezPageUrl(7) === 'https://shop.example/store/index.php?main_page=page&id=7', 'EZ-Page maps to main_page=page&id=N with a decoded &');
krCheck(KnowledgeRefresh::ezPageUrl(0) === '', 'EZ-Page id 0 maps to nothing');
krCheck(KnowledgeRefresh::definePageUrl('define_privacy.php') === 'https://shop.example/store/index.php?main_page=privacy', 'define_privacy.php maps to main_page=privacy');
krCheck(KnowledgeRefresh::definePageUrl('define_shippinginfo.php') === 'https://shop.example/store/index.php?main_page=shippinginfo', 'define_shippinginfo.php maps to main_page=shippinginfo');
krCheck(KnowledgeRefresh::definePageUrl('define_conditions.php') === 'https://shop.example/store/index.php?main_page=conditions', 'define_conditions.php maps to main_page=conditions');
krCheck(KnowledgeRefresh::definePageUrl('define_page_2.php') === 'https://shop.example/store/index.php?main_page=page_2', 'define_page_2.php maps to main_page=page_2');
krCheck(KnowledgeRefresh::definePageUrl('define_main_page.php') === 'https://shop.example/store/', 'define_main_page.php maps to the storefront home');
foreach (['define_checkout_success.php', 'define_shopping_cart.php', 'define_page_not_found.php', 'define_ask_a_question.php'] as $skip) {
    krCheck(KnowledgeRefresh::definePageUrl($skip) === '', $skip . ' is not refreshed');
}
foreach (['!HACKER_ALERT!define_privacy.php', 'define_privacy.php.bak', 'privacy.php', ''] as $bad) {
    krCheck(KnowledgeRefresh::definePageUrl($bad) === '', 'unexpected filename "' . $bad . '" maps to nothing');
}

// --- Define files that are parts of another page ----------------------
// Mirrors numinix.com: about_us loads three define_about_us_* fragments
// by name, services_apis loads define_services_apis_custom.php through a
// FILENAME_ constant, and contact_us shows a fragment from its template.
$catalog = sys_get_temp_dir() . '/kr-catalog-' . getmypid();
$pages = $catalog . '/includes/modules/pages';
$pageFiles = [
    'includes/modules/pages/about_us/header_php.php' => "<?php\n\$fragments = ['define_about_us_about_numinix', 'define_about_us_team', 'define_about_us_values'];\n",
    'includes/modules/pages/about/header_php.php' => "<?php\n// older page that still shows the team blurb\n\$f = 'define_about_us_team';\n",
    'includes/modules/pages/services/header_php.php' => "<?php\n\$define_page = FILENAME_DEFINE_SERVICES;\n",
    'includes/modules/pages/services_apis/header_php.php' => "<?php\n\$define_page = zen_get_file_directory(\$dir, FILENAME_DEFINE_SERVICES_CUSTOM_APIS, 'false');\n\$extra = 'define_services_apis_custom';\n",
    'includes/modules/pages/privacy/header_php.php' => "<?php\n\$define_page = FILENAME_DEFINE_PRIVACY;\n",
    'includes/modules/pages/contact_us/header_php.php' => "<?php\n\$define_page = FILENAME_DEFINE_CONTACT_US;\n",
    'includes/templates/responsive/templates/tpl_contact_us_default.php' => "<?php require zen_get_file_directory(\$dir, 'define_store_hours.php', 'false'); ?>\n",
    'includes/modules/pages/shopping_cart/header_php.php' => "<?php\n\$notice = 'define_shopping_cart_notice';\n",
    'zc_plugins/Webinars/v1.0.0/catalog/includes/modules/pages/webinars/header_php.php' => "<?php\n\$define_page = FILENAME_DEFINE_WEBINARS;\n",
];
foreach ($pageFiles as $path => $php) {
    @mkdir(dirname($catalog . '/' . $path), 0777, true);
    file_put_contents($catalog . '/' . $path, $php);
}
define('FILENAME_DEFINE_SERVICES_CUSTOM_APIS', 'define_services_custom_apis');
$page = static function (string $file) use ($pages): string {
    return KnowledgeRefresh::definePageUrl($file, $pages);
};
$url = static fn (string $p): string => 'https://shop.example/store/index.php?main_page=' . $p;
krCheck($page('define_about_us_about_numinix.php') === $url('about_us'), 'a fragment named in a page module maps to that page');
krCheck($page('define_about_us_team.php') === $url('about_us'), 'a fragment two pages load maps to the closer page name');
krCheck($page('define_services_apis_custom.php') === $url('services_apis'), 'define_services_apis_custom.php maps to services_apis, the page that loads it');
krCheck($page('define_services_custom_apis.php') === $url('services_apis'), 'a fragment loaded through a FILENAME_ constant maps to its page, not the services prefix');
krCheck($page('define_contact_us_hours.php') === $url('contact_us'), 'a fragment no page module names maps to the longest page-name prefix');
krCheck($page('define_store_hours.php') === $url('contact_us'), 'a fragment a page template loads maps to that page');
krCheck($page('define_webinars.php') === $url('webinars'), 'a define file for an encapsulated plugin page maps to that page');
krCheck($page('define_privacy.php') === $url('privacy'), 'a define file named after its page still maps to that page');
krCheck($page('define_main_page.php') === 'https://shop.example/store/', 'define_main_page.php still maps to the storefront home');
krCheck($page('define_shopping_cart_notice.php') === '', 'a fragment of a skipped page is not refreshed');
krCheck($page('define_orphan_text.php') === '', 'a define file no page shows is left to the nightly crawl');
krCheck(KnowledgeRefresh::definePageUrl('define_about_us_team.php', $pages . '/missing') === $url('about_us_team'), 'an unreadable pages directory keeps the file-name mapping');
foreach (array_keys($pageFiles) as $path) {
    @unlink($catalog . '/' . $path);
    for ($dir = dirname($catalog . '/' . $path); strlen($dir) > strlen($catalog) && @rmdir($dir); $dir = dirname($dir)) {
    }
}
@rmdir($catalog);

// --- send(): batching, 409 silence, failures logged -------------------
$calls = [];
$respond = function (int $code, ?array $body) use (&$calls) {
    return static function (array $payload, ?int &$status = null) use ($code, $body, &$calls): ?array {
        $calls[] = $payload;
        $status = $code;
        return $body;
    };
};

$urls = [];
for ($i = 1; $i <= 25; $i++) {
    $urls[] = 'https://shop.example/store/index.php?main_page=page&id=' . $i;
}
$urls[] = $urls[0];
$urls[] = 'javascript:alert(1)';
$urls[] = '/relative/path';
$calls = [];
$out = KnowledgeRefresh::send($urls, $respond(200, ['refreshed' => 1]));
krCheck($out === 'sent', '2xx returns sent');
krCheck(count($calls) === 2 && count($calls[0]['urls']) === 20 && count($calls[1]['urls']) === 5, '25 unique URLs go out as batches of 20 and 5');
krCheck(array_keys($calls[0]) === ['urls'], 'payload is {"urls": [...]}');
krCheck(!in_array('javascript:alert(1)', $calls[0]['urls'], true) && !in_array('/relative/path', $calls[1]['urls'], true), 'non-absolute and non-http URLs are dropped');

$before = krLog();
$calls = [];
$out = KnowledgeRefresh::send($urls, $respond(409, null));
krCheck($out === 'disabled', '409 knowledge_crawl_disabled returns disabled');
krCheck(count($calls) === 1, '409 stops further batches');
krCheck(krLog() === $before, '409 writes nothing to the error log');

$out = KnowledgeRefresh::send(['https://shop.example/store/'], $respond(500, null));
krCheck($out === 'failed' && strpos(krLog(), 'knowledge.refresh failed (HTTP 500)') !== false, '500 returns failed and logs');
$out = KnowledgeRefresh::send(['https://shop.example/store/'], $respond(400, ['error' => 'url_not_on_tenant_site']));
krCheck($out === 'failed' && strpos(krLog(), 'knowledge.refresh failed (HTTP 400)') !== false, '400 url_not_on_tenant_site returns failed and logs');
$out = KnowledgeRefresh::send(['https://shop.example/store/'], static function (array $p, ?int &$s = null): ?array {
    throw new RuntimeException('boom');
});
krCheck($out === 'failed' && strpos(krLog(), 'RuntimeException: boom') !== false, 'a throwing transport is caught and logged');
krCheck(KnowledgeRefresh::send([], $respond(200, [])) === 'skipped', 'no URLs is skipped');
krCheck(KnowledgeRefresh::send(['https://shop.example/store/']) === 'skipped', 'unpaired store skips without calling the gateway');

// --- Observer: notifiers and POST detection ---------------------------
$calling = new stdClass();
$calls = [];
$observer = new zcObserverSeekmodoAiChatbotKnowledgeRefresh();
$observer->update($calling, 'NOTIFY_ADMIN_EZPAGES_UPDATE_LANG_INSERT', ['pages_id' => 12, 'languages_id' => 1]);
$observer->update($calling, 'NOTIFY_ADMIN_EZPAGES_UPDATE_LANG_INSERT', ['pages_id' => 12, 'languages_id' => 2]);
$observer->update($calling, 'NOTIFY_SOMETHING_ELSE', ['pages_id' => 99]);
krCheck($observer->flush($respond(200, [])) === 'sent', 'EZ-Page insert notifier queues a refresh');
krCheck(count($calls) === 1 && $calls[0]['urls'] === ['https://shop.example/store/index.php?main_page=page&id=12'], 'one URL per page across languages; unrelated events ignored');
krCheck($observer->flush($respond(200, [])) === 'skipped', 'flush empties the queue');

$calls = [];
$observer->update($calling, 'NOTIFY_ADMIN_EZPAGES_UPDATE_LANG_UPDATE', ['pages_id' => 3, 'languages_id' => 1]);
$observer->flush($respond(200, []));
krCheck(($calls[0]['urls'] ?? []) === ['https://shop.example/store/index.php?main_page=page&id=3'], 'EZ-Page update notifier queues a refresh');

$cases = [
    ['ezpages', 'POST', ['action' => 'deleteconfirm'], ['ezID' => '5'], ['https://shop.example/store/index.php?main_page=page&id=5'], 'EZ-Page delete'],
    ['ezpages', 'POST', ['action' => 'update_status'], ['ezID' => '6', 'new_status' => '0', 'fieldName' => 'status_toc'], ['https://shop.example/store/index.php?main_page=page&id=6'], 'EZ-Page status toggle'],
    ['define_pages_editor', 'POST', ['action' => 'save', 'lngdir' => 'english', 'filename' => 'define_page_3.php'], ['file_contents' => '<p>x</p>'], ['https://shop.example/store/index.php?main_page=page_3'], 'Define Pages Editor save'],
    ['ezpages', 'GET', ['action' => 'deleteconfirm'], ['ezID' => '5'], [], 'GET request'],
    ['ezpages', 'POST', ['action' => 'insert'], ['pages_id' => '5'], [], 'EZ-Page insert POST (handled by the notifier instead)'],
    ['define_pages_editor', 'POST', ['action' => 'save', 'lngdir' => 'english', 'filename' => 'define_checkout_success.php'], ['file_contents' => 'x'], [], 'checkout_success define page'],
    ['define_pages_editor', 'POST', ['action' => 'save', 'lngdir' => 'english', 'filename' => 'define_privacy.php'], [], [], 'define save without file_contents'],
    ['categories', 'POST', ['action' => 'deleteconfirm'], ['ezID' => '5'], [], 'other admin page'],
    ['categories', 'POST', ['action' => ['save']], [], [], 'array action'],
    ['ezpages', 'POST', ['action' => 'deleteconfirm'], ['ezID' => ['5']], [], 'array page id'],
    ['define_pages_editor', 'POST', ['action' => 'save', 'lngdir' => 'english', 'filename' => ['define_page_3.php']], ['file_contents' => 'x'], [], 'array filename'],
];
$warnings = [];
set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
    $warnings[] = $message;
    return true;
});
foreach ($cases as [$page, $method, $get, $post, $expected, $label]) {
    $calls = [];
    $observer->detectAdminPost($page, $method, $get, $post);
    $observer->flush($respond(200, []));
    $sent = $calls[0]['urls'] ?? [];
    krCheck($sent === $expected, $label . ($expected === [] ? ' sends nothing' : ' refreshes ' . $expected[0]));
}
restore_error_handler();
krCheck($warnings === [], 'admin POST detection raises no PHP warnings');

// --- Wire contract: signed POST to /v1/knowledge.refresh --------------
define('SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_ID', 'tenant-kr');
define('SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET', 'test-secret');

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'seekmodo-kr-' . getmypid();
@mkdir($tmpDir, 0777, true);
$captureFile = $tmpDir . DIRECTORY_SEPARATOR . 'capture.json';
$routerFile = $tmpDir . DIRECTORY_SEPARATOR . 'router.php';
$finishMarker = $tmpDir . DIRECTORY_SEPARATOR . 'finished.txt';
file_put_contents($routerFile, '<?php
if ($_SERVER["REQUEST_URI"] === "/finish") {
    // The CLI server, like mod_php, has no fastcgi_finish_request().
    define("IS_ADMIN_FLAG", true);
    class base { public function attach($o, array $e): void {} }
    require ' . var_export($root . '/admin/includes/classes/observers/zcObserverSeekmodoAiChatbotKnowledgeRefresh.php', true) . ';
    ob_start();
    header("Location: /done", true, 302);
    echo "redirecting";
    register_shutdown_function(function () {
        zcObserverSeekmodoAiChatbotKnowledgeRefresh::finishResponse();
        sleep(3);
        file_put_contents(' . var_export($finishMarker, true) . ', "done");
    });
    exit;
}
$h = function_exists("getallheaders") ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
file_put_contents(' . var_export($captureFile, true) . ', json_encode(["path" => $_SERVER["REQUEST_URI"], "body" => file_get_contents("php://input"), "headers" => $h]));
header("Content-Type: application/json");
if (strpos(file_get_contents("php://input"), "disabled") !== false) {
    http_response_code(409);
    echo json_encode(["error" => "knowledge_crawl_disabled"]);
    return;
}
echo json_encode(["refreshed" => 1, "status" => "ok"]);
');
$port = random_int(26001, 31000);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $routerFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
fclose($pipes[0]);
$ready = false;
for ($i = 0; $i < 50 && !$ready; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if (is_resource($fp)) {
        fclose($fp);
        $ready = true;
    } else {
        usleep(100000);
    }
}
define('SEEKMODO_AI_CHATBOT_SEEKMODO_URL', 'http://127.0.0.1:' . $port);
krCheck($ready, 'local capture server started');
if ($ready) {
    $out = KnowledgeRefresh::send(['https://shop.example/store/index.php?main_page=privacy']);
    $cap = json_decode((string) @file_get_contents($captureFile), true);
    $body = (string) ($cap['body'] ?? '');
    krCheck($out === 'sent', 'default transport returns sent on 200');
    krCheck(($cap['path'] ?? '') === '/v1/knowledge.refresh', 'POSTs /v1/knowledge.refresh');
    krCheck($body === '{"urls":["https://shop.example/store/index.php?main_page=privacy"]}', 'body is {"urls":[...]} with unescaped slashes');
    krCheck(($cap['headers']['x-seekmodo-tenant'] ?? '') === 'tenant-kr', 'tenant header sent');
    krCheck(($cap['headers']['x-seekmodo-signature'] ?? '') === hash_hmac('sha256', $body, 'test-secret'), 'body is HMAC-signed with the shared secret');

    $before = krLog();
    $out = KnowledgeRefresh::send(['https://shop.example/store/index.php?main_page=disabled']);
    krCheck($out === 'disabled' && krLog() === $before, 'real 409 from the gateway is a silent no-op');

    // --- Response finished before the gateway call on non-FPM hosts ---
    $ch = curl_init('http://127.0.0.1:' . $port . '/finish');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $start = microtime(true);
    $resp = curl_exec($ch);
    $elapsed = microtime(true) - $start;
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    krCheck($code === 302 && $resp === 'redirecting', 'finishResponse() delivers the buffered redirect');
    krCheck($elapsed < 2.0, sprintf('redirect arrives before the 3s post-response work (%.2fs)', $elapsed));
    for ($i = 0; $i < 60 && !is_file($finishMarker); $i++) {
        usleep(100000);
    }
    krCheck(is_file($finishMarker), 'work after finishResponse() still runs to completion');
    @unlink($finishMarker);
}
foreach ($pipes as $pipe) {
    if (is_resource($pipe)) {
        fclose($pipe);
    }
}
proc_terminate($server);
proc_close($server);
@unlink($captureFile);
@unlink($routerFile);
@rmdir($tmpDir);
@unlink($logFile);

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
