<?php

declare(strict_types=1);

namespace SeekmodoAiChatbot;

/**
 * Small, conservative Markdown renderer for chat transcripts.
 *
 * This is deliberately not a general Markdown implementation. It supports
 * bold text, HTTP(S) links, and HTTP(S) images while generating attributes
 * from the unescaped source and escaping them with ENT_QUOTES. Images and
 * links are found in one pass and held as placeholders while the surrounding
 * transcript is escaped, then all placeholders are filled in one step.
 */
final class SecureMarkdown
{
    public static function renderAdminMessage(string $text): string
    {
        $attachments = [];
        // 0x1F delimits placeholders below, so it must not come from the message.
        $source = str_replace("\x1F", '', $text);

        $prepared = preg_replace_callback(
            '/!\[([^\[\]]*)\]\((https?:\/\/[^)\s]+)\)|\[([^\[\]]+)\]\((https?:\/\/[^)\s]+)\)/',
            static function (array $m) use (&$attachments): string {
                $isImage = !isset($m[4]);
                $href = self::safeUrl($isImage ? $m[2] : $m[4]);
                if ($href === '') {
                    return $m[0];
                }
                $hrefHtml = htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $labelHtml = htmlspecialchars($isImage ? $m[1] : $m[3], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $attachments[] = $isImage
                    ? '<a class="ogc-msg-image-link" href="' . $hrefHtml . '" target="_blank" rel="noopener noreferrer">'
                        . '<img class="ogc-msg-product-image" src="' . $hrefHtml . '" alt="' . $labelHtml . '" loading="lazy">'
                        . '</a>'
                    : '<a href="' . $hrefHtml . '" target="_blank" rel="noopener noreferrer">' . $labelHtml . '</a>';
                return "\x1F" . (count($attachments) - 1) . "\x1F";
            },
            $source
        );
        if (!is_string($prepared)) {
            $attachments = [];
            $prepared = $source;
        }

        $escaped = htmlspecialchars($prepared, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escaped = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/\n{2,}/', '</p><p class="ogc-msg-gap">', $escaped) ?? $escaped;
        $escaped = str_replace("\n", '<br>', $escaped);

        $escaped = preg_replace_callback(
            '/\x1F(\d+)\x1F/',
            static function (array $m) use ($attachments): string {
                return $attachments[(int) $m[1]] ?? '';
            },
            $escaped
        ) ?? $escaped;

        return '<p class="ogc-msg-para">' . $escaped . '</p>';
    }

    private static function safeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return '';
        }
        if (!preg_match('#^https?://#i', $url)) {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        return $url;
    }
}
