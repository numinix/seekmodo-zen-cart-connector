<?php
declare(strict_types=1);

/** Admin secret-handling and error-escaping regressions. */

$errors = 0;
$passed = 0;
function secretCheck(bool $ok, string $label): void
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

$settings = (string) file_get_contents('zc_plugins/SeekmodoAiChatbot/v1.1.10/admin/seekmodo_ai_chatbot_settings.php');
$mail = (string) file_get_contents('zc_plugins/SeekmodoAiChatbot/v1.1.10/admin/seekmodo_ai_chatbot_mail.php');

foreach (['api_key', 'claude_api_key', 'deepseek_api_key', 'mcp_token'] as $field) {
    secretCheck(preg_match('/name="' . preg_quote($field, '/') . '"\s+value=""/', $settings) === 1, $field . ' input does not reflect saved secret');
}
secretCheck(strpos($settings, 'seekmodo_ai_chatbot_secret_post_value') !== false, 'settings page has replace/clear secret helper');
secretCheck(substr_count($settings, 'autocomplete="new-password"') >= 4, 'secret inputs use new-password autocomplete');

foreach (['imap_password', 'smtp_password'] as $field) {
    secretCheck(preg_match('/name="' . preg_quote($field, '/') . '"\s+value=""/', $mail) === 1, $field . ' input does not reflect saved password');
}

secretCheck(strpos($mail, "htmlspecialchars((string) \$msg['text'], ENT_QUOTES, 'UTF-8')") !== false, 'mail flash messages escape exception text by default');
secretCheck(strpos($mail, "htmlspecialchars(implode(") !== false && strpos($mail, "ENT_QUOTES") !== false, 'the one HTML flash pre-escapes polled output');

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
