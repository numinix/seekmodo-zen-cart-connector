<?php

declare(strict_types=1);

namespace SeekmodoAiChatbot;

/**
 * Small, conservative Markdown renderer for chat transcripts.
 *
 * This is deliberately not a general Markdown implementation. It supports
 * bold text, HTTP(S) links, and HTTP(S) images while generating attributes
 * from the unescaped source and escaping them with ENT_QUOTES. Generated HTML
 * is placeholders while the surrounding transcript is escaped, so markdown
 * text can never break out of an attribute or inject a tag.
 */
final class SecureMarkdown
{
    public static function renderAdminMessage(string $text): string
    {
        $attachments = [];
        $storeHtml = static function (string $html) use (&$attachments): string {
            $token = "\x1F" . count($attachments) . "\x1F";
            $attachments[$token] = $html;
            return $token;
        };

        $prepared = preg_replace_callback(
            '/!\[([^\]]*)\]\((https?:\/\/[^)\s]+)\)/',
            static function (array $m) use ($storeHtml): string {
                $href = self::safeUrl($m[2]);
                if ($href === '') {
                    return $m[0];
                }
                $hrefHtml = htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $altHtml = htmlspecialchars($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                return $storeHtml(
                    '<a class="ogc-msg-image-link" href="' . $hrefHtml . '" target="_blank" rel="noopener noreferrer">'
                    . '<img class="ogc-msg-product-image" src="' . $hrefHtml . '" alt="' . $altHtml . '" loading="lazy">'
                    . '</a>'
                );
            },
            $text
        );
        if (!is_string($prepared)) {
            $prepared = $text;
        }

        $prepared = preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/',
            static function (array $m) use ($storeHtml): string {
                $href = self::safeUrl($m[2]);
                if ($href === '') {
                    return $m[0];
                }
                $hrefHtml = htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $labelHtml = htmlspecialchars($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                return $storeHtml('<a href="' . $hrefHtml . '" target="_blank" rel="noopener noreferrer">' . $labelHtml . '</a>');
            },
            $prepared
        );
        if (!is_string($prepared)) {
            $prepared = $text;
        }

        $escaped = htmlspecialchars($prepared, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escaped = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/\n{2,}/', '</p><p class="ogc-msg-gap">', $escaped) ?? $escaped;
        $escaped = str_replace("\n", '<br>', $escaped);

        foreach ($attachments as $token => $html) {
            $escaped = str_replace($token, $html, $escaped);
        }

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
