<?php
declare(strict_types=1);

// Chat text, names, and subjects must reach core's HTML email as text only,
// and zen_mail() must get no attachment from the mailer.

$emailFixtureRoot = sys_get_temp_dir() . '/sm320_email_defines_' . getmypid();
@mkdir($emailFixtureRoot . '/includes/languages/english', 0777, true);
file_put_contents(
    $emailFixtureRoot . '/includes/languages/english/lang.email_extras.php',
    "<?php
$" . "define = [
    'EMAIL_LOGO_FILENAME' => 'fixture-header.jpg',
    'EMAIL_LOGO_ALT_TITLE_TEXT' => 'Fixture Store',
    'EMAIL_LOGO_WIDTH' => '550',
    'EMAIL_LOGO_HEIGHT' => '110',
];
"
);
if (!defined('DIR_FS_CATALOG')) {
    define('DIR_FS_CATALOG', $emailFixtureRoot);
}

$library = dirname(__DIR__) . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/library/SeekmodoAiChatbot';
require_once $library . '/MailConfig.php';
require_once $library . '/ChatbotSmtpMailer.php';
require_once $library . '/TicketMail.php';

use SeekmodoAiChatbot\ChatbotSmtpMailer;
use SeekmodoAiChatbot\TicketMail;

$sentHtml = '';
$sentAttachments = null;

/** Builds the HTML the way core's zen_mail() and its template builder do. */
function zen_mail($toName, $toAddress, $subject, $text, $fromName, $fromAddress, $block = [], $module = 'default', $attachments = '', $replyName = '', $replyAddress = '')
{
    global $sentHtml, $sentAttachments;
    $defaults = [
        'EMAIL_TO_NAME' => $toName,
        'EMAIL_TO_ADDRESS' => $toAddress,
        'EMAIL_SUBJECT' => $subject,
        'EMAIL_FROM_NAME' => $fromName,
        'EMAIL_FROM_ADDRESS' => $fromAddress,
        'EMAIL_MESSAGE_HTML' => $text,
    ];
    foreach ($defaults as $key => $value) {
        if (empty($block[$key])) {
            $block[$key] = $value;
        }
    }
    $html = '<title>$EMAIL_SUBJECT</title>$EMAIL_MESSAGE_HTML';
    foreach ($block as $key => $value) {
        $html = str_replace('$' . $key, (string) $value, $html);
    }
    $sentHtml = stripslashes($html);
    $sentAttachments = $attachments;
    return '';
}

function mail_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

function send_mail(string $toName, string $subject, string $body, array $block = []): void
{
    ChatbotSmtpMailer::send($toName, 'support@example.com', $subject, $body, 'Store', 'shopper@example.com', 'seekmodo_ai_chatbot_support', $block, 'shopper@example.com');
}

$tag = '<img src="images/a.png" alt="x" />';

send_mail('Support', 'Request', "First line\nCosts \$25 & up {$tag}");
mail_check(defined('EMAIL_LOGO_FILENAME') && EMAIL_LOGO_FILENAME === 'fixture-header.jpg', 'endpoint-context mail loads the store email-extras defines');
mail_check(strpos($sentHtml, '<img') === false, 'message text is escaped');
mail_check(strpos($sentHtml, "First line<br />\nCosts &#36;25 &amp; up &lt;img") !== false, 'message keeps its line breaks and characters');
mail_check($sentAttachments === '', 'plain message passes no attachment');

send_mail('Support', 'Request', "Broken \xC3( text {$tag}");
mail_check(strpos($sentHtml, '<img') === false && strpos($sentHtml, 'text &lt;img') !== false, 'invalid UTF-8 is still escaped');

send_mail('Support', "Request from {$tag}", 'Hello');
mail_check(strpos($sentHtml, '<img') === false, 'subject is escaped');

$transcript = TicketMail::buildTranscriptHtml([['role' => 'user', 'content' => 'Thanks $EMAIL_TO_NAME and $EMAIL_SUBJECT']]);
send_mail($tag, 'Chat support #5', 'Thanks', ['EMAIL_MESSAGE_HTML' => $transcript]);
mail_check(strpos($sentHtml, '<img') === false, 'template names in chat text are not replaced');
mail_check(strpos($sentHtml, 'Thanks &#36;EMAIL_TO_NAME and &#36;EMAIL_SUBJECT') !== false, 'template names show as typed');
mail_check(strpos($sentHtml, '<div style="margin:0 21px 12px;') !== false, 'transcript layout is kept');
mail_check($sentAttachments === '', 'HTML message passes no attachment');

// The inbox endpoint must use its own version's library when older folders remain.
$inbox = (string) file_get_contents(dirname($library, 3) . '/seekmodo_ai_chatbot_inbox_api.php');
mail_check(
    strpos($inbox, "\$candidates = [__DIR__ . '/includes/library/SeekmodoAiChatbot'];") !== false,
    'inbox endpoint looks in its own version first'
);
