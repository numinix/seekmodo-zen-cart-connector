<?php
declare(strict_types=1);

namespace SeekmodoAiChatbot;

/**
 * Chat knowledge refresh (phase 2 connector hooks).
 *
 * When the merchant saves or deletes an EZ-Page or saves a define page,
 * the admin observer hands the storefront URL to send(), which POSTs it
 * to the gateway's `knowledge.refresh` tool. The gateway re-crawls the
 * page into the tenant's chat knowledge index, so chat sees the change
 * now instead of after the nightly sitemap crawl; a deleted page's 404
 * removes its sections.
 *
 * Every failure is non-fatal: nothing here may break an admin save, and
 * the nightly crawl is the backstop. HTTP 409 means the tenant's chat
 * knowledge crawl is not active, which is a normal state and stays
 * silent.
 */
final class KnowledgeRefresh
{
    public const TOOL_PATH = '/v1/knowledge.refresh';

    /** Gateway limit per call (KnowledgeRefreshTool::MAX_URLS). */
    public const MAX_URLS = 20;

    /**
     * Define pages whose storefront page is not public content: checkout
     * and cart pages depend on the shopper's session, page_not_found is
     * the 404 text, and ask_a_question needs a product id.
     */
    private const SKIP_DEFINE_PAGES = ['checkout_success', 'shopping_cart', 'page_not_found', 'ask_a_question'];

    /** Storefront URL of an EZ-Page: index.php?main_page=page&id=N (or its SEO URL). */
    public static function ezPageUrl(int $pagesId): string
    {
        if ($pagesId <= 0) {
            return '';
        }
        $page = defined('FILENAME_EZPAGES') ? (string) FILENAME_EZPAGES : 'page';
        return self::storefrontUrl($page, 'id=' . $pagesId);
    }

    /**
     * Storefront URL of a Define Pages Editor file. define_<page>.php is
     * usually the text of main_page=<page> (define_privacy.php -> privacy,
     * define_page_2.php -> page_2); define_main_page.php is the home page.
     *
     * Stores also split one page into several define files, such as
     * define_about_us_story.php loaded by the about_us page. When the
     * store has no page module named after the file, resolvePage() finds
     * the page that loads it.
     *
     * $pagesDir is the catalog's includes/modules/pages/ directory; it
     * defaults to DIR_FS_CATALOG's. Without one, the file name decides.
     */
    public static function definePageUrl(string $filename, ?string $pagesDir = null): string
    {
        if (preg_match('/^define_([a-z0-9_]+)\.php$/i', $filename, $m) !== 1) {
            return '';
        }
        $page = strtolower($m[1]);
        if ($page !== 'main_page') {
            if ($pagesDir === null && defined('DIR_FS_CATALOG')) {
                $pagesDir = rtrim((string) DIR_FS_CATALOG, '/\\') . '/includes/modules/pages';
            }
            $page = self::resolvePage($page, (string) $pagesDir);
        }
        if ($page === '' || in_array($page, self::SKIP_DEFINE_PAGES, true)) {
            return '';
        }
        if ($page === 'main_page') {
            return self::storefrontHomeUrl();
        }
        return self::storefrontUrl($page);
    }

    /**
     * The main_page that shows define_<$name>.php:
     *  1. the page named $name, when the store has one;
     *  2. else the page whose module or tpl_<page>_default.php template
     *     names the file, by its literal name or a FILENAME_ constant set
     *     to it (the closest name wins when several do);
     *  3. else the longest page name that $name starts with
     *     (about_us_story -> about_us).
     * Pages come from the core includes/modules/pages/ and from
     * encapsulated plugins' catalog trees. Returns '' when no page shows
     * the file: the nightly crawl covers it. Returns $name unchanged when
     * $pagesDir is unreadable.
     */
    private static function resolvePage(string $name, string $pagesDir): string
    {
        $pagesDir = rtrim($pagesDir, '/\\');
        if ($pagesDir === '' || !is_dir($pagesDir)) {
            return $name;
        }
        $pages = self::pageSources($pagesDir);
        if (isset($pages[$name])) {
            return $name;
        }

        $fragment = 'define_' . $name;
        $needles = [$fragment];
        foreach (get_defined_constants() as $constant => $value) {
            if ($value === $fragment && strncmp($constant, 'FILENAME_', 9) === 0) {
                $needles[] = $constant;
            }
        }
        $pattern = '/\b(?:' . implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), $needles)) . ')\b/';
        $loaders = [];
        foreach ($pages as $page => $files) {
            foreach ($files as $file) {
                $source = @file_get_contents($file);
                if (is_string($source) && preg_match($pattern, $source) === 1) {
                    $loaders[] = (string) $page;
                    break;
                }
            }
        }
        if ($loaders !== []) {
            usort($loaders, static fn (string $a, string $b): int => self::sharedPrefix($b, $name) <=> self::sharedPrefix($a, $name) ?: strcmp($a, $b));
            return $loaders[0];
        }

        for ($prefix = $name; ($cut = strrpos($prefix, '_')) !== false;) {
            $prefix = substr($prefix, 0, $cut);
            if (isset($pages[$prefix])) {
                return $prefix;
            }
        }
        return '';
    }

    /**
     * Storefront pages and the PHP that renders each: its page module
     * files plus any tpl_<page>_default.php template.
     *
     * @return array<string, list<string>>
     */
    private static function pageSources(string $pagesDir): array
    {
        $catalog = dirname($pagesDir, 3);
        $plugins = $catalog . '/zc_plugins/*/*/catalog/includes';
        $pages = [];
        foreach (array_merge(glob($pagesDir . '/*', GLOB_ONLYDIR) ?: [], glob($plugins . '/modules/pages/*', GLOB_ONLYDIR) ?: []) as $dir) {
            $page = strtolower(basename($dir));
            $pages[$page] = array_merge($pages[$page] ?? [], glob($dir . '/*.php') ?: []);
        }
        $templates = array_merge(
            glob($catalog . '/includes/templates/*/templates/tpl_*_default.php') ?: [],
            glob($plugins . '/templates/*/templates/tpl_*_default.php') ?: []
        );
        foreach ($templates as $file) {
            $page = strtolower(substr(basename($file), 4, -12));
            if (isset($pages[$page])) {
                $pages[$page][] = $file;
            }
        }
        return $pages;
    }

    private static function sharedPrefix(string $a, string $b): int
    {
        $n = min(strlen($a), strlen($b));
        $i = 0;
        while ($i < $n && $a[$i] === $b[$i]) {
            $i++;
        }
        return $i;
    }

    /**
     * Admin-side storefront link. zen_catalog_href_link() fires
     * NOTIFY_SEFU_INTERCEPT_ADMCATHREF, so SEO-URL modules rewrite it the
     * same way they rewrite the store's own catalog links from admin.
     */
    private static function storefrontUrl(string $page, string $params = ''): string
    {
        if (!function_exists('zen_catalog_href_link')) {
            return '';
        }
        $link = (string) zen_catalog_href_link($page, $params, self::connection());
        return html_entity_decode($link, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function storefrontHomeUrl(): string
    {
        if (function_exists('zen_catalog_base_link')) {
            return html_entity_decode((string) zen_catalog_base_link(self::connection()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return '';
    }

    private static function connection(): string
    {
        return (defined('ENABLE_SSL_CATALOG') && ENABLE_SSL_CATALOG === 'true') ? 'SSL' : 'NONSSL';
    }

    /**
     * POST the URLs to knowledge.refresh in batches of MAX_URLS.
     *
     * $post receives (array $body, ?int &$status) and returns the decoded
     * response or null; the default is the chatbot's HMAC gateway call.
     * Returns 'sent', 'disabled' (409), 'failed', or 'skipped' (nothing
     * to send or the store is not paired).
     *
     * @param list<string> $urls
     */
    public static function send(array $urls, ?callable $post = null): string
    {
        $clean = [];
        foreach ($urls as $url) {
            $url = trim((string) $url);
            if ($url !== '' && preg_match('~^https?://[^/?#]+~i', $url) === 1) {
                $clean[$url] = true;
            }
        }
        if ($clean === []) {
            return 'skipped';
        }
        if ($post === null) {
            if (!SeekmodoTickets::isPaired()) {
                return 'skipped';
            }
            $post = static function (array $body, ?int &$status = null): ?array {
                return (new SeekmodoProductSearch())->gatewayPost(self::TOOL_PATH, $body, $status);
            };
        }

        $outcome = 'sent';
        foreach (array_chunk(array_keys($clean), self::MAX_URLS) as $batch) {
            $status = 0;
            try {
                $response = $post(['urls' => $batch], $status);
            } catch (\Throwable $e) {
                self::log('error ' . get_class($e) . ': ' . $e->getMessage(), $batch);
                $outcome = 'failed';
                continue;
            }
            if ($status === 409) {
                // Chat knowledge crawl is off for this tenant; later
                // batches would get the same answer.
                return 'disabled';
            }
            if ($status < 200 || $status >= 300 || !is_array($response)) {
                self::log('HTTP ' . $status, $batch);
                $outcome = 'failed';
            }
        }
        return $outcome;
    }

    /** @param list<string> $batch */
    private static function log(string $reason, array $batch): void
    {
        error_log(
            'Seekmodo AI Chatbot: knowledge.refresh failed (' . $reason . ') for '
            . count($batch) . ' URL(s), first ' . $batch[0]
            . '; the nightly knowledge crawl will pick the change up.'
        );
    }
}
