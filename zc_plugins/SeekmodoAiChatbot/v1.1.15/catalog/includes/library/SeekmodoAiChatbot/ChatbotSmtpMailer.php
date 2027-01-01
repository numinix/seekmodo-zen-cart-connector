<?php
declare(strict_types=1);

namespace SeekmodoAiChatbot;

/**
 * Send Support Tickets emails via configured SMTP (PHPMailer) or zen_mail fallback.
 */
final class ChatbotSmtpMailer
{
    /**
     * @param array<string, mixed> $block Extra template block (EMAIL_MESSAGE_HTML etc.)
     * @return array{ok:bool,message_id:string,error?:string}
     */
    public static function send(
        string $toName,
        string $toEmail,
        string $subject,
        string $plainBody,
        string $fromName,
        string $fromEmail,
        string $module,
        array $block = [],
        string $replyToEmail = '',
        string $inReplyTo = '',
        string $references = '',
        ?string $forcedMessageId = null
    ): array {
        $toEmail = trim($toEmail);
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'message_id' => '', 'error' => 'invalid_to'];
        }

        $mailAddress = MailConfig::address();
        if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            $fromEmail = $mailAddress !== '' ? $mailAddress : (defined('EMAIL_FROM') ? (string) EMAIL_FROM : '');
        }
        if ($replyToEmail === '') {
            $replyToEmail = $mailAddress !== '' ? $mailAddress : $fromEmail;
        }
        if ($fromName === '') {
            $fromName = defined('STORE_NAME') ? (string) STORE_NAME : 'Store';
        }

        $messageId = $forcedMessageId ?? self::mintMessageId();

        if (MailConfig::smtpReady()) {
            $result = self::sendViaSmtp(
                $toName,
                $toEmail,
                $subject,
                $plainBody,
                $fromName,
                $fromEmail,
                $module,
                $block,
                $replyToEmail,
                $inReplyTo,
                $references,
                $messageId
            );
            if ($result['ok']) {
                return $result;
            }
            // Fall through to zen_mail on SMTP failure.
        }

        if (!function_exists('zen_mail')) {
            return ['ok' => false, 'message_id' => '', 'error' => 'mailer_unavailable'];
        }

        self::ensureEmailLanguageDefines();

        if (empty($block['EMAIL_TEMPLATE_FILENAME'])) {
            // zen_build_html_email_from_template() accepts a full path in this
            // block key (without the .html suffix). Using the in-plugin template
            // avoids copying files into the store-level email/ directory.
            $templateBase = dirname(__DIR__, 3) . '/email/email_template_' . $module;
            if (is_file($templateBase . '.html')) {
                $block['EMAIL_TEMPLATE_FILENAME'] = $templateBase;
            }
        }

        // zen_mail() puts these values into the HTML email as they are, and uses
        // the plain text when there is no HTML message.
        $html = (string) ($block['EMAIL_MESSAGE_HTML'] ?? '');
        $block['EMAIL_MESSAGE_HTML'] = $html !== ''
            ? self::withoutTemplateTags($html)
            : nl2br(self::templateText($plainBody));
        $block['EMAIL_TO_NAME'] = self::templateText($toName);
        $block['EMAIL_TO_ADDRESS'] = self::templateText($toEmail);
        $block['EMAIL_FROM_NAME'] = self::templateText($fromName);
        $block['EMAIL_FROM_ADDRESS'] = self::templateText($fromEmail);
        $block['EMAIL_SUBJECT'] = self::templateText($subject);

        $sent = zen_mail(
            $toName,
            $toEmail,
            $subject,
            $plainBody,
            $fromName,
            $fromEmail,
            $block,
            $module,
            '',
            '',
            $replyToEmail
        );
        if ($sent === false) {
            return ['ok' => false, 'message_id' => '', 'error' => 'send_failed'];
        }
        return ['ok' => true, 'message_id' => $messageId];
    }

    /**
     * zen_mail()'s template builder expects the email-extras defines even in
     * endpoint and CLI contexts where they were not part of the page language
     * boot. Load the store's own language file in that context; when it is
     * absent, fall back to the core default logo metadata so ticket mail
     * cannot fail before the message body is even assembled.
     */
    private static function ensureEmailLanguageDefines(): void
    {
        if (self::hasEmailLogoDefines()) {
            return;
        }
        if (defined('DIR_FS_CATALOG') && is_string(DIR_FS_CATALOG) && DIR_FS_CATALOG !== '') {
            $root = rtrim(str_replace(chr(92), '/', DIR_FS_CATALOG), '/');
            $language = 'english';
            if (isset($_SESSION['language']) && is_string($_SESSION['language']) && preg_match('/^[A-Za-z0-9_-]+$/', $_SESSION['language']) === 1) {
                $language = $_SESSION['language'];
            }
            foreach (array_values(array_unique([$language, 'english'])) as $lang) {
                foreach (['lang.email_extras.php', 'email_extras.php'] as $filename) {
                    $file = $root . '/includes/languages/' . $lang . '/' . $filename;
                    if (!is_file($file)) {
                        continue;
                    }
                    $define = [];
                    include $file;
                    if (is_array($define)) {
                        foreach ($define as $key => $value) {
                            if (is_string($key) && preg_match('/^[A-Z0-9_]+$/', $key) === 1 && !defined($key) && is_scalar($value)) {
                                define($key, $value);
                            }
                        }
                    }
                    if (self::hasEmailLogoDefines()) {
                        break 2;
                    }
                }
            }
        }
        foreach ([
            'EMAIL_LOGO_FILENAME' => 'header.jpg',
            'EMAIL_LOGO_ALT_TITLE_TEXT' => '',
            'EMAIL_LOGO_WIDTH' => '550',
            'EMAIL_LOGO_HEIGHT' => '110',
        ] as $key => $value) {
            if (!defined($key)) {
                define($key, $value);
            }
        }
    }

    private static function hasEmailLogoDefines(): bool
    {
        return defined('EMAIL_LOGO_FILENAME')
            && defined('EMAIL_LOGO_ALT_TITLE_TEXT')
            && defined('EMAIL_LOGO_WIDTH')
            && defined('EMAIL_LOGO_HEIGHT');
    }

    private static function templateText(string $text): string
    {
        return self::withoutTemplateTags(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /** Core replaces $NAMES in the finished template, also inside message text. */
    private static function withoutTemplateTags(string $html): string
    {
        return str_replace('$', '&#36;', $html);
    }

    public static function mintMessageId(int $chatId = 0): string
    {
        $host = self::messageIdHost();
        $uniq = bin2hex(random_bytes(8));
        if ($chatId > 0) {
            return '<chat-' . $chatId . '-' . $uniq . '@' . $host . '>';
        }
        return '<chat-' . $uniq . '@' . $host . '>';
    }

    public static function messageIdHost(): string
    {
        if (!empty($_SERVER['HTTP_HOST'])) {
            return preg_replace('/:\d+$/', '', (string) $_SERVER['HTTP_HOST']) ?: 'localhost';
        }
        if (defined('HTTP_SERVER')) {
            $host = parse_url((string) HTTP_SERVER, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                return $host;
            }
        }
        return 'localhost';
    }

    /**
     * @param array<string, mixed> $block
     * @return array{ok:bool,message_id:string,error?:string}
     */
    private static function sendViaSmtp(
        string $toName,
        string $toEmail,
        string $subject,
        string $plainBody,
        string $fromName,
        string $fromEmail,
        string $module,
        array $block,
        string $replyToEmail,
        string $inReplyTo,
        string $references,
        string $messageId
    ): array {
        $smtp = MailConfig::smtp();
        try {
            $mailer = self::newPhpMailer();
            if ($mailer === null) {
                return ['ok' => false, 'message_id' => '', 'error' => 'phpmailer_missing'];
            }

            $mailer->isSMTP();
            $mailer->Host = $smtp['host'];
            $mailer->Port = $smtp['port'];
            $mailer->SMTPAuth = true;
            $mailer->Username = $smtp['username'];
            $mailer->Password = $smtp['password'];
            if ($smtp['encryption'] === 'ssl') {
                $mailer->SMTPSecure = 'ssl';
            } elseif ($smtp['encryption'] === 'tls') {
                $mailer->SMTPSecure = 'tls';
            } else {
                $mailer->SMTPSecure = '';
                $mailer->SMTPAutoTLS = false;
            }

            $mailer->CharSet = 'UTF-8';
            $mailer->setFrom($fromEmail, $fromName);
            $mailer->addAddress($toEmail, $toName);
            if ($replyToEmail !== '' && filter_var($replyToEmail, FILTER_VALIDATE_EMAIL)) {
                $mailer->addReplyTo($replyToEmail, $fromName);
            }
            $mailer->Subject = $subject;
            $mailer->MessageID = $messageId;
            if ($inReplyTo !== '') {
                $mailer->addCustomHeader('In-Reply-To', $inReplyTo);
            }
            if ($references !== '') {
                $mailer->addCustomHeader('References', $references);
            }
            $mailer->addCustomHeader('X-Openai-Gpt-Chatbot-Module', $module);

            $html = (string) ($block['EMAIL_MESSAGE_HTML'] ?? '');
            if ($html !== '') {
                $mailer->isHTML(true);
                $mailer->Body = $html;
                $mailer->AltBody = $plainBody;
            } else {
                $mailer->isHTML(false);
                $mailer->Body = $plainBody;
            }

            if (!$mailer->send()) {
                return ['ok' => false, 'message_id' => '', 'error' => 'smtp_send_failed:' . $mailer->ErrorInfo];
            }
            return ['ok' => true, 'message_id' => $messageId];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message_id' => '', 'error' => 'smtp_exception:' . $e->getMessage()];
        }
    }

    private static function newPhpMailer(): ?object
    {
        $candidates = [];
        if (defined('DIR_FS_CATALOG')) {
            $root = rtrim((string) DIR_FS_CATALOG, '/\\');
            $candidates[] = $root . '/includes/classes/vendors/PHPMailer/src/PHPMailer.php';
            $candidates[] = $root . '/includes/classes/class.phpmailer.php';
        }
        foreach ($candidates as $file) {
            if (is_file($file)) {
                require_once $file;
                $dir = dirname($file);
                if (is_file($dir . '/SMTP.php')) {
                    require_once $dir . '/SMTP.php';
                }
                if (is_file($dir . '/Exception.php')) {
                    require_once $dir . '/Exception.php';
                }
                break;
            }
        }
        if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer', false)) {
            return new \PHPMailer\PHPMailer\PHPMailer(true);
        }
        if (class_exists('PHPMailer', false)) {
            return new \PHPMailer(true);
        }
        return null;
    }
}
