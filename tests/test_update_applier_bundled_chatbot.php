<?php
declare(strict_types=1);

// The in-admin updater must install the SeekmodoAiChatbot tree bundled in
// the connector zip (stores otherwise keep old chat code forever), and
// rollback must restore the chatbot that was live before the update.

$trees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR);
usort($trees, static fn (string $a, string $b): int => version_compare(basename($a), basename($b)));
$lib = end($trees) . '/catalog/includes/library/Numinix/Seekmodo/';
foreach (['UpdateClient', 'GitSyncTrigger', 'UpdateApplier'] as $class) {
    require_once $lib . $class . '.php';
}
use Numinix\Seekmodo\UpdateApplier;

function put(string $path, string $body): void
{
    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, $body);
}
function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
}
function rmtree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir((string) $f) : unlink((string) $f);
    }
    rmdir($dir);
}
function b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

$tmp = sys_get_temp_dir() . '/seekmodo-applier-' . bin2hex(random_bytes(6));
$server = null;
try {
    $keys = sodium_crypto_sign_keypair();
    $zipPath = $tmp . '/www/release.zip';
    @mkdir(dirname($zipPath), 0775, true);
    $z = new ZipArchive();
    $z->open($zipPath, ZipArchive::CREATE);
    $z->addFromString('zc_plugins/Seekmodo/v1.0.1/manifest.php', '<?php return [];');
    $z->addFromString('zc_plugins/SeekmodoAiChatbot/v1.1.1/marker.txt', 'new 1.1.1');
    $z->addFromString('zc_plugins/SeekmodoAiChatbot/v1.2.0/marker.txt', 'new 1.2.0');
    $z->addFromString('zc_plugins/SeekmodoAiChatbot/v1.1.1/catalog/seekmodo_ai_chat.php', 'chat 1.1.1 new');
    $z->addFromString('zc_plugins/SeekmodoAiChatbot/v1.2.0/catalog/seekmodo_ai_chat.php', 'chat 1.2.0');
    $z->addFromString('zc_plugins/SeekmodoAiChatbot/v1.2.0/catalog/seekmodo_ai_chatbot_inbox_api.php', 'inbox 1.2.0');
    $z->close();
    $zipBody = (string) file_get_contents($zipPath);

    $port = random_int(20000, 40000);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', dirname($zipPath)], [['pipe', 'r'], ['file', $tmp . '/server.log', 'a'], ['file', $tmp . '/server.log', 'a']], $pipes);
    for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
        usleep(100000);
    }
    $entry = [
        'latest' => '1.0.1',
        'url' => 'http://127.0.0.1:' . $port . '/release.zip',
        'sha256' => hash('sha256', $zipBody),
        'sig' => b64url(sodium_crypto_sign_detached($zipBody, sodium_crypto_sign_secretkey($keys))),
        'sig_kid' => 'test-kid',
        'signed_with' => 'test-kid',
    ];

    $makeStore = static function (string $root, bool $withChatbot) use ($keys): UpdateApplier {
        $current = $root . '/zc_plugins/Seekmodo/v1.0.0';
        put($current . '/manifest.php', '<?php return [];');
        put($current . '/admin/release-signing.pub', json_encode(['kid' => 'test-kid', 'x' => b64url(sodium_crypto_sign_publickey($keys))]));
        if ($withChatbot) {
            put($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.1/marker.txt', 'old 1.1.1');
            put($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.1/stale.php', 'removed upstream');
            put($root . '/zc_plugins/SeekmodoAiChatbot/v1.0.9/marker.txt', 'old 1.0.9');
            put($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.1/catalog/seekmodo_ai_chat.php', 'chat 1.1.1 old');
            put($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.1/catalog/seekmodo_ai_chatbot_inbox_api.php', 'inbox 1.1.1 old');
            // Root endpoints: one plain copy of the plugin file, one custom loader.
            put($root . '/seekmodo_ai_chat.php', 'chat 1.1.1 old');
            put($root . '/seekmodo_ai_chatbot_inbox_api.php', 'custom loader');
        }
        return new UpdateApplier($root . '/zc_plugins/Seekmodo', $current);
    };

    // Store that runs the chatbot: bundled versions replace / join the live ones.
    $chat = $tmp . '/store-chat/zc_plugins/SeekmodoAiChatbot';
    $applier = $makeStore($tmp . '/store-chat', true);
    $result = $applier->apply($entry);
    check($result['ok'] === true, 'apply succeeds: ' . ($result['error'] ?? ''));
    check($result['chatbot_versions'] === ['v1.1.1', 'v1.2.0'], 'apply reports installed chatbot versions');
    check(is_file($tmp . '/store-chat/zc_plugins/Seekmodo/v1.0.1/manifest.php'), 'connector tree installed');
    check(file_get_contents($chat . '/v1.1.1/marker.txt') === 'new 1.1.1', 'same-version chatbot tree replaced');
    check(!file_exists($chat . '/v1.1.1/stale.php'), 'replaced chatbot tree has no leftover files');
    check(file_get_contents($chat . '/v1.2.0/marker.txt') === 'new 1.2.0', 'new chatbot version installed');
    check(file_get_contents($chat . '/v1.0.9/marker.txt') === 'old 1.0.9', 'unbundled chatbot version untouched');
    check(file_get_contents($tmp . '/store-chat/seekmodo_ai_chat.php') === 'chat 1.2.0', 'root endpoint copy refreshed from the newest bundled version');
    check(file_get_contents($tmp . '/store-chat/seekmodo_ai_chatbot_inbox_api.php') === 'custom loader', 'custom root loader left alone');

    $rolled = $applier->rollback('v1.0.0');
    check($rolled['ok'] === true, 'rollback succeeds: ' . ($rolled['error'] ?? ''));
    check(file_get_contents($chat . '/v1.1.1/marker.txt') === 'old 1.1.1', 'rollback restores the old chatbot tree');
    check(is_file($chat . '/v1.1.1/stale.php'), 'rollback restores every old chatbot file');
    check(!is_dir($chat . '/v1.2.0'), 'rollback removes the chatbot version the update added');
    check(file_get_contents($chat . '/v1.0.9/marker.txt') === 'old 1.0.9', 'rollback keeps other chatbot versions');
    check(file_get_contents($tmp . '/store-chat/seekmodo_ai_chat.php') === 'chat 1.1.1 old', 'rollback restores the root endpoint copy');
    check(file_get_contents($tmp . '/store-chat/seekmodo_ai_chatbot_inbox_api.php') === 'custom loader', 'rollback leaves the custom loader alone');

    // Store without the chatbot: the update must not install it uninvited.
    $result = $makeStore($tmp . '/store-plain', false)->apply($entry);
    check($result['ok'] === true && $result['chatbot_versions'] === [], 'apply skips chatbot on stores without it');
    check(!is_dir($tmp . '/store-plain/zc_plugins/SeekmodoAiChatbot'), 'no chatbot folder created');

    echo "PASS: updater installs and rolls back the bundled Seekmodo AI Chatbot\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    rmtree($tmp);
}
