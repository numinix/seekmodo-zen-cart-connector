<?php
/**
 * zctest custom test (remote_php): nothing an older version put in the store
 * outlives an upgrade or an uninstall.
 *
 * Runs three times, with the plugin key and the stage as arguments:
 * before_upgrade, after_upgrade and after_uninstall. Use it with
 * --upgrade-from-ref v1.3.105, the first version in the Plugins Library that
 * copied files into the store.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
[$plugin, $stage] = [$argv[2] ?? '', $argv[3] ?? ''];
$owned = [
    // File names, folders and pages that belong to each plugin alone.
    'Seekmodo' => ['~numinix_seekmodo|^v1(/|$)|^\.well-known/mcp\.json$~i', ['numinixSeekmodoConnect']],
    'SeekmodoAiChatbot' => ['~seekmodo_?ai_?chat|SupportTicketsDashboardWidget~i', ['seekmodoAiChatbotSettings', 'seekmodoAiChatbotChats', 'seekmodoAiChatbotTickets', 'seekmodoAiChatbotMail']],
];
if (empty($context['fixture_root']) || !isset($owned[$plugin]) || !in_array($stage, ['before_upgrade', 'after_upgrade', 'after_uninstall'], true)) {
    fwrite(STDERR, "missing context, plugin or stage\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
[$pattern, $pages] = $owned[$plugin];

$found = [];
$walk = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    static function (SplFileInfo $item) use ($root): bool {
        // The plugin's own folder, and what it writes while it runs.
        return !preg_match('~^(zc_plugins|cache|logs|\.git)(/|$)~', substr($item->getPathname(), strlen($root) + 1));
    }
), RecursiveIteratorIterator::SELF_FIRST);
foreach ($walk as $item) {
    $path = substr($item->getPathname(), strlen($root) + 1);
    if (preg_match($pattern, $path)
        || ($plugin === 'SeekmodoAiChatbot' && $item->getFilename() === 'index_dashboard.php' && strpos((string) file_get_contents($item->getPathname()), 'SeekmodoAiChatbot') !== false)
    ) {
        $found[] = $path;
    }
}
sort($found);
echo $stage . ': ' . (implode("\n  ", $found) ?: 'no files') . "\n";

require $root . '/includes/configure.php';
$db = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
$permissions = DB_PREFIX . 'admin_pages_to_profiles';
$adminPages = DB_PREFIX . 'admin_pages';
$errors = [];

if ($stage === 'before_upgrade') {
    foreach ($pages as $page) {
        $db->query("INSERT IGNORE INTO {$permissions} (profile_id, page_key) VALUES (99, '{$page}')");
    }
    // A test of the cleanup is worth nothing when there is nothing to clean.
    $installed = array_map('basename', glob($root . '/zc_plugins/' . $plugin . '/v*', GLOB_ONLYDIR) ?: []);
    $copies = [
        'Seekmodo v1.3.105' => ['numinix_seekmodo_suggest.php', 'v1/suggest.php', 'v1/.htaccess'],
        'SeekmodoAiChatbot v1.1.1' => ['seekmodo_ai_chat.php', 'seekmodo_ai_chatbot_portal_token.php', 'email/email_template_seekmodo_ai_chatbot_reply.html', 'email/email_template_seekmodo_ai_chatbot_support.html'],
    ][$plugin . ' ' . ($installed[0] ?? '')] ?? [];
    foreach (array_diff($copies, $found) as $missing) {
        $errors[] = "the old version did not copy {$missing}, so its removal is not tested";
    }
} elseif ($found !== []) {
    $errors[] = 'left in the store: ' . implode(', ', $found);
}

if ($stage === 'after_upgrade' && $plugin === 'SeekmodoAiChatbot') {
    // v1.1.15 moves staff conversation work to the centralized Seekmodo
    // inbox. Upgrade must remove the two embedded conversation pages and
    // their profile permissions while keeping settings and mailbox setup.
    foreach (['seekmodoAiChatbotChats', 'seekmodoAiChatbotTickets'] as $page) {
        foreach ([$permissions => 'admin_pages_to_profiles', $adminPages => 'admin_pages'] as $table => $label) {
            $rows = $db->query("SELECT page_key FROM {$table} WHERE page_key = '{$page}'");
            if ($rows && $rows->num_rows > 0) {
                $errors[] = "removed central-inbox page {$page} is still in {$label}";
            }
        }
    }
    foreach (['seekmodoAiChatbotSettings', 'seekmodoAiChatbotMail'] as $page) {
        $rows = $db->query("SELECT page_key FROM {$adminPages} WHERE page_key = '{$page}'");
        if (!$rows || $rows->num_rows < 1) {
            $errors[] = "remaining settings page {$page} is missing from admin_pages";
        }
    }
}
if ($stage === 'after_uninstall') {
    foreach ([$permissions => 'admin_pages_to_profiles', $adminPages => 'admin_pages'] as $table => $label) {
        $rows = $db->query("SELECT page_key FROM {$table} WHERE page_key IN ('" . implode("', '", $pages) . "')");
        foreach ($rows ? $rows->fetch_all() : [] as $row) {
            $errors[] = "the page {$row[0]} is left in {$label}";
        }
    }
}
foreach ($errors as $error) {
    fwrite(STDERR, "FAIL {$error}\n");
}
exit($errors === [] ? 0 : 1);
