<?php
declare(strict_types=1);

/**
 * Seekmodo AI Chatbot admin pages must load the strings they use.
 *
 * Zen Cart 2.2 does not load an encapsulated plugin's legacy define()
 * language files. The settings page fataled with
 * `Undefined constant "BOX_TOOLS_SEEKMODO_AI_CHATBOT_SETTINGS"` (found by
 * the Numinix Zen Cart plugin testbed), so every admin page requires its
 * own language file, and the Tools menu labels ship in the lang.*.php
 * array format that Zen Cart loads on every admin page.
 */

$errors = 0;
$passed = 0;
function langCheck(bool $ok, string $label): void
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

$admin = 'zc_plugins/SeekmodoAiChatbot/v1.1.15/admin';

foreach (['settings', 'mail'] as $page) {
    $source = (string) file_get_contents("{$admin}/seekmodo_ai_chatbot_{$page}.php");
    $require = "seekmodo_ai_chatbot_require_admin_include('languages/english/seekmodo_ai_chatbot_{$page}.php')";
    langCheck(strpos($source, $require) !== false, "{$page} page requires its own language file");
}

foreach (['chats', 'tickets'] as $page) {
    langCheck(!is_file("{$admin}/seekmodo_ai_chatbot_{$page}.php"), "removed {$page} admin page is not shipped");
    langCheck(!is_file("{$admin}/includes/languages/english/seekmodo_ai_chatbot_{$page}.php"), "removed {$page} language file is not shipped");
}

$langFile = "{$admin}/includes/languages/english/extra_definitions/lang.seekmodo_ai_chatbot.php";
$define = is_file($langFile) ? require $langFile : null;
langCheck(is_array($define), 'lang.seekmodo_ai_chatbot.php returns a $define array');
$define = is_array($define) ? $define : [];

$legacy = (string) file_get_contents("{$admin}/includes/languages/english/extra_definitions/seekmodo_ai_chatbot.php");
preg_match_all("/define\\('([A-Z0-9_]+)'/", $legacy, $matches);
$legacyKeys = array_values(array_unique($matches[1]));
langCheck($legacyKeys !== [], 'legacy shared language file still defines the menu labels');
foreach ($legacyKeys as $key) {
    langCheck(isset($define[$key]) && is_string($define[$key]) && $define[$key] !== '', "lang array defines {$key}");
}
foreach (['BOX_TOOLS_SEEKMODO_AI_CHATBOT_CHATS', 'BOX_TOOLS_SEEKMODO_AI_CHATBOT_TICKETS'] as $removedKey) {
    langCheck(!in_array($removedKey, $legacyKeys, true) && !isset($define[$removedKey]), "removed menu label {$removedKey} is not defined");
}

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
