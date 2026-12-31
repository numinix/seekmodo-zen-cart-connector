<?php
declare(strict_types=1);

/**
 * Central-inbox migration contract.
 *
 * The storefront chat, signed inbox API, ticket mail, and central Seekmodo
 * integration stay installed, but the unsupported local Zen Cart conversation
 * consoles must not be registered or shipped again.
 */

$errors = 0;
$passed = 0;
function centralCheck(bool $ok, string $label): void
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

$root = 'zc_plugins/SeekmodoAiChatbot/v1.1.15';

foreach ([
    'admin/seekmodo_ai_chatbot_chats.php',
    'admin/seekmodo_ai_chatbot_tickets.php',
    'admin/includes/auto_loaders/config.seekmodo_ai_chatbot_dashboard.php',
    'admin/includes/classes/observers/zcObserverSeekmodoAiChatbotDashboardWidget.php',
    'admin/includes/modules/dashboard_widgets/SupportTicketsDashboardWidget.php',
    'admin/includes/javascript/global_jscript_seekmodo_inbox.php',
    'admin/includes/js/seekmodo-tickets-admin.js',
    'admin/includes/js/seekmodo_ai_chatbot_console.js',
    'admin/includes/languages/english/seekmodo_ai_chatbot_chats.php',
    'admin/includes/languages/english/seekmodo_ai_chatbot_tickets.php',
    'catalog/includes/library/SeekmodoAiChatbot/SecureMarkdown.php',
] as $file) {
    centralCheck(!is_file($root . '/' . $file), $file . ' is not shipped');
}

foreach ([
    'admin/seekmodo_ai_chatbot_settings.php',
    'admin/seekmodo_ai_chatbot_mail.php',
    'catalog/seekmodo_ai_chatbot_inbox_api.php',
    'catalog/includes/library/SeekmodoAiChatbot/ChatArchive.php',
    'catalog/includes/library/SeekmodoAiChatbot/TicketInboxService.php',
    'catalog/includes/library/SeekmodoAiChatbot/SeekmodoTickets.php',
    'catalog/includes/library/SeekmodoAiChatbot/InboundMailPoller.php',
] as $file) {
    centralCheck(is_file($root . '/' . $file), $file . ' remains for the central workflow');
}

$installer = (string) file_get_contents($root . '/Installer/ScriptedInstaller.php');
centralCheck(strpos($installer, "'seekmodoAiChatbotChats' =>") === false, 'installer does not register the Chats admin page');
centralCheck(strpos($installer, "'seekmodoAiChatbotTickets' =>") === false, 'installer does not register the Tickets admin page');
centralCheck(strpos($installer, 'removeCentralizedChatTicketAdminPages') !== false, 'installer removes pre-existing Chats/Tickets admin pages');
centralCheck(strpos($installer, "TABLE_ADMIN_PAGES_TO_PROFILES") !== false, 'installer removes admin-profile permissions for removed pages');
centralCheck(strpos($installer, "'seekmodoAiChatbotMail' =>") !== false, 'installer still registers mailbox settings');

foreach (['filenames.php', 'admin/includes/extra_datafiles/seekmodo_ai_chatbot_filenames.php'] as $file) {
    $source = (string) file_get_contents($root . '/' . $file);
    centralCheck(strpos($source, 'FILENAME_SEEKMODO_AI_CHATBOT_CHATS') === false, $file . ' omits the Chats filename constant');
    centralCheck(strpos($source, 'FILENAME_SEEKMODO_AI_CHATBOT_TICKETS') === false, $file . ' omits the Tickets filename constant');
}
foreach (['admin/includes/languages/english/extra_definitions/seekmodo_ai_chatbot.php', 'admin/includes/languages/english/extra_definitions/lang.seekmodo_ai_chatbot.php'] as $file) {
    $source = (string) file_get_contents($root . '/' . $file);
    centralCheck(strpos($source, 'BOX_TOOLS_SEEKMODO_AI_CHATBOT_CHATS') === false, $file . ' omits the Chats menu label');
    centralCheck(strpos($source, 'BOX_TOOLS_SEEKMODO_AI_CHATBOT_TICKETS') === false, $file . ' omits the Tickets menu label');
}

$settings = (string) file_get_contents($root . '/admin/seekmodo_ai_chatbot_settings.php');
centralCheck(strpos($settings, 'seekmodoAiChatbotChats') === false, 'settings never lazily registers the Chats admin page');
centralCheck(strpos($settings, 'FILENAME_SEEKMODO_AI_CHATBOT_CHATS') === false, 'settings does not link to the removed Chats page');
centralCheck(strpos($settings, 'seekmodo_ai_chatbot_central_inbox_url') !== false, 'settings links staff to the centralized Seekmodo inbox');

$mail = (string) file_get_contents($root . '/admin/seekmodo_ai_chatbot_mail.php');
centralCheck(strpos($mail, 'FILENAME_SEEKMODO_AI_CHATBOT_CHATS') === false, 'mail settings does not link to the removed Chats page');
centralCheck(strpos($mail, 'seekmodo_ai_chatbot_central_inbox_url') !== false, 'mail settings links staff to the centralized Seekmodo inbox');

$helper = (string) file_get_contents($root . '/admin/includes/seekmodo_ai_chatbot_library.php');
centralCheck(strpos($helper, 'https://admin.seekmodo.com/inbox') !== false, 'central inbox helper uses admin.seekmodo.com/inbox');

$agent = (string) file_get_contents($root . '/catalog/includes/library/SeekmodoAiChatbot/ChatAgent.php');
centralCheck(strpos($agent, 'centralized Seekmodo inbox') !== false, 'live handoff instructions use the centralized Seekmodo inbox');
centralCheck(strpos($agent, 'open Chat Inbox') === false, 'live handoff no longer sends staff to the removed local Chat Inbox');

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
