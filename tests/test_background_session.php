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
require $root . '/zc_plugins/SeekmodoAiChatbot/v1.1.14/catalog/includes/library/SeekmodoAiChatbot/ChatAgent.php';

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
ini_set('session.use_cookies', '0');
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

$overlap('numinix_seekmodo_endpoint_session');
numinix_seekmodo_endpoint_session();
$check('connector: an endpoint that changes nothing saves nothing', $store->writes === 0 && $stored()['cart'] === 'empty');

$overlap('numinix_seekmodo_endpoint_session');
$_SESSION['numinix_seekmodo_profile'] = 'new';
$_SESSION['numinix_seekmodo_added'] = 1;
unset($_SESSION['gone']);
numinix_seekmodo_endpoint_session();
$check('connector: its own changes are saved onto the newer session', $stored() === [
    'cart' => 'empty', 'order_number_created' => 7, 'numinix_seekmodo_profile' => 'new', 'numinix_seekmodo_added' => 1,
]);
$check('connector: the session is closed afterwards', session_status() !== PHP_SESSION_ACTIVE);

$overlap();
\SeekmodoAiChatbot\ChatAgent::openSession();
$_SESSION['seekmodo_ai_owned_sessions']['chat'] = 1;
session_write_close();
$check('chatbot: a new chat is recorded on the newer session', $stored()['cart'] === 'empty'
    && $stored()['order_number_created'] === 7 && isset($stored()['seekmodo_ai_owned_sessions']['chat']));

exit($failed === 0 ? 0 : 1);