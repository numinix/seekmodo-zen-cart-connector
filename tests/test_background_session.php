<?php
/**
 * A background request must not undo what the shopper's own page load did.
 *
 * Zen Cart stores a session as one record without locking it. Each case loads
 * the session, lets another request change the stored record, and then ends
 * the background request.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/zc_plugins/Seekmodo/v1.6.0/catalog/includes/functions/numinix_seekmodo_endpoint_lib.php';
require $root . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/library/SeekmodoAiChatbot/ChatAgent.php';


if (!defined('DEFAULT_LANGUAGE')) {
    define('DEFAULT_LANGUAGE', 'en');
}
if (!defined('DEFAULT_CURRENCY')) {
    define('DEFAULT_CURRENCY', 'USD');
}
if (!class_exists('language')) {
    class language
    {
        public array $language = [];

        public function __construct(string $language = '')
        {
            $this->set_language($language);
        }

        public function set_language(string $language): void
        {
            $this->language = ['id' => 1, 'code' => 'en', 'directory' => 'english'];
        }

        public function get_browser_language(): void
        {
        }
    }
}

final class StoredSessions implements SessionHandlerInterface
{
    /** @var array<string, string> */
    public array $rows = [];
    public int $writes = 0;

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        // Zen Cart's query cache: the same query gets the first answer again.
        return $GLOBALS['queryCache']->answers[$id] ??= $this->rows[$id] ?? '';
    }

    public function write(string $id, string $data): bool
    {
        $this->rows[$id] = $data;
        $this->writes++;
        return true;
    }

    public function destroy(string $id): bool
    {
        unset($this->rows[$id]);
        return true;
    }

    public function gc(int $max): int
    {
        return 0;
    }
}

final class QueryCacheStandIn
{
    /** @var array<string, string> */
    public array $answers = [];

    public function reset(string $query): void
    {
        $this->answers = [];
    }
}

ob_start();
ini_set('session.use_cookies', '1');
ini_set('session.use_strict_mode', '0');
ini_set('session.serialize_handler', 'php_serialize');
$queryCache = new QueryCacheStandIn();
$store = new StoredSessions();
session_set_save_handler($store, true);
session_id('zctestsession');

$failed = 0;
$check = static function (string $label, bool $ok) use (&$failed, $store): void {
    fwrite(STDOUT, ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n");
    $failed += $ok ? 0 : 1;
};
/** Load a session with a full cart, then store what the order page leaves. */
$overlap = static function (?callable $afterLoad = null) use ($store, $queryCache): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_abort();
    }
    ini_set('session.use_cookies', '1');
    $queryCache->reset('ALL');
    $store->rows['zctestsession'] = serialize(['cart' => 'full', 'gone' => 1, 'numinix_seekmodo_profile' => 'old']);
    session_start();
    if ($afterLoad !== null) {
        $afterLoad();
    }
    $store->rows['zctestsession'] = serialize(['cart' => 'empty', 'order_number_created' => 7, 'gone' => 1, 'numinix_seekmodo_profile' => 'old']);
    $store->writes = 0;
};
$stored = static fn (): array => unserialize($store->rows['zctestsession']);
$sessionCookie = static function (?string $value): void {
    if ($value === null) {
        unset($_COOKIE[session_name()]);
        return;
    }
    $_COOKIE[session_name()] = $value;
};

$sessionCookie('zctestsession');
$overlap('numinix_seekmodo_endpoint_session');
numinix_seekmodo_endpoint_session();
$check('connector: an endpoint that changes nothing saves nothing', $store->writes === 0 && $stored()['cart'] === 'empty');

$sessionCookie('zctestsession');
$overlap('numinix_seekmodo_endpoint_session');
$_SESSION['numinix_seekmodo_profile'] = 'new';
$_SESSION['numinix_seekmodo_added'] = 1;
unset($_SESSION['gone']);
numinix_seekmodo_endpoint_session();
$check('connector: its own changes are saved onto the newer session', $stored() === [
    'cart' => 'empty', 'order_number_created' => 7, 'numinix_seekmodo_profile' => 'new', 'numinix_seekmodo_added' => 1,
]);
$check('connector: the session is closed afterwards', session_status() !== PHP_SESSION_ACTIVE);
$check('connector: reopening the browser-supplied session does not resend its cookie', ini_get('session.use_cookies') === '0');

$sessionCookie(null);
$overlap('numinix_seekmodo_endpoint_session');
$_SESSION['numinix_seekmodo_profile'] = 'new';
numinix_seekmodo_endpoint_session();
$check('connector: a new visitor can still receive the first session cookie', ini_get('session.use_cookies') === '1');

$sessionCookie('zctestsession');
$overlap();
\SeekmodoAiChatbot\ChatAgent::openSession();
$_SESSION['seekmodo_ai_owned_sessions']['chat'] = 1;
session_write_close();
$check('chatbot: a new chat is recorded on the newer session', $stored()['cart'] === 'empty'
    && $stored()['order_number_created'] === 7 && isset($stored()['seekmodo_ai_owned_sessions']['chat']));
$check('chatbot: reopening the browser-supplied session does not resend its cookie', ini_get('session.use_cookies') === '0');

$sessionCookie('different-session');
$overlap();
\SeekmodoAiChatbot\ChatAgent::openSession();
session_write_close();
$check('chatbot: a session not supplied by the browser can still send its cookie', ini_get('session.use_cookies') === '1');

// When the endpoint closed the first copy without saving it, reopening an
// expired row must not wipe the language/currency values Zen Cart filled
// while booting this request. Shopper-owned state still comes only from the
// stored row.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}
ini_set('session.use_cookies', '1');
$queryCache->reset('ALL');
$store->rows['zctestsession'] = serialize([]);
session_start();
$_SESSION['language'] = 'german';
$_SESSION['languages_code'] = 'de';
$_SESSION['currency'] = 'EUR';
$_SESSION['cart'] = 'in-memory-only';
\SeekmodoAiChatbot\ChatAgent::openSession();
$check('chatbot: reopening keeps request language values when the stored row has none', ($_SESSION['language'] ?? '') === 'german'
    && ($_SESSION['languages_code'] ?? '') === 'de' && ($_SESSION['currency'] ?? '') === 'EUR');
$check('chatbot: reopening never keeps an in-memory cart over the stored row', !isset($_SESSION['cart']));
session_write_close();

// With no request values at all, the reopen still gives core mail/template
// helpers a safe fresh-session language and currency instead of leaving the
// keys missing.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}
ini_set('session.use_cookies', '1');
$queryCache->reset('ALL');
$store->rows['zctestsession'] = serialize([]);
session_start();
\SeekmodoAiChatbot\ChatAgent::openSession();
$check('chatbot: reopening restores missing session language/currency context', ($_SESSION['language'] ?? '') === 'english'
    && ($_SESSION['languages_code'] ?? '') === 'en' && ($_SESSION['currency'] ?? '') === 'USD');
session_write_close();

exit($failed === 0 ? 0 : 1);
