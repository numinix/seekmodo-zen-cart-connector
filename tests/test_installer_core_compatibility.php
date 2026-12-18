<?php
declare(strict_types=1);

function installer_compat_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

$connectorTrees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR);
usort($connectorTrees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$connectorTree = end($connectorTrees);
$chatbotTrees = glob(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v*', GLOB_ONLYDIR);
usort($chatbotTrees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$chatbotTree = end($chatbotTrees);

foreach ([
    'connector' => $connectorTree . '/Installer/ScriptedInstaller.php',
    'chatbot' => $chatbotTree . '/Installer/ScriptedInstaller.php',
] as $label => $path) {
    $src = (string) file_get_contents($path);
    installer_compat_check(
        strpos($src, 'public function doUpgrade($oldVersion = null): ?bool') !== false,
        $label . ' doUpgrade keeps the version argument optional'
    );
    installer_compat_check(
        strpos($src, 'protected function executeUpgrade($oldVersion = null)') !== false,
        $label . ' executeUpgrade keeps the version argument optional'
    );
    installer_compat_check(
        preg_match('/^\s*(?:public|protected)\s+function\s+doUpgrade\s*\(\s*\$oldVersion\s*\)/m', $src) !== 1
            && preg_match('/^\s*(?:public|protected)\s+function\s+executeUpgrade\s*\(\s*\$oldVersion\s*\)/m', $src) !== 1,
        $label . ' upgrade signatures have no required version parameter'
    );
    installer_compat_check(
        preg_match('/function\s+[A-Za-z0-9_]+\s*\([^)]*\)\s*:\s*[^\s{;]*\|/', $src) !== 1,
        $label . ' installer avoids PHP 8 union return types'
    );
}

echo "OK: installer core compatibility\n";
