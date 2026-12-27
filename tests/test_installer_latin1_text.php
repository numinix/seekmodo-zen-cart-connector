<?php
declare(strict_types=1);

/**
 * Both installers write their setting titles, descriptions and defaults to
 * TABLE_CONFIGURATION and TABLE_CONFIGURATION_GROUP. On older stores those
 * tables are latin1, and in strict mode MySQL refuses a character latin1
 * cannot hold (error 1366), which stops the install. MySQL's latin1 is
 * Windows-1252, so dashes and curly quotes are fine but arrows are not.
 */
$root = dirname(__DIR__) . '/zc_plugins';
$files = [
    'Seekmodo/v1.6.0/Installer/ScriptedInstaller.php',
    'SeekmodoAiChatbot/v1.1.11/Installer/ScriptedInstaller.php',
    // These two add missing settings rows when their admin page opens.
    'SeekmodoAiChatbot/v1.1.11/admin/seekmodo_ai_chatbot_settings.php',
    'SeekmodoAiChatbot/v1.1.11/admin/seekmodo_ai_chatbot_mail.php',
];
$cp1252 = '/[^\x{00}-\x{7F}\x{A0}-\x{FF}\x{20AC}\x{201A}\x{0192}\x{201E}\x{2026}\x{2020}\x{2021}\x{02C6}\x{2030}\x{0160}\x{2039}\x{0152}\x{017D}'
    . '\x{2018}\x{2019}\x{201C}\x{201D}\x{2022}\x{2013}\x{2014}\x{02DC}\x{2122}\x{0161}\x{203A}\x{0153}\x{017E}\x{0178}]/u';
$errors = 0;
foreach ($files as $file) {
    $strings = 0;
    $bad = [];
    foreach (token_get_all((string) file_get_contents($root . '/' . $file)) as $token) {
        if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            continue;
        }
        $strings++;
        if (preg_match($cp1252, $token[1], $m) !== 0) {
            $bad[] = 'line ' . $token[2] . ' holds ' . ($m[0] ?? 'invalid UTF-8');
        }
    }
    $ok = $strings > 0 && $bad === [];
    $errors += $ok ? 0 : 1;
    echo ($ok ? 'PASS' : 'FAIL') . " $file writes only text latin1 can hold" . ($bad ? ': ' . implode(', ', $bad) : '') . "\n";
}
exit($errors === 0 ? 0 : 1);
