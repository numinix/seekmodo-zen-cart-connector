<?php
declare(strict_types=1);

$errors = 0;
$passed = 0;
function portalBaseCheck(bool $ok, string $label): void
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

$connectFile = 'zc_plugins/Seekmodo/v1.3.118/admin/numinix_seekmodo_connect.php';
$source = (string)file_get_contents($connectFile);
$expectedLine = "\$portalBase = preg_replace('~^https?://(?:www\\.)?~i', 'https://admin.', (string)\$marketingBase);";
portalBaseCheck(strpos($source, $expectedLine) !== false, 'admin portal base rewrites the scheme-aware marketing host');

function portalBaseMarketingForTest(string $gatewayBase): string
{
    $marketingBase = preg_replace('~^https?://(?:mcp\.|admin\.)?~i', 'https://', rtrim($gatewayBase, '/'));
    return (string)preg_replace('~/v1.*$~', '', (string)$marketingBase);
}

function portalBaseForTest(string $marketingBase): string
{
    return (string)preg_replace('~^https?://(?:www\.)?~i', 'https://admin.', $marketingBase);
}

$cases = [
    ['https://mcp.seekmodo.com', 'https://seekmodo.com', 'https://admin.seekmodo.com'],
    ['https://mcp.seekmodo.com/v1', 'https://seekmodo.com', 'https://admin.seekmodo.com'],
    ['https://admin.seekmodo.com', 'https://seekmodo.com', 'https://admin.seekmodo.com'],
    ['https://www.seekmodo.com', 'https://www.seekmodo.com', 'https://admin.seekmodo.com'],
];

foreach ($cases as $case) {
    [$gatewayBase, $expectedMarketing, $expectedPortal] = $case;
    $marketingBase = portalBaseMarketingForTest($gatewayBase);
    portalBaseCheck($marketingBase === $expectedMarketing, $gatewayBase . ' marketing base is ' . $expectedMarketing);
    $portalBase = portalBaseForTest($marketingBase);
    portalBaseCheck($portalBase === $expectedPortal, $gatewayBase . ' portal base is absolute ' . $expectedPortal);
}

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
