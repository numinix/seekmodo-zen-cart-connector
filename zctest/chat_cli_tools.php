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
exit($failed === 0 ? 0 : 1);
