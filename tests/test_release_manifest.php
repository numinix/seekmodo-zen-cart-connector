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

$connectorFile = 'zc_plugins/Seekmodo/v1.3.118/manifest.php';
$chatbotFile = 'zc_plugins/SeekmodoAiChatbot/v1.1.4/manifest.php';
$connector = require $connectorFile;
$chatbot = require $chatbotFile;

manifestCheck($connector['pluginVersion'] === 'v1.3.118', 'connector manifest version is v1.3.118');
manifestCheck($connector['pluginId'] === 2441, 'connector pluginId is zen-cart.com listing 2441');
// zcVersions must equal the testbed catalog labels the zctest contracts claim
// (zctest/Seekmodo.yaml, zctest/SeekmodoAiChatbot.yaml compatibility.zen_cart_versions).
manifestCheck($connector['zcVersions'] === ['v210', 'v211', 'v221', 'v222', 'v223'], 'connector zcVersions match the zctest contract (2.1.0, 2.1.1, 2.2.1, 2.2.2, 2.2.3)');
manifestCheck($connector['github_repo'] === 'https://github.com/numinix/seekmodo-zen-cart-connector', 'connector repository URL is correct');
manifestCheck(strpos($connector['changelog'], 'v1.3.118 ') === 0, 'connector release notes start with current version');

manifestCheck($chatbot['pluginVersion'] === 'v1.1.4', 'chatbot manifest version is v1.1.4');
manifestCheck($chatbot['pluginId'] === 0, 'chatbot pluginId intentionally remains unlisted/bundled');
manifestCheck($chatbot['zcVersions'] === ['v210', 'v211', 'v221', 'v222', 'v223'], 'chatbot zcVersions match the zctest contract (2.1.0, 2.1.1, 2.2.1, 2.2.2, 2.2.3)');
manifestCheck($chatbot['github_repo'] === 'https://github.com/numinix/seekmodo-zen-cart-connector', 'chatbot repository URL is correct');
manifestCheck(strpos($chatbot['changelog'], 'v1.1.4 ') === 0, 'chatbot release notes start with current version');

foreach ([$connectorFile => 'connector', $chatbotFile => 'chatbot'] as $file => $label) {
    $bytes = (string) file_get_contents($file);
    manifestCheck(strncmp($bytes, "\xEF\xBB\xBF", 3) !== 0, $label . ' manifest has no UTF-8 BOM');
    manifestCheck(strpos($bytes, '????') === false && strpos($bytes, "\xEF\xBF\xBD") === false, $label . ' manifest has no encoding corruption');
}

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
