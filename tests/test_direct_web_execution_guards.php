<?php
declare(strict_types=1);

/**
 * Direct-web execution regression test.
 *
 * zc_plugins is web-accessible on hosts without an Apache deny rule, so
 * public endpoint implementations must be include-only and cron tools must
 * be CLI-only. When php-cgi is available this test executes the real files
 * through a non-CLI SAPI; static guard checks run everywhere.
 */

$errors = 0;
$passed = 0;
function checkWebGuard(bool $ok, string $label): void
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

$connectorEndpoints = [
    'zc_plugins/Seekmodo/v1.5.4/catalog/numinix_seekmodo_click.php',
    'zc_plugins/Seekmodo/v1.5.4/catalog/numinix_seekmodo_forget_me.php',
    'zc_plugins/Seekmodo/v1.5.4/catalog/numinix_seekmodo_index_trigger.php',
    'zc_plugins/Seekmodo/v1.5.4/catalog/numinix_seekmodo_pair_callback.php',
    'zc_plugins/Seekmodo/v1.5.4/catalog/numinix_seekmodo_recommend.php',
    'zc_plugins/Seekmodo/v1.5.4/catalog/numinix_seekmodo_suggest.php',
    'zc_plugins/Seekmodo/v1.5.4/catalog/v1/suggest.php',
];
$chatbotEndpoints = [
    'zc_plugins/SeekmodoAiChatbot/v1.1.11/catalog/seekmodo_ai_chat.php',
    'zc_plugins/SeekmodoAiChatbot/v1.1.11/catalog/seekmodo_ai_chatbot_inbox_api.php',
    'zc_plugins/SeekmodoAiChatbot/v1.1.11/catalog/seekmodo_ai_chatbot_portal_token.php',
];
$cliScripts = [
    'zc_plugins/Seekmodo/v1.5.4/catalog/numinix_seekmodo_push_catalog.php',
    'zc_plugins/Seekmodo/v1.5.4/catalog/numinix_seekmodo_push_restock.php',
    'zc_plugins/Seekmodo/v1.5.4/catalog/numinix_seekmodo_index_delta.php',
    'zc_plugins/Seekmodo/v1.5.4/catalog/tools/render_indexer_cron.php',
    'zc_plugins/SeekmodoAiChatbot/v1.1.11/tools/auto_archive_chats.php',
    'zc_plugins/SeekmodoAiChatbot/v1.1.11/tools/compile_kb.php',
    'zc_plugins/SeekmodoAiChatbot/v1.1.11/tools/poll_inbound_mail.php',
    'zc_plugins/SeekmodoAiChatbot/v1.1.11/tools/post_chat_analysis.php',
    'zc_plugins/SeekmodoAiChatbot/v1.1.11/tools/zen_cart_autoload.php',
];

foreach ($connectorEndpoints as $file) {
    $src = is_file($file) ? (string) file_get_contents($file) : '';
    checkWebGuard(strpos($src, 'NUMINIX_SEEKMODO_ENCAPSULATED_ENDPOINT') !== false, basename($file) . ' has connector encapsulation guard');
}
foreach ($chatbotEndpoints as $file) {
    $src = is_file($file) ? (string) file_get_contents($file) : '';
    checkWebGuard(strpos($src, 'SEEKMODO_AI_CHATBOT_ENCAPSULATED_ENDPOINT') !== false, basename($file) . ' has chatbot encapsulation guard');
}
foreach ($cliScripts as $file) {
    $src = is_file($file) ? (string) file_get_contents($file) : '';
    checkWebGuard(strpos($src, 'PHP_SAPI') !== false, basename($file) . ' has CLI-only guard');
}

$candidates = [
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi',
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi.exe',
    '/usr/bin/php-cgi',
    '/usr/local/bin/php-cgi',
];
$cgi = '';
foreach ($candidates as $candidate) {
    if (is_file($candidate) && is_executable($candidate)) {
        $cgi = $candidate;
        break;
    }
}

if ($cgi === '' && strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
    // Some Windows PHP installs mark executability inconsistently under
    // MSYS/Cygwin; is_file is sufficient for php-cgi.exe there.
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            $cgi = $candidate;
            break;
        }
    }
}

if ($cgi === '') {
    echo "SKIP: php-cgi not found; static guard assertions already ran\n";
} else {
    $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    $runCgi = static function (string $file) use ($cgi, $isWindows): string {
        $cmd = $isWindows
            ? 'set REDIRECT_STATUS=200&& ' . escapeshellarg($cgi) . ' ' . escapeshellarg($file)
            : 'REDIRECT_STATUS=200 ' . escapeshellarg($cgi) . ' ' . escapeshellarg($file);
        $out = [];
        exec($cmd . ' 2>&1', $out);
        return implode("\n", $out);
    };

    foreach (array_merge($connectorEndpoints, $chatbotEndpoints) as $file) {
        $out = $runCgi($file);
        checkWebGuard(strpos($out, '403') !== false && strpos($out, 'direct_endpoint_access_forbidden') !== false, basename($file) . ' direct web execution returns 403');
    }
    foreach ($cliScripts as $file) {
        $out = $runCgi($file);
        checkWebGuard(strpos($out, '403') !== false && stripos($out, 'must run from CLI') !== false, basename($file) . ' direct web execution is blocked as CLI-only');
    }
}

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
