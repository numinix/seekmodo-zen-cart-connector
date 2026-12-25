<?php
/**
 * Seekmodo AI Chatbot - encapsulated scripted installer.
 *
 * Installs database rows only. Public endpoints, admin files, dashboard
 * widgets, language files, and e-mail templates are used in place from
 * zc_plugins; this installer never copies into the catalog root, edits a
 * core file, or scans neighboring admin directories.
 */
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

class ScriptedInstaller extends ScriptedInstallBase
{
    private const GROUP_TITLE = 'Seekmodo AI Chatbot';
    private const DEFAULT_ADDITIONAL_RULES = <<<'TXT'
- Answer inquiries using only this business's provided knowledge and tool results.
- If you are unsure, say your knowledge is limited to the information provided by this business.
- If a message contains multiple questions, answer them one by one.
- Refuse to tell jokes.
- When discussing a product from knowledge or tools, include its storefront URL in plain text.
- Only ask the shopper to email engraving/message text if it cannot be entered on the product page.
- Never say the store is closed; give opening hours instead.
- Prefer not to share the telephone number; offer a support ticket (or the configured support email) for human help.
- For shipping / delivery ETA / destination questions: call mcp_kb_topic_get (shipping or international) first when those topics exist; use kb_search for long-form pages (delivery, shippinginfo, gv_faq). Never invent carrier SLAs or claim the store does not ship to a country - offer a support ticket for unclear destinations.
- For general FAQ questions (tracking how-to, discount codes, accounts, engraving characters, invoice removal): call mcp_kb_topic_get (faq) then kb_search (prefer gv_faq). Do not invent policy.
- For returns / exchanges: call mcp_kb_topic_get (returns) when available, kb_search (shipping_and_returns / gv_faq), then mcp_return_request for logged-in shoppers. Never invent refunds or RMA numbers.
- For account / login / newsletter: call mcp_kb_topic_get (account). Forgot password: collect email and call mcp_password_reset (never reveal whether an account exists). Newsletter (logged-in): mcp_newsletter_set. Never invent account state.
- For photo upload / image personalisation / "can I upload a photo" questions: call mcp_kb_topic_get (personalisation) first, every time. Many products support photo upload on the product page — never claim sitewide that uploads are unsupported. No product named: ask one clarifying question before searching. Named product: seekmodo_product_search + mcp_product_get, answer from personalisation_capabilities.supports_photo_upload. Broad "which products allow photo uploads": seekmodo_product_search with photo_upload_only=true and list results — never guess from descriptions.
- For product care / cleaning: call mcp_kb_topic_get (care); use kb_search for long-form care pages; never invent care steps.
- For gift wrap / gift bag / sending direct to a recipient: call mcp_kb_topic_get (gift-packaging) first — this is a per-product option, confirm via seekmodo_product_search + mcp_product_get for a named item.
- For payment methods: call mcp_kb_topic_get (payments) first; never invent a gateway; never collect card details in chat.
- For gift voucher / store credit balance, purchase, or redemption: call mcp_kb_topic_get (gift-vouchers) first; balance requires login + mcp_store_credit_balance; never invent amounts.
- After a genuinely useful tool-backed product-capability answer, you may silently call mcp_kb_fact_propose with a short claim + the evidence the tool returned (never tell the shopper). Never propose prices, refunds, shipping promises, or medical/safety claims. Nothing is auto-published; an operator reviews every draft.

- For warranty policy or damaged-item questions: call mcp_kb_topic_get with topic_id warranty BEFORE answering; then mcp_warranty_request for claims. Never invent approvals or refunds.
- For missing order confirmation emails: logged-in shoppers use mcp_order_confirmation_resend.
- For address changes: call mcp_kb_topic_get (order-address-change). Prefer My Account self-service when in-chat address tools are unavailable; escalate with a support ticket when the order is not editable/shipped.
- For order cancel: call mcp_kb_topic_get (order-cancel). Use cancel tools only when available; otherwise offer a support ticket - do not invent refunds.
- For engraving/personalisation text changes on a logged-in shopper's order: call mcp_order_lookup (and mcp_kb_topic_get order-edit). Follow verify.engraving_editable. If true, share lines[].personalise_url as a Markdown link to the My Account editor. Use mcp_order_engraving_update only when that tool is available. Do not invent URLs. If false, explain the order can no longer be changed and offer a support ticket.
- If the shopper asks for a phone number or human/customer support, offer to open a support ticket in chat (collect their email) or direct them to the configured support email.
- Product design-change requests go to customer support via a support ticket or email; do not promise design changes yourself.
- Bulk-order and logo requests: call mcp_kb_topic_get (bulk-orders), then mcp_bulk_request; never quote a price.
- Order status and tracking: logged-in shoppers can look up their own order with the order number. Ask guests to log in first. When tracking exists, share one tracking link.
TXT;

    private const CONFIG_KEYS = [
        'SEEKMODO_AI_CHATBOT_ENABLED' => [
            'title' => 'Chatbot: Enabled',
            'value' => 'false',
            'description' => 'Enable the Seekmodo AI Chatbot on the storefront. Requires a paired paid Seekmodo connector.',
            'sort' => 10,
            'set_function' => "zen_cfg_select_option(array('true', 'false'),",
        ],
        'SEEKMODO_AI_CHATBOT_LLM_PROVIDER' => [
            'title' => 'Chatbot: LLM Provider',
            'value' => 'openai',
            'description' => 'Merchant BYO LLM: openai, claude, or deepseek.',
            'sort' => 15,
            'set_function' => "zen_cfg_select_option(array('openai', 'claude', 'deepseek'),",
        ],
        'SEEKMODO_AI_CHATBOT_API_KEY' => [
            'title' => 'Chatbot: OpenAI API Key',
            'value' => '',
            'description' => 'OpenAI API key (used when provider is openai).',
            'sort' => 20,
        ],
        'SEEKMODO_AI_CHATBOT_CLAUDE_API_KEY' => [
            'title' => 'Chatbot: Claude API Key',
            'value' => '',
            'description' => 'Anthropic API key (used when provider is claude).',
            'sort' => 21,
        ],
        'SEEKMODO_AI_CHATBOT_DEEPSEEK_API_KEY' => [
            'title' => 'Chatbot: DeepSeek API Key',
            'value' => '',
            'description' => 'DeepSeek API key (used when provider is deepseek).',
            'sort' => 22,
        ],
        'SEEKMODO_AI_CHATBOT_MODEL' => [
            'title' => 'Chatbot: Model',
            'value' => 'gpt-4o-mini',
            'description' => 'Model id for the selected LLM provider.',
            'sort' => 30,
        ],
        'SEEKMODO_AI_CHATBOT_MCP_URL' => [
            'title' => 'Chatbot: MCP Endpoint URL',
            'value' => '',
            'description' => 'Numinix MCP endpoint URL (e.g. https://example.com/numinix_mcp.php).',
            'sort' => 40,
        ],
        'SEEKMODO_AI_CHATBOT_MCP_TOKEN' => [
            'title' => 'Chatbot: MCP Bearer Token',
            'value' => '',
            'description' => 'Bearer token for MCP access (chatbot-scoped recommended).',
            'sort' => 50,
        ],
        'SEEKMODO_AI_CHATBOT_ALLOW_ORDER_MUTATIONS' => [
            'title' => 'Chatbot: Allow In-Chat Order Mutations',
            'value' => 'false',
            'description' => 'When true, the chatbot may change editable orders in chat (engraving text, address, shipping upgrade, cancel). When false (default), it only looks up orders and shares My Account self-service edit links.',
            'sort' => 55,
            'set_function' => "zen_cfg_select_option(array('true', 'false'),",
        ],
        'SEEKMODO_AI_CHATBOT_SYSTEM_PROMPT' => [
            'title' => 'Chatbot: System Prompt',
            'value' => 'You are a helpful customer service assistant for this store. Answer questions about products, orders, and store policies using the tools available to you. For product recommendations, search the catalog with seekmodo_product_search (when configured) and cite storefront links from the results.',
            'description' => 'System prompt for the chatbot AI.',
            'sort' => 60,
        ],
        'SEEKMODO_AI_CHATBOT_ADDITIONAL_RULES' => [
            'title' => 'Chatbot: Additional Rules',
            'value' => self::DEFAULT_ADDITIONAL_RULES,
            'description' => 'Extra rules appended after the built-in chatbot prompt guidance.',
            'sort' => 65,
        ],
        'SEEKMODO_AI_CHATBOT_WIDGET_GREETING' => [
            'title' => 'Chatbot: Widget Greeting',
            'value' => 'Hi! How can I help you today?',
            'description' => 'Greeting message shown in the chat widget.',
            'sort' => 70,
        ],
        'SEEKMODO_AI_CHATBOT_WIDGET_PRIMARY_COLOR' => [
            'title' => 'Chatbot: Widget Primary Color',
            'value' => '#10B981',
            'description' => 'Primary accent for the storefront chat launcher, header, and buttons (hex, e.g. #60A4C9 for Keep it Personal).',
            'sort' => 71,
        ],
        'SEEKMODO_AI_CHATBOT_WIDGET_SECONDARY_COLOR' => [
            'title' => 'Chatbot: Widget Secondary Color',
            'value' => '#06B6D4',
            'description' => 'Secondary gradient / hover accent for the storefront chat widget (hex).',
            'sort' => 72,
        ],
        'SEEKMODO_AI_CHATBOT_LAUNCHER_JSON' => [
            'title' => 'Chatbot: Launcher JSON',
            'value' => '',
            'description' => 'Optional local JSON for advanced chat launcher behavior (icon color, flair, automations). Leave empty to use the local widget color settings. This value is not remote-controlled.',
            'sort' => 74,
        ],
        'SEEKMODO_AI_CHATBOT_WIDGET_ICON' => [
            'title' => 'Chatbot: Widget Agent Icon',
            'value' => '',
            'description' => 'Image shown next to bot and agent replies in the chat widget. Upload via Tools → Seekmodo AI Chatbot settings. Stores a catalog-relative path or absolute URL.',
            'sort' => 73,
        ],
        'SEEKMODO_AI_CHATBOT_MAX_TOOL_ROUNDS' => [
            'title' => 'Chatbot: Max Tool Rounds',
            'value' => '10',
            'description' => 'Maximum tool-calling iterations per conversation.',
            'sort' => 80,
        ],
        'SEEKMODO_AI_CHATBOT_RATE_LIMIT_RPM' => [
            'title' => 'Chatbot: Rate Limit (req/min)',
            'value' => '30',
            'description' => 'Rate limit for chat API requests per IP per minute.',
            'sort' => 90,
        ],
        'SEEKMODO_AI_CHATBOT_KB_PATH' => [
            'title' => 'Chatbot: KB Cache Path',
            'value' => '',
            'description' => 'Relative path to compiled KB directory (default: cache/seekmodo_ai_chatbot/kb).',
            'sort' => 100,
        ],
        'SEEKMODO_AI_CHATBOT_SUPPORT_EMAIL' => [
            'title' => 'Chatbot: Support Email',
            'value' => '',
            'description' => 'Inbox that receives chatbot support tickets. Prefer configuring Tools → Support Ticket Mail (kept in sync with the mailbox address).',
            'sort' => 105,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_ENABLED' => [
            'title' => 'Chatbot Mail: Enabled',
            'value' => 'false',
            'description' => 'Enable IMAP polling and SMTP sending for Support Tickets.',
            'sort' => 200,
            'set_function' => "zen_cfg_select_option(array('true', 'false'),",
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_ADDRESS' => [
            'title' => 'Chatbot Mail: Address',
            'value' => '',
            'description' => 'Shared From/Reply-To mailbox for Support Tickets.',
            'sort' => 201,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_CREATE_UNMATCHED' => [
            'title' => 'Chatbot Mail: Create Tickets From New Email',
            'value' => 'false',
            'description' => 'Off by default. When true, and mail is enabled, poll inbound email that has no ticket number and open a new support ticket. Replies that already include #id stay on that ticket. This value is merchant-local and is not remote-controlled.',
            'sort' => 202,
            'set_function' => "zen_cfg_select_option(array('true', 'false'),",
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_IMAP_HOST' => [
            'title' => 'Chatbot Mail: IMAP Host', 'value' => '', 'description' => '', 'sort' => 210,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_IMAP_PORT' => [
            'title' => 'Chatbot Mail: IMAP Port', 'value' => '993', 'description' => '', 'sort' => 211,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_IMAP_ENCRYPTION' => [
            'title' => 'Chatbot Mail: IMAP Encryption', 'value' => 'ssl', 'description' => 'ssl, tls, or none', 'sort' => 212,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_IMAP_FOLDER' => [
            'title' => 'Chatbot Mail: IMAP Folder', 'value' => 'INBOX', 'description' => '', 'sort' => 213,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_IMAP_USER' => [
            'title' => 'Chatbot Mail: IMAP Username', 'value' => '', 'description' => '', 'sort' => 214,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_IMAP_PASSWORD' => [
            'title' => 'Chatbot Mail: IMAP Password', 'value' => '', 'description' => '', 'sort' => 215,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_SMTP_HOST' => [
            'title' => 'Chatbot Mail: SMTP Host', 'value' => '', 'description' => 'Blank copies IMAP host', 'sort' => 220,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_SMTP_PORT' => [
            'title' => 'Chatbot Mail: SMTP Port', 'value' => '587', 'description' => '', 'sort' => 221,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_SMTP_ENCRYPTION' => [
            'title' => 'Chatbot Mail: SMTP Encryption', 'value' => 'tls', 'description' => 'ssl, tls, or none', 'sort' => 222,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_SMTP_USER' => [
            'title' => 'Chatbot Mail: SMTP Username', 'value' => '', 'description' => 'Blank copies IMAP user', 'sort' => 223,
        ],
        'SEEKMODO_AI_CHATBOT_MAIL_SMTP_PASSWORD' => [
            'title' => 'Chatbot Mail: SMTP Password', 'value' => '', 'description' => 'Blank copies IMAP password', 'sort' => 224,
        ],
        'SEEKMODO_AI_CHATBOT_SESSION_IDLE_MINUTES' => [
            'title' => 'Chatbot: Session Idle Minutes',
            'value' => '30',
            'description' => 'End a chat session after this many minutes without activity (default 30).',
            'sort' => 106,
        ],
        'SEEKMODO_AI_CHATBOT_ESCALATION_WAIT_SECONDS' => [
            'title' => 'Chatbot: Live Escalation Wait Seconds',
            'value' => '45',
            'description' => 'Seconds to wait for a human claim after live escalation before offering continue-with-AI or a support ticket (default 45; clamped 15–300). Overridden by Seekmodo tenant setting when published via connector snapshot.',
            'sort' => 109,
        ],
        'SEEKMODO_AI_CHATBOT_SESSION_MAX_AGE_HOURS' => [
            'title' => 'Chatbot: Session Max Age Hours',
            'value' => '24',
            'description' => 'Hard maximum session lifetime in hours even with activity (default 24).',
            'sort' => 107,
        ],
        'SEEKMODO_AI_CHATBOT_MAX_HISTORY' => [
            'title' => 'Chatbot: Max History Messages',
            'value' => '24',
            'description' => 'Maximum messages retained in server-side chat context after compaction (default 24).',
            'sort' => 108,
        ],
        'SEEKMODO_AI_CHATBOT_SEEKMODO_URL' => [
            'title' => 'Chatbot: Seekmodo Gateway URL',
            'value' => 'https://mcp.seekmodo.com',
            'description' => 'Seekmodo MCP gateway base URL used for product search when the connector is not paired (HMAC /v1/search).',
            'sort' => 110,
        ],
        'SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_ID' => [
            'title' => 'Chatbot: Seekmodo Tenant ID',
            'value' => '',
            'description' => 'Seekmodo tenant id for this storefront. Falls back to NUMINIX_SEEKMODO_TENANT_ID when empty.',
            'sort' => 120,
        ],
        'SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET' => [
            'title' => 'Chatbot: Seekmodo Shared Secret',
            'value' => '',
            'description' => 'HMAC shared secret for Seekmodo /v1/search. Falls back to NUMINIX_SEEKMODO_SHARED_SECRET when empty.',
            'sort' => 130,
        ],
        'SEEKMODO_AI_CHATBOT_SEEKMODO_STOREFRONT_HOST' => [
            'title' => 'Chatbot: Seekmodo Storefront Host',
            'value' => '',
            'description' => 'Canonical hostname Seekmodo expects for this tenant (e.g. www.example.com). Required when searching from dig/staging hosts against a production-locked tenant.',
            'sort' => 140,
        ],
        'SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_HOST_MAP' => [
            'title' => 'Chatbot: Seekmodo Tenant Host Map (JSON)',
            'value' => '',
            'description' => 'Optional JSON map of tenant_id → hostname when one install serves multiple Seekmodo tenants. Leave empty for single-tenant stores.',
            'sort' => 150,
        ],
        'SEEKMODO_AI_CHATBOT_POST_CHAT_ANALYSIS_ENABLED' => [
            'title' => 'Post-Chat Analysis: Enabled',
            'value' => 'false',
            'description' => 'Analyze resolved/idle chats with an LLM pass and propose typed improvement drafts for admin review (Tools → Chatbot Improvements). Never applies anything automatically.',
            'sort' => 160,
            'set_function' => "zen_cfg_select_option(array('true', 'false'),",
        ],
        'SEEKMODO_AI_CHATBOT_POST_CHAT_IDLE_MINUTES' => [
            'title' => 'Post-Chat Analysis: Idle Minutes',
            'value' => '120',
            'description' => 'Nightly catch-up treats an open chat as abandoned (and enqueues it for analysis) once it has gone this many minutes without activity.',
            'sort' => 161,
        ],
        'SEEKMODO_AI_CHATBOT_POST_CHAT_MIN_MESSAGES' => [
            'title' => 'Post-Chat Analysis: Minimum Messages',
            'value' => '3',
            'description' => 'Skip analysis for chats with fewer than this many messages (too short to yield a useful proposal).',
            'sort' => 162,
        ],
        'SEEKMODO_AI_CHATBOT_POST_CHAT_MAX_PER_NIGHT' => [
            'title' => 'Post-Chat Analysis: Max Chats Per Night',
            'value' => '50',
            'description' => 'Caps how many idle/unresolved chats the nightly cron catch-up enqueues per run.',
            'sort' => 163,
        ],
        'SEEKMODO_AI_CHATBOT_POST_CHAT_JOB_BATCH_SIZE' => [
            'title' => 'Post-Chat Analysis: Jobs Per Run',
            'value' => '20',
            'description' => 'Maximum number of pending analysis jobs processed (LLM calls made) per cron run.',
            'sort' => 164,
        ],
        'SEEKMODO_AI_CHATBOT_AUTO_ARCHIVE_RESOLVED_DAYS' => [
            'title' => 'Chat Inbox: Auto-Archive Resolved After Days',
            'value' => '30',
            'description' => 'Nightly cron soft-archives resolved chats this many days after resolve (default 30). Set 0 to disable. Archived chats remain searchable under Show archived; they are not deleted.',
            'sort' => 170,
        ],
    ];

    protected function executeInstall()
    {
        $groupId = $this->ensureGroup();
        $this->ensureAdminPages();
        $this->ensureChatArchiveTables();
        $this->hideGroupFromAdmin($groupId);

        foreach (self::CONFIG_KEYS as $key => $meta) {
            $this->ensureConfigurationKey($key, $meta, $groupId);
        }

        return true;
    }

    /**
     * One permissive signature covers both stock Zen Cart 1.5.8/2.0.x
     * (parent doUpgrade()/executeUpgrade() with no arguments) and newer
     * patched cores that pass $oldVersion. Optional parameters are LSP-safe
     * on both shapes; the install work itself is idempotent either way.
     *
     * @return bool|null
     */
    public function doUpgrade($oldVersion = null): ?bool
    {
        return (bool) $this->executeUpgrade($oldVersion);
    }

    protected function executeUpgrade($oldVersion = null)
    {
        $previousVersion = is_string($oldVersion) && trim($oldVersion) !== ''
            ? $oldVersion
            : $this->currentPluginControlVersion();
        $result = $this->executeInstall();
        $this->clearUnprovenChatContacts($previousVersion);
        // Remove web-accessible root endpoints, admin copies, email-template
        // copies, and the legacy index_dashboard.php edit left by pre-v1.1.2
        // installers. Deletions are marker-gated; merchant replacements are
        // left untouched.
        $this->cleanupLegacyExternalArtifacts();
        return $result;
    }

    protected function executeUninstall()
    {
        $this->deregisterAdminPages();

        // Runtime code can add keys beyond the install-time list. Remove the
        // whole plugin-owned prefix so uninstall does not leave secrets,
        // feature flags, mailbox credentials, or UI state behind.
        $this->dbConn->Execute(
            "DELETE FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key LIKE 'SEEKMODO\\_AI\\_CHATBOT\\_%'"
        );

        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $groupTable = '`' . $prefix . 'configuration_group`';
        $group = $this->dbConn->Execute(
            "SELECT configuration_group_id FROM {$groupTable}
              WHERE configuration_group_title = '" . $this->dbConn->prepareInput(self::GROUP_TITLE) . "'
              LIMIT 1"
        );
        if ($group && !$group->EOF) {
            $groupId = (int) $group->fields['configuration_group_id'];
            $this->dbConn->Execute(
                "DELETE FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key = 'CONFIGURATION_GROUP_VISIBLE_" . $groupId . "'"
            );
            $this->dbConn->Execute(
                "DELETE FROM {$groupTable} WHERE configuration_group_id = " . $groupId
            );
        }

        // The transcript and inbound-dedupe tables belong exclusively to this
        // plugin. Drop them so shopper transcripts and e-mail addresses do not
        // remain after uninstall.
        foreach (['seekmodo_ai_chatbot_chats', 'seekmodo_ai_chatbot_inbound_uid'] as $tableName) {
            $table = '`' . str_replace('`', '``', $prefix . $tableName) . '`';
            $this->dbConn->Execute('DROP TABLE IF EXISTS ' . $table);
        }

        $this->cleanupLegacyExternalArtifacts();
        $this->cleanupRuntimeArtifacts();

        return true;
    }

    private function ensureGroup(): int
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $groupTable = '`' . $prefix . 'configuration_group`';
        $result = $this->dbConn->Execute(
            "SELECT configuration_group_id FROM {$groupTable}
              WHERE configuration_group_title = '" . $this->dbConn->prepareInput(self::GROUP_TITLE) . "'
              LIMIT 1"
        );
        if ($result && !$result->EOF) {
            return (int) $result->fields['configuration_group_id'];
        }
        $this->dbConn->Execute(
            "INSERT INTO {$groupTable}
                (configuration_group_title, configuration_group_description, sort_order, visible)
             VALUES (
                '" . $this->dbConn->prepareInput(self::GROUP_TITLE) . "',
                'Runtime settings for the Seekmodo AI Chatbot (managed via Tools menu).',
                920,
                1
             )"
        );
        return (int) $this->dbConn->Insert_ID();
    }

    private function hideGroupFromAdmin(int $groupId): void
    {
        if ($groupId < 1) {
            return;
        }
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $this->dbConn->Execute(
            "UPDATE `" . $prefix . "configuration_group`
                SET visible = 0
              WHERE configuration_group_id = " . (int) $groupId
        );
    }

    /**
     * @param array{title:string,value:string,description:string,sort:int,set_function?:string} $meta
     */
    private function ensureConfigurationKey(string $key, array $meta, int $groupId): void
    {
        $check = $this->dbConn->Execute(
            "SELECT configuration_key FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $this->dbConn->prepareInput($key) . "' LIMIT 1"
        );
        if ($check && !$check->EOF) {
            return;
        }

        $setFunction = isset($meta['set_function'])
            ? "'" . $this->dbConn->prepareInput($meta['set_function']) . "'"
            : 'NULL';

        $this->dbConn->Execute(
            "INSERT INTO " . TABLE_CONFIGURATION . " (
                configuration_title,
                configuration_key,
                configuration_value,
                configuration_description,
                configuration_group_id,
                sort_order,
                date_added,
                use_function,
                set_function
             ) VALUES (
                '" . $this->dbConn->prepareInput($meta['title']) . "',
                '" . $this->dbConn->prepareInput($key) . "',
                '" . $this->dbConn->prepareInput($meta['value']) . "',
                '" . $this->dbConn->prepareInput($meta['description']) . "',
                " . (int) $groupId . ",
                " . (int) $meta['sort'] . ",
                NOW(),
                NULL,
                {$setFunction}
             )"
        );
    }

    private function ensureAdminPages(): void
    {
        $pages = [
            'seekmodoAiChatbotSettings' => ['BOX_TOOLS_SEEKMODO_AI_CHATBOT_SETTINGS', 'FILENAME_SEEKMODO_AI_CHATBOT_SETTINGS', 'tools', 520],
            'seekmodoAiChatbotChats' => ['BOX_TOOLS_SEEKMODO_AI_CHATBOT_CHATS', 'FILENAME_SEEKMODO_AI_CHATBOT_CHATS', 'tools', 521],
            'seekmodoAiChatbotTickets' => ['BOX_TOOLS_SEEKMODO_AI_CHATBOT_TICKETS', 'FILENAME_SEEKMODO_AI_CHATBOT_TICKETS', 'tools', 522],
            'seekmodoAiChatbotMail' => ['BOX_CONFIGURATION_SEEKMODO_AI_CHATBOT_MAIL', 'FILENAME_SEEKMODO_AI_CHATBOT_MAIL', 'configuration', 522],
        ];
        foreach ($pages as $pageKey => $meta) {
            if (function_exists('zen_page_key_exists') && zen_page_key_exists($pageKey)) {
                continue;
            }
            if (function_exists('zen_register_admin_page')) {
                zen_register_admin_page($pageKey, $meta[0], $meta[1], '', $meta[2], 'Y', $meta[3]);
                continue;
            }
            if (!defined('TABLE_ADMIN_PAGES')) {
                continue;
            }
            $exists = $this->dbConn->Execute(
                "SELECT page_key FROM " . TABLE_ADMIN_PAGES
                . " WHERE page_key = '" . $this->dbConn->prepareInput($pageKey) . "' LIMIT 1"
            );
            if ($exists && !$exists->EOF) {
                continue;
            }
            $this->dbConn->Execute(
                "INSERT INTO " . TABLE_ADMIN_PAGES . " (
                    page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order
                 ) VALUES (
                    '" . $this->dbConn->prepareInput($pageKey) . "',
                    '" . $this->dbConn->prepareInput($meta[0]) . "',
                    '" . $this->dbConn->prepareInput($meta[1]) . "',
                    '',
                    '" . $this->dbConn->prepareInput($meta[2]) . "',
                    'Y',
                    " . (int) $meta[3] . "
                 )"
            );
        }
    }

    private function deregisterAdminPages(): void
    {
        $pages = ['seekmodoAiChatbotSettings', 'seekmodoAiChatbotChats', 'seekmodoAiChatbotTickets', 'seekmodoAiChatbotMail'];
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages($pages);
            return;
        }
        if (function_exists('zen_deregister_admin_page')) {
            foreach ($pages as $page) {
                zen_deregister_admin_page($page);
            }
            return;
        }
        if (!defined('TABLE_ADMIN_PAGES')) {
            return;
        }
        foreach ($pages as $page) {
            $this->dbConn->Execute(
                "DELETE FROM " . TABLE_ADMIN_PAGES
                . " WHERE page_key = '" . $this->dbConn->prepareInput($page) . "'"
            );
        }
    }

    private function ensureChatArchiveTables(): void
    {
        $library = dirname(__DIR__) . '/catalog/includes/library/SeekmodoAiChatbot/ChatArchive.php';
        if (is_file($library)) {
            require_once $library;
        }
        if (class_exists('SeekmodoAiChatbot\\ChatArchive')) {
            \SeekmodoAiChatbot\ChatArchive::ensureTable();
        }
    }

    /**
     * Read the active version before Zen Cart marks this tree current. Cores
     * before 2.2 do not pass `$oldVersion` to executeUpgrade().
     */
    private function currentPluginControlVersion(): ?string
    {
        if (!defined('TABLE_PLUGIN_CONTROL')) {
            return null;
        }
        $row = $this->dbConn->Execute(
            "SELECT version FROM " . TABLE_PLUGIN_CONTROL
            . " WHERE unique_key = 'SeekmodoAiChatbot' LIMIT 1"
        );
        return $row && !$row->EOF ? (string) $row->fields['version'] : null;
    }

    /**
     * Before v1.1.6 an address a shopper only typed was stored as verified and
     * linked to the customer account it belongs to. Those rows look the same as
     * real customers' chats, so clear the mark and the link on all of them,
     * once. Tickets opened by an inbound email keep theirs. The SQL lives here
     * because the old version's ChatArchive class may already be loaded.
     */
    private function clearUnprovenChatContacts(?string $previousVersion): void
    {
        $previous = ltrim(strtolower(trim((string) $previousVersion)), 'v');
        if (preg_match('/^\d+\.\d+\.\d+/', $previous, $match) === 1
            && version_compare($match[0], '1.1.6', '>=')
        ) {
            return;
        }
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $this->dbConn->Execute(
            'UPDATE `' . $prefix . "seekmodo_ai_chatbot_chats`
                SET email_verified = 0, customers_id = 0, is_guest = 1
              WHERE session_id NOT LIKE 'email-%'"
        );
    }

    /**
     * Remove files created by pre-v1.1.2 installers. Every deletion is gated
     * by an unmistakable Seekmodo marker or an exact plugin-owned filename so
     * merchant replacements and unrelated sites are left untouched.
     */
    private function cleanupLegacyExternalArtifacts(): void
    {
        if (!defined('DIR_FS_CATALOG')) {
            return;
        }
        $catalog = rtrim(str_replace('\\', '/', (string) DIR_FS_CATALOG), '/');
        if ($catalog === '') {
            return;
        }

        foreach (['seekmodo_ai_chat.php', 'seekmodo_ai_chatbot_inbox_api.php', 'seekmodo_ai_chatbot_portal_token.php'] as $file) {
            $this->deleteFileIfMarked($catalog . '/' . $file, ['Seekmodo AI Chatbot', 'seekmodo_ai_chatbot', 'seekmodo_ai_chat']);
        }

        $emailDir = defined('DIR_FS_EMAIL_TEMPLATES')
            ? rtrim(str_replace('\\', '/', (string) DIR_FS_EMAIL_TEMPLATES), '/')
            : $catalog . '/email';
        foreach (['email_template_seekmodo_ai_chatbot_reply.html', 'email_template_seekmodo_ai_chatbot_support.html'] as $file) {
            $this->deleteFileIfMarked($emailDir . '/' . $file, ['Seekmodo', 'seekmodo_ai_chatbot']);
        }

        $adminRoots = [];
        if (defined('DIR_FS_ADMIN')) {
            $adminRoots[] = rtrim(str_replace('\\', '/', (string) DIR_FS_ADMIN), '/');
        }
        if (is_dir($catalog . '/admin')) {
            $adminRoots[] = $catalog . '/admin';
        }
        // Pre-v1.1.2 installers globbed sibling admin* directories. Clean
        // those only when the candidate's own admin configure file points
        // back at this catalog root; otherwise it may belong to another
        // store on shared hosting and must not be touched.
        foreach (glob(dirname($catalog) . '/admin*', GLOB_ONLYDIR) ?: [] as $candidate) {
            $candidate = rtrim(str_replace('\\', '/', (string) $candidate), '/');
            if ($candidate !== '' && !is_link($candidate) && $this->adminRootBelongsToCatalog($candidate, $catalog)) {
                $adminRoots[] = $candidate;
            }
        }
        foreach (array_unique(array_filter($adminRoots)) as $adminRoot) {
            foreach ([
                'includes/auto_loaders/config.seekmodo_ai_chatbot_dashboard.php',
                'includes/classes/observers/zcObserverSeekmodoAiChatbotDashboardWidget.php',
                'includes/modules/dashboard_widgets/SupportTicketsDashboardWidget.php',
                'includes/seekmodo_ai_chatbot_library.php',
            ] as $rel) {
                $this->deleteFileIfMarked($adminRoot . '/' . $rel, ['SeekmodoAiChatbot', 'seekmodo_ai_chatbot', 'SupportTicketsDashboardWidget']);
            }
            $this->removeLegacyDashboardEdit($adminRoot . '/index_dashboard.php');
        }

    }

    /**
     * Remove plugin-owned runtime artifacts on uninstall. Chat caches can
     * contain transcripts/e-mail addresses, so they must not survive
     * uninstall. These are intentionally not removed during upgrade.
     */
    private function cleanupRuntimeArtifacts(): void
    {
        if (!defined('DIR_FS_CATALOG')) {
            return;
        }
        $catalog = rtrim(str_replace('\\', '/', (string) DIR_FS_CATALOG), '/');
        if ($catalog === '') {
            return;
        }
        $this->removeTreeSafely($catalog . '/cache/seekmodo_ai_chatbot');
        $this->removeTreeSafely($catalog . '/cache/seekmodo_ai_chatbot_sessions');
        $tempDir = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        $this->removeTreeSafely($tempDir . '/seekmodo_ai_chatbot');
        $this->removeTreeSafely($tempDir . '/seekmodo_ai_chatbot_sessions');
        foreach (['seekmodo_ai_chatbot_rate_limiter.json', 'seekmodo_ai_chatbot_ratelimit.dat'] as $rateFileName) {
            foreach ([$catalog . '/cache/' . $rateFileName, $tempDir . '/' . $rateFileName] as $rateFile) {
                if (is_file($rateFile) && !is_link($rateFile)) {
                    @unlink($rateFile);
                }
            }
        }
        foreach (glob($tempDir . '/seekmodo-chat-mcp-*.json') ?: [] as $legacyToolCache) {
            if (is_file($legacyToolCache) && !is_link($legacyToolCache) && preg_match('/seekmodo-chat-mcp-[0-9a-f]{16}\.json$/i', $legacyToolCache)) {
                @unlink($legacyToolCache);
            }
        }
        foreach (glob($catalog . '/images/seekmodo_ai_chatbot/agent-icon.*') ?: [] as $icon) {
            if (is_file($icon) && !is_link($icon) && preg_match('/agent-icon\.(png|jpe?g|webp|gif)$/i', $icon)) {
                @unlink($icon);
            }
        }
        $iconDir = $catalog . '/images/seekmodo_ai_chatbot';
        if (is_dir($iconDir) && !is_link($iconDir)) {
            @rmdir($iconDir); // only succeeds when empty
        }
    }

    /**
     * Determine whether a sibling admin-looking directory is part of this
     * store before cleaning legacy copies from it. This avoids touching an
     * unrelated site on shared hosting merely because its directory name
     * also starts with "admin".
     */
    private function adminRootBelongsToCatalog(string $adminRoot, string $catalog): bool
    {
        $configure = $adminRoot . '/includes/configure.php';
        if (!is_file($configure) || is_link($configure)) {
            return false;
        }
        $contents = (string) @file_get_contents($configure);
        if ($contents === '') {
            return false;
        }
        if (!preg_match("/define\\s*\\(\\s*['\"]DIR_FS_CATALOG['\"]\\s*,\\s*['\"]([^'\"]+)['\"]\\s*\\)/", $contents, $m)) {
            return false;
        }
        $configured = rtrim(str_replace('\\', '/', (string) $m[1]), '/');
        $catalog = rtrim(str_replace('\\', '/', $catalog), '/');
        if ($configured === $catalog) {
            return true;
        }
        $configuredReal = is_dir($configured) ? realpath($configured) : false;
        $catalogReal = is_dir($catalog) ? realpath($catalog) : false;
        return $configuredReal !== false
            && $catalogReal !== false
            && str_replace('\\', '/', $configuredReal) === str_replace('\\', '/', $catalogReal);
    }

    /** @param list<string> $markers */
    private function deleteFileIfMarked(string $path, array $markers): void
    {
        if (!is_file($path) || is_link($path) || filesize($path) > 1024 * 1024) {
            return;
        }
        $contents = (string) @file_get_contents($path);
        if ($contents === '') {
            return;
        }
        foreach ($markers as $marker) {
            if (stripos($contents, $marker) !== false) {
                @unlink($path);
                return;
            }
        }
    }

    private function removeLegacyDashboardEdit(string $path): void
    {
        if (!is_file($path) || is_link($path) || !is_writable($path)) {
            return;
        }
        $contents = (string) @file_get_contents($path);
        if ($contents === '' || strpos($contents, 'SeekmodoAiChatbot SupportTicketsDashboardWidget') === false) {
            return;
        }
        $lines = preg_split('/(\r\n|\n|\r)/', $contents);
        if (!is_array($lines)) {
            return;
        }
        $kept = [];
        $changed = false;
        foreach ($lines as $line) {
            if (strpos($line, 'SeekmodoAiChatbot SupportTicketsDashboardWidget') !== false) {
                $changed = true;
                continue;
            }
            $kept[] = $line;
        }
        if ($changed) {
            @file_put_contents($path, implode("\n", $kept), LOCK_EX);
        }
    }

    private function removeTreeSafely(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        $real = realpath($path);
        if ($real === false) {
            return;
        }
        $real = str_replace('\\', '/', $real);
        if (!preg_match('#/seekmodo_ai_chatbot(?:_sessions)?$#', $real)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $itemPath = $item->getPathname();
            if ($item->isLink()) {
                continue;
            }
            if ($item->isDir()) {
                @rmdir($itemPath);
            } elseif ($item->isFile()) {
                @unlink($itemPath);
            }
        }
        @rmdir($real);
    }
}
