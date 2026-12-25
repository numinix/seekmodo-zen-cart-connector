<?php
/**
 * zctest custom test (remote_php): a typed email address is not proof.
 *
 * Covers the v1.4.0 Plugins Library rejection. The checks run inside a real
 * storefront request against the fixture database, through a temporary
 * endpoint this script writes, calls once, and removes:
 *
 * - a guest's typed address is stored unverified and unlinked;
 * - an address proven by code, or belonging to the signed-in account, is verified;
 * - a different address drops the old mark and customer link;
 * - the ticket API does not count a stored address as proven;
 * - the Plugin Manager upgrade path clears the mark and link that older
 *   versions stored, except on tickets opened by email, and does so only once.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
$token = bin2hex(random_bytes(16));
$file = 'zctest_chat_identity_' . bin2hex(random_bytes(6)) . '.php';

$endpoint = <<<'PHP'
<?php
if (!hash_equals('__TOKEN__', (string) ($_GET['token'] ?? ''))) {
    http_response_code(403);
    exit;
}
require 'includes/application_top.php';

use SeekmodoAiChatbot\ChatAgent;
use SeekmodoAiChatbot\ChatArchive;
use SeekmodoAiChatbot\TicketInboxService;

header('Content-Type: text/plain');

function ci_check(string $label, array $expected, string $sessionId): void
{
    $row = ChatArchive::getBySessionId($sessionId) ?? [];
    $actual = [
        (string) ($row['customer_email'] ?? '(no row)'),
        (int) ($row['customers_id'] ?? -1),
        (int) ($row['email_verified'] ?? -1),
        (int) ($row['is_guest'] ?? -1),
    ];
    echo ($actual === $expected ? 'PASS: ' : 'FAIL: ') . $label
        . ($actual === $expected ? '' : ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual)) . "\n";
}

function ci_true(string $label, bool $ok): void
{
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
}

function ci_agent(int $customersId, string $accountEmail): ChatAgent
{
    $class = new ReflectionClass(ChatAgent::class);
    $agent = $class->newInstanceWithoutConstructor();
    foreach ([
        'shopper' => [
            'logged_in' => $customersId > 0,
            'customers_id' => $customersId,
            'email' => $accountEmail,
            'first_name' => '',
            'last_name' => '',
        ],
        'activeMessages' => [['role' => 'user', 'content' => 'I want to talk to a person']],
    ] as $name => $value) {
        $property = $class->getProperty($name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($agent, $value);
    }
    return $agent;
}

/** Ask for a person, as the chat does while an admin is online. */
function ci_live(ChatAgent $agent, string $sessionId, string $email, bool $codeEntered = false): void
{
    foreach ([
        'markEmailVerifiedInSession' => $codeEntered ? [$sessionId, $email] : null,
        'requestLiveHuman' => [$sessionId, $email, 'Chatbot customer', 'Wants a person', ['created' => time(), 'updated' => time(), 'tickets_sent' => 0], ''],
    ] as $name => $arguments) {
        if ($arguments === null) {
            continue;
        }
        $method = new ReflectionMethod(ChatAgent::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $method->invokeArgs($agent, $arguments);
    }
}

$customer = $db->Execute('SELECT customers_id, customers_email_address FROM ' . TABLE_CUSTOMERS . ' ORDER BY customers_id LIMIT 1');
ci_true('fixture has a customer account', !$customer->EOF);
$cid = (int) $customer->fields['customers_id'];
$owned = strtolower(trim((string) $customer->fields['customers_email_address']));
$stranger = 'nobody-' . bin2hex(random_bytes(4)) . '@example.com';
$s = static function (string $name): string {
    return 'zctest_ci_' . $name . '_' . substr('__TOKEN__', 0, 8);
};

// Guest asks for a person.
ci_live(ci_agent(0, ''), $s('typed'), $owned);
ci_check('guest typing a customer address: unverified, not linked', [$owned, 0, 0, 1], $s('typed'));
ci_true('staff cannot email the transcript to a typed address', !ChatArchive::canAdminReply(ChatArchive::getBySessionId($s('typed')) ?? []));
ci_true('the typed chat is missing from the real customer list', !in_array($s('typed'), array_column(ChatArchive::listForShopper($cid, $owned), 'session_id'), true));

ci_live(ci_agent(0, ''), $s('unknown'), $stranger);
ci_check('guest typing an unknown address: unverified', [$stranger, 0, 0, 1], $s('unknown'));

// Proven by the emailed code, then a different address in the same chat.
ci_live(ci_agent(0, ''), $s('code'), $owned, true);
ci_check('guest entering the emailed code: verified and linked', [$owned, $cid, 1, 0], $s('code'));
ci_live(ci_agent(0, ''), $s('code'), $stranger);
ci_check('then typing another address: mark and link dropped', [$stranger, 0, 0, 1], $s('code'));

ci_live(ci_agent(0, ''), $s('swap'), $stranger, true);
ci_live(ci_agent(0, ''), $s('swap'), $owned);
ci_check('proving one address does not prove a customer address typed later', [$owned, 0, 0, 1], $s('swap'));

// Signed-in customer.
ci_live(ci_agent($cid, $owned), $s('login'), $owned);
ci_check('signed-in customer with the account address: verified', [$owned, $cid, 1, 0], $s('login'));
ci_live(ci_agent($cid, $owned), $s('loginother'), $stranger);
ci_check('signed-in customer typing another address: unverified', [$stranger, $cid, 0, 0], $s('loginother'));
ci_true('staff cannot email that other address', !ChatArchive::canAdminReply(ChatArchive::getBySessionId($s('loginother')) ?? []));

// Ticket API.
$service = new TicketInboxService();
$result = $service->openFromSession(['session_id' => $s('typed')]);
ci_true('open_from_session asks for an email instead of trusting a typed one', empty($result['ok']) && ($result['error'] ?? '') === 'email_required');
$result = $service->openFromSession(['session_id' => $s('typed'), 'customer_email' => $owned]);
ci_true('open_from_session does not accept an unproven address', empty($result['ok']) && ($result['error'] ?? '') === 'email_required');
ci_check('open_from_session leaves the chat unverified', [$owned, 0, 0, 1], $s('typed'));
$result = $service->openFromSession(['session_id' => $s('typed'), 'customer_email' => $owned, 'email_verified' => true]);
ci_true('open_from_session opens a ticket for a proven address', !empty($result['ok']));
ci_check('open_from_session stores the proven address as verified', [$owned, $cid, 1, 0], $s('typed'));

// Upgrade: rows as v1.1.5 stored them, through Zen Cart's own upgrade path.
$table = DB_PREFIX . 'seekmodo_ai_chatbot_chats';
$version = (string) $db->Execute("SELECT version FROM " . TABLE_PLUGIN_CONTROL . " WHERE unique_key = 'SeekmodoAiChatbot'")->fields['version'];
$upgrade = static function (string $from) use ($db, $version): bool {
    $db->Execute("UPDATE " . TABLE_PLUGIN_CONTROL . " SET version = '" . $db->prepareInput($from) . "' WHERE unique_key = 'SeekmodoAiChatbot'");
    $errors = new \Zencart\PluginSupport\PluginErrorContainer();
    $installer = new \Zencart\PluginSupport\BasePluginInstaller(
        $db,
        new \Zencart\PluginSupport\Installer(
            new \Zencart\PluginSupport\SqlPatchInstaller($db, $errors),
            new \Zencart\PluginSupport\ScriptedInstallerFactory($db, $errors),
            $errors
        ),
        $errors
    );
    return (bool) $installer->processUpgrade('SeekmodoAiChatbot', $version, $from);
};
$seed = static function () use ($db, $table, $cid, $owned, $s): void {
    foreach ([$s('old'), 'email-' . $s('mail')] as $sessionId) {
        if (ChatArchive::getBySessionId($sessionId) === null) {
            ChatArchive::upsert($sessionId, [['role' => 'user', 'content' => 'hello']], ['logged_in' => false, 'customers_id' => 0, 'email' => '', 'first_name' => ''], ['created' => time(), 'updated' => time(), 'tickets_sent' => 0]);
        }
        $db->Execute("UPDATE `{$table}` SET customer_email = '" . $db->prepareInput($owned) . "', customers_id = {$cid}, email_verified = 1, is_guest = 0 WHERE session_id = '" . $db->prepareInput($sessionId) . "'");
    }
};
$seed();
ci_true('upgrade from v1.1.5 succeeds', $upgrade('v1.1.5'));
ci_check('upgrade clears the mark and link on a stored chat', [$owned, 0, 0, 1], $s('old'));
ci_check('upgrade keeps a ticket opened by email', [$owned, $cid, 1, 0], 'email-' . $s('mail'));
$seed();
ci_true('a later upgrade succeeds', $upgrade('v1.1.6'));
ci_check('a later upgrade does not clear chats again', [$owned, $cid, 1, 0], $s('old'));

$left = $db->Execute("SELECT version FROM " . TABLE_PLUGIN_CONTROL . " WHERE unique_key = 'SeekmodoAiChatbot'");
ci_true('plugin control is back on ' . $version, (string) $left->fields['version'] === $version);
$db->Execute("DELETE FROM `{$table}` WHERE session_id LIKE '%zctest\\_ci\\_%'");
echo "DONE\n";
PHP;

file_put_contents($root . '/' . $file, str_replace('__TOKEN__', $token, $endpoint));
$headers = "User-Agent: numinix-zctest-chat-identity/1.0\r\n";
if ((string) ($context['basic_user'] ?? '') !== '') {
    $headers .= 'Authorization: Basic ' . base64_encode($context['basic_user'] . ':' . ($context['basic_password'] ?? '')) . "\r\n";
}
$body = @file_get_contents(
    rtrim((string) $context['base_url'], '/') . '/' . $file . '?token=' . $token,
    false,
    stream_context_create(['http' => ['header' => $headers, 'timeout' => 90, 'ignore_errors' => true]])
);
$requestError = (string) (error_get_last()['message'] ?? '');
unlink($root . '/' . $file);

echo is_string($body) ? $body : 'FAIL: no response from the fixture: ' . str_replace($token, '[token]', $requestError) . "\n";
$ok = is_string($body) && strpos($body, "\nDONE\n") !== false && strpos($body, 'FAIL:') === false;
exit($ok ? 0 : 1);
