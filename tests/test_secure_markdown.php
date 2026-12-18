<?php
declare(strict_types=1);

// Regression test for admin transcript markdown XSS, especially quote
// breakout in image alt attributes.

$chatbotTrees = glob(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v*', GLOB_ONLYDIR);
usort($chatbotTrees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$chatbotTree = end($chatbotTrees);
require_once $chatbotTree . '/catalog/includes/library/SeekmodoAiChatbot/SecureMarkdown.php';

use SeekmodoAiChatbot\SecureMarkdown;

function markdown_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

$malicious = '![x" onmouseover="alert(1)](https://example.com/a.png)';
$html = SecureMarkdown::renderAdminMessage($malicious);
markdown_check(strpos($html, 'alt="x&quot; onmouseover=&quot;alert(1)"') !== false, 'image alt quotes are entity-encoded');
markdown_check(strpos($html, 'onmouseover="alert') === false, 'no executable injected mouseover attribute');
markdown_check(strpos($html, 'onerror=') === false, 'renderer emits no inline event handler');

$html = SecureMarkdown::renderAdminMessage('[<img src=x onerror=alert(1)>](https://example.com/?a=1&b=2)');
markdown_check(strpos($html, '&lt;img src=x onerror=alert(1)&gt;') !== false, 'link label HTML is escaped');
markdown_check(strpos($html, 'href="https://example.com/?a=1&amp;b=2"') !== false, 'link query ampersand is attribute-encoded once');
markdown_check(strpos($html, '<img src=x') === false, 'link label cannot inject an image tag');

$html = SecureMarkdown::renderAdminMessage('[click](javascript:alert(1)) and **bold**');
markdown_check(strpos($html, 'javascript:alert(1)') !== false, 'unsafe markdown remains visible as text');
markdown_check(strpos($html, 'href="javascript:') === false, 'javascript URL is not linked');
markdown_check(strpos($html, '<strong>bold</strong>') !== false, 'supported bold markdown still renders');

$html = SecureMarkdown::renderAdminMessage('before <script>alert(1)</script> after');
markdown_check(strpos($html, '<script>') === false, 'raw script tags are escaped');
markdown_check(strpos($html, '&lt;script&gt;') !== false, 'script text remains visible escaped');

$widget = (string) file_get_contents($chatbotTree . '/catalog/includes/classes/observers/ChatbotWidgetObserver.php');
markdown_check(strpos($widget, 'onerror=') === false, 'storefront widget emits no inline event handler');
markdown_check(strpos($widget, "addEventListener('error'") !== false, 'storefront image failure uses delegated capture listener');

echo "OK: secure markdown rendering\n";
