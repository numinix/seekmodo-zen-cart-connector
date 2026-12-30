<?php
/**
 * zctest custom test (remote_php): the chatbot's scheduled commands run.
 *
 * Runs each tool the way the admin pages tell store owners to put it in cron.
 * They load Zen Cart's database class without a full page request, so a core
 * change to those classes can stop them without any page showing it.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
$versions = glob($root . '/zc_plugins/SeekmodoAiChatbot/v*', GLOB_ONLYDIR) ?: [];
usort($versions, static function (string $a, string $b): int {
    return version_compare(ltrim(basename($b), 'v'), ltrim(basename($a), 'v'));
});

$failed = $versions === [] ? 1 : 0;

// Compile one visible EZ-Page as a store owner's policy page, so the index
// link check covers the database-backed half of the compiler as well as
// define pages.
require $root . '/includes/configure.php';
$mysqli = @new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
$ezFixtureReady = $mysqli instanceof mysqli && $mysqli->connect_errno === 0;
if ($ezFixtureReady) {
    $title = 'ZCTest Refund Policy';
    $html = '<p>Licensed plugins may be refunded within 14 days when the license key has not been activated.</p>';
    $result = $mysqli->query("SELECT e.pages_id FROM ezpages e INNER JOIN ezpages_content ec ON e.pages_id = ec.pages_id AND ec.languages_id = 1 WHERE ec.pages_title = '" . $mysqli->real_escape_string($title) . "' LIMIT 1");
    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
    $pagesId = (int) ($row['pages_id'] ?? 0);
    if ($pagesId <= 0) {
        $mysqli->query("INSERT INTO ezpages (status_mobile, status_header, status_sidebox, status_footer, status_visible, status_toc) VALUES (0, 0, 0, 1, 1, 0)");
        $pagesId = (int) $mysqli->insert_id;
    } else {
        $mysqli->query("UPDATE ezpages SET status_visible = 1 WHERE pages_id = " . $pagesId);
    }
    if ($pagesId > 0) {
        $stmt = $mysqli->prepare("INSERT INTO ezpages_content (pages_id, languages_id, pages_title, pages_html_text) VALUES (?, 1, ?, ?) ON DUPLICATE KEY UPDATE pages_title = VALUES(pages_title), pages_html_text = VALUES(pages_html_text)");
        $stmt->bind_param('iss', $pagesId, $title, $html);
        $ezFixtureReady = $stmt->execute();
        $stmt->close();
    } else {
        $ezFixtureReady = false;
    }
    $mysqli->close();
}
echo ($ezFixtureReady ? 'PASS: ' : 'FAIL: ') . 'a visible EZ-Page fixture is ready for the knowledge compiler' . "\n";
$failed += $ezFixtureReady ? 0 : 1;

foreach ([
    'compile_kb.php' => [0, '~Compiled [1-9]\d* KB pages~'],
    // No mailbox is set up in the fixture, and the command says so.
    'poll_inbound_mail.php' => [1, '~IMAP mailbox is not configured or mail is disabled.*processed=0 skipped=0~s'],
    'auto_archive_chats.php' => [0, '~days=30 archived=0~'],
    'post_chat_analysis.php' => [0, '~post_chat_analysis: disabled~'],
] as $tool => [$expectedExit, $expected]) {
    $output = [];
    $exit = 0;
    exec(
        escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg(($versions[0] ?? '') . '/tools/' . $tool)
            . ' --catalog=' . escapeshellarg($root) . ' 2>&1',
        $output,
        $exit
    );
    $text = implode("\n", $output);
    $ok = $exit === $expectedExit
        && preg_match($expected, $text) === 1
        && preg_match('~(Fatal error|Warning|Notice|Deprecated):~', $text) !== 1;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $tool . ' runs from the command line'
        . ($ok ? '' : ' exit=' . $exit . ' output=' . substr($text, -600)) . "\n";
    $failed += $ok ? 0 : 1;
}

// This stock page reads a variable that only its storefront page sets.
$page = (string) @file_get_contents($root . '/cache/seekmodo_ai_chatbot/kb/ask_a_question.md');
$ok = strpos($page, 'Got a product question?') !== false && stripos($page, 'call for price') === false && strpos($page, 'Warning') === false;
echo ($ok ? 'PASS: ' : 'FAIL: ') . 'the knowledge base has the wording shoppers see' . ($ok ? '' : ' page=' . substr($page, 0, 300)) . "\n";
$failed += $ok ? 0 : 1;

$index = json_decode((string) @file_get_contents($root . '/cache/seekmodo_ai_chatbot/kb/kb-index.json'), true);
$base = rtrim((string) ($context['base_url'] ?? ''), '/') . '/';
$ez = [];
$linked = 0;
foreach (is_array($index) ? $index : [] as $entry) {
    $url = (string) ($entry['url'] ?? '');
    $linked += strncmp($url, $base, strlen($base)) === 0 ? 1 : 0;
    if (strncmp((string) ($entry['slug'] ?? ''), 'ezpage-', 7) === 0) {
        $ez[] = $url;
    }
}
$ok = is_array($index) && $index !== [] && $linked > 0 && $ez !== [];
foreach (is_array($index) ? $index : [] as $entry) {
    $slug = (string) ($entry['slug'] ?? '');
    $url = (string) ($entry['url'] ?? '');
    if (in_array($slug, ['ask_a_question', 'checkout_success', 'checkout_success_guest', 'page_not_found', 'shopping_cart'], true)) {
        $ok = $ok && $url === '';
    } elseif ($url === '' || strncmp($url, $base, strlen($base)) !== 0) {
        $ok = false;
    }
}
foreach ($ez as $url) {
    $ok = $ok && strpos($url, 'index.php?main_page=page&id=') !== false;
}
echo ($ok ? 'PASS: ' : 'FAIL: ') . 'the knowledge-base index links every page back to the storefront'
    . ($ok ? '' : ' index=' . substr((string) json_encode($index), 0, 700)) . "\n";
$failed += $ok ? 0 : 1;

// Exercise the final-answer link guard against the plugin copy in the
// fixture. The model once invented a plausible EZ-Page id while naming the
// right policy page; the connector must anchor that link to the page it
// actually retrieved.
$chatAgentFile = ($versions[0] ?? '') . '/catalog/includes/library/SeekmodoAiChatbot/ChatAgent.php';
$ok = is_file($chatAgentFile);
$actual = 'missing ChatAgent.php';
if ($ok) {
    require_once $chatAgentFile;
    try {
        $class = new ReflectionClass('SeekmodoAiChatbot\ChatAgent');
        $agent = $class->newInstanceWithoutConstructor();
        $property = $class->getProperty('knowledgePassages');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($agent, [[
            'title' => 'ZCTest Refund Policy',
            'url' => $base . 'index.php?main_page=page&id=15',
        ]]);
        $method = $class->getMethod('groundWebsitePassageLinks');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $reply = 'See [our full ZCTest Refund Policy](' . $base . 'index.php?main_page=page&id=2) for details.';
        $expected = 'See [our full ZCTest Refund Policy](' . $base . 'index.php?main_page=page&id=15) for details.';
        $actual = $method->invoke($agent, $reply);
        $ok = $actual === $expected;
    } catch (Throwable $e) {
        $ok = false;
        $actual = get_class($e) . ': ' . $e->getMessage();
    }
}
echo ($ok ? 'PASS: ' : 'FAIL: ') . 'a model-invented policy link is corrected to the retrieved page'
    . ($ok ? '' : ' result=' . substr((string) $actual, 0, 500)) . "\n";
$failed += $ok ? 0 : 1;
exit($failed === 0 ? 0 : 1);
