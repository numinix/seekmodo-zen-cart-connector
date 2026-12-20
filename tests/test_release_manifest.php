<?php
declare(strict_types=1);

$errors = 0;
$passed = 0;
function manifestCheck(bool $ok, string $label): void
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

$connectorFile = 'zc_plugins/Seekmodo/v1.3.116/manifest.php';
$chatbotFile = 'zc_plugins/SeekmodoAiChatbot/v1.1.3/manifest.php';
$connector = require $connectorFile;
$chatbot = require $chatbotFile;

manifestCheck($connector['pluginVersion'] === 'v1.3.116', 'connector manifest version is v1.3.116');
manifestCheck($connector['pluginId'] === 2441, 'connector pluginId is zen-cart.com listing 2441');
manifestCheck($connector['zcVersions'] === ['v157', 'v158', 'v200'], 'connector zcVersions match readme support');
manifestCheck($connector['github_repo'] === 'https://github.com/numinix/seekmodo-zen-cart-connector', 'connector repository URL is correct');
manifestCheck(strpos($connector['changelog'], 'v1.3.116 ') === 0, 'connector release notes start with current version');

manifestCheck($chatbot['pluginVersion'] === 'v1.1.3', 'chatbot manifest version is v1.1.3');
manifestCheck($chatbot['pluginId'] === 0, 'chatbot pluginId intentionally remains unlisted/bundled');
manifestCheck($chatbot['zcVersions'] === ['v158', 'v200'], 'chatbot zcVersions match readme support');
manifestCheck($chatbot['github_repo'] === 'https://github.com/numinix/seekmodo-zen-cart-connector', 'chatbot repository URL is correct');
manifestCheck(strpos($chatbot['changelog'], 'v1.1.3 ') === 0, 'chatbot release notes start with current version');

foreach ([$connectorFile => 'connector', $chatbotFile => 'chatbot'] as $file => $label) {
    $bytes = (string) file_get_contents($file);
    manifestCheck(strncmp($bytes, "\xEF\xBB\xBF", 3) !== 0, $label . ' manifest has no UTF-8 BOM');
    manifestCheck(strpos($bytes, '????') === false && strpos($bytes, "\xEF\xBF\xBD") === false, $label . ' manifest has no encoding corruption');
}

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
