<?php
/**
 * Chat knowledge refresh triggers for EZ-Pages and define pages.
 *
 * EZ-Page add/edit: Zen Cart 1.5.8 through 2.x fire
 * NOTIFY_ADMIN_EZPAGES_UPDATE_LANG_INSERT / _UPDATE once per language,
 * after the page row is written and only when the form passed
 * validation. EZ-Page delete and status toggles and Define Pages Editor
 * saves fire no notifier in those cores, so this observer recognises
 * those admin POSTs when it is instantiated (admin init, after Zen
 * Cart's securityToken check, before the page script acts).
 *
 * Notifiers fire before the content rows are written, so the refresh
 * is sent from a shutdown function after the page script's redirect.
 * The gateway then crawls the saved page. Delete URLs are resolved
 * before the delete, while an SEO-URL module can still map the page.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

if (!class_exists('zcObserverSeekmodoAiChatbotKnowledgeRefresh', false)) {
class zcObserverSeekmodoAiChatbotKnowledgeRefresh extends base
{
    public const EZPAGE_EVENTS = [
        'NOTIFY_ADMIN_EZPAGES_UPDATE_LANG_INSERT',
        'NOTIFY_ADMIN_EZPAGES_UPDATE_LANG_UPDATE',
    ];

    /** @var array<int, true> EZ-Page ids saved this request */
    private $ezPageIds = [];

    /** @var array<string, true> URLs already resolved (deletes, status toggles, define pages) */
    private $urls = [];

    /** @var bool */
    private $shutdownRegistered = false;

    public function __construct()
    {
        $this->attach($this, self::EZPAGE_EVENTS);
        try {
            $this->detectAdminPost(
                $this->currentAdminPage(),
                (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
                $_GET,
                $_POST
            );
        } catch (\Throwable $e) {
            error_log('Seekmodo AI Chatbot: knowledge refresh trigger skipped: ' . $e->getMessage());
        }
    }

    /**
     * @param object $callingClass
     * @param string $eventID
     * @param mixed $pageInfo ['pages_id' => int, 'languages_id' => int]
     */
    public function update(&$callingClass, $eventID, $pageInfo = null)
    {
        if (!in_array($eventID, self::EZPAGE_EVENTS, true) || !is_array($pageInfo)) {
            return;
        }
        $pagesId = (int) ($pageInfo['pages_id'] ?? 0);
        if ($pagesId > 0) {
            $this->ezPageIds[$pagesId] = true;
            $this->registerShutdown();
        }
    }

    /**
     * Recognise the admin POSTs that change storefront content without a
     * notifier: ezpages deleteconfirm / update_status, and
     * define_pages_editor save.
     *
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    public function detectAdminPost(string $adminPage, string $method, array $get, array $post): void
    {
        if (strtoupper($method) !== 'POST') {
            return;
        }
        $action = is_string($get['action'] ?? null) ? $get['action'] : '';
        $ezPagesAdmin = defined('FILENAME_EZPAGES_ADMIN') ? (string) FILENAME_EZPAGES_ADMIN : 'ezpages';
        $definePagesEditor = defined('FILENAME_DEFINE_PAGES_EDITOR') ? (string) FILENAME_DEFINE_PAGES_EDITOR : 'define_pages_editor';

        if ($adminPage === $ezPagesAdmin && ($action === 'deleteconfirm' || $action === 'update_status')) {
            $this->addUrl($this->library() ? \SeekmodoAiChatbot\KnowledgeRefresh::ezPageUrl(is_scalar($post['ezID'] ?? null) ? (int) $post['ezID'] : 0) : '');
            return;
        }
        if ($adminPage === $definePagesEditor && $action === 'save'
            && !empty($get['lngdir']) && isset($post['file_contents']) && is_string($get['filename'] ?? null)) {
            $file = basename(str_replace('\\', '/', $get['filename']));
            $this->addUrl($this->library() ? \SeekmodoAiChatbot\KnowledgeRefresh::definePageUrl($file) : '');
        }
    }

    /**
     * Shutdown function: send the queued URLs after the admin request's
     * writes and redirect. Never throws.
     *
     * @return string KnowledgeRefresh::send() outcome
     */
    public function flush(?callable $post = null): string
    {
        $ids = array_keys($this->ezPageIds);
        $urls = array_keys($this->urls);
        $this->ezPageIds = [];
        $this->urls = [];
        if ($ids === [] && $urls === []) {
            return 'skipped';
        }
        try {
            if (!$this->library()) {
                return 'skipped';
            }
            if ($post === null) {
                // Let the admin follow the redirect while the gateway
                // crawls; write the session first so the next page sees
                // this request's messages.
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                self::finishResponse();
            }
            foreach ($ids as $pagesId) {
                $urls[] = \SeekmodoAiChatbot\KnowledgeRefresh::ezPageUrl((int) $pagesId);
            }
            return \SeekmodoAiChatbot\KnowledgeRefresh::send($urls, $post);
        } catch (\Throwable $e) {
            error_log('Seekmodo AI Chatbot: knowledge refresh failed: ' . $e->getMessage());
            return 'failed';
        }
    }

    /**
     * Finish the admin response (usually the save's redirect) so the
     * browser does not wait for the gateway. PHP-FPM and LiteSpeed have a
     * native call; mod_php and other SAPIs send the buffered body with
     * Connection: close and Content-Length, then keep running.
     */
    public static function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return;
        }
        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
            return;
        }
        ignore_user_abort(true);
        $body = '';
        while (ob_get_level() > 0) {
            $status = ob_get_status();
            if (((int) ($status['flags'] ?? 0) & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                break;
            }
            $body = (string) ob_get_clean() . $body;
        }
        if (!headers_sent()) {
            header('Connection: close');
            // A remaining buffer (such as zlib.output_compression) changes
            // the length, so only send it when every buffer was collected.
            if (ob_get_level() === 0 && !ini_get('zlib.output_compression')) {
                header('Content-Length: ' . strlen($body));
            }
        }
        echo $body;
        flush();
    }

    private function addUrl(string $url): void
    {
        if ($url === '') {
            return;
        }
        $this->urls[$url] = true;
        $this->registerShutdown();
    }

    private function registerShutdown(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }
        $this->shutdownRegistered = true;
        register_shutdown_function(function (): void {
            $this->flush();
        });
    }

    /** Admin page name; Zen Cart sets $PHP_SELF to <cmd>.php for index.php?cmd= routes. */
    private function currentAdminPage(): string
    {
        $self = (string) ($GLOBALS['PHP_SELF'] ?? ($_SERVER['SCRIPT_NAME'] ?? ''));
        return basename(str_replace('\\', '/', $self), '.php');
    }

    /** Load this plugin version's KnowledgeRefresh and its gateway helpers. */
    private function library(): bool
    {
        if (class_exists('SeekmodoAiChatbot\\KnowledgeRefresh', false)) {
            return true;
        }
        $lib = dirname(__DIR__, 4) . '/catalog/includes/library/SeekmodoAiChatbot/';
        foreach (['SeekmodoTickets', 'SeekmodoProductSearch', 'KnowledgeRefresh'] as $class) {
            if (class_exists('SeekmodoAiChatbot\\' . $class, false)) {
                continue;
            }
            if (!is_file($lib . $class . '.php')) {
                return false;
            }
            require_once $lib . $class . '.php';
        }
        return class_exists('SeekmodoAiChatbot\\KnowledgeRefresh', false);
    }
}
}
