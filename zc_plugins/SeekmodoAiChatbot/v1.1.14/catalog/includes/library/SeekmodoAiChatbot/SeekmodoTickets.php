<?php
/**
 * Seekmodo central ticketing client.
 *
 * Tickets live in Seekmodo (one queue per tenant). The Zen Cart admin proxies
 * the shared ticket UI through this class: every call is signed with the
 * chatbot's Seekmodo pairing (body-only HMAC-SHA256, same envelope as the
 * inbox API) and carries the logged-in admin as acting_agent so Seekmodo can
 * map them to a support agent by email.
 */

namespace SeekmodoAiChatbot;

class SeekmodoTickets
{
    public const DEFAULT_API_URL = 'https://seekmodo.com/api/platform/tickets_api';

    /**
     * Actions the admin UI may call (least privilege).
     *
     * inbound_email is reserved for the mail poller; shopper_* and csat_submit
     * belong to the storefront portal. Tenant-config and bulk actions
     * (settings_set, macros_set/remove, suppressions_*, quarantine_*, merge,
     * bulk_update) stay in admin.seekmodo.com.
     */
    public const ADMIN_ACTIONS = [
        'list', 'get', 'poll', 'agents', 'create', 'create_from_chatbot', 'reply', 'note', 'update',
        'assign', 'watch', 'unwatch', 'presence', 'convert_from_chat', 'settings_get',
        'forward_create', 'forward_reply',
        'attachment_get', 'participants_add', 'participants_remove', 'macros_list',
    ];

    /** @return array{0:string,1:string}|null tenant id + shared secret */
    public static function credentials(): ?array
    {
        $pairs = [
            ['SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_ID', 'SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET'],
            ['NUMINIX_SEEKMODO_TENANT_ID', 'NUMINIX_SEEKMODO_SHARED_SECRET'],
        ];
        foreach ($pairs as [$tenantKey, $secretKey]) {
            $tenant = defined($tenantKey) ? trim((string) constant($tenantKey)) : '';
            $secret = defined($secretKey) ? trim((string) constant($secretKey)) : '';
            if ($tenant !== '' && $secret !== '') {
                return [$tenant, $secret];
            }
        }
        return null;
    }

    public static function isPaired(): bool
    {
        return self::credentials() !== null;
    }

    public static function apiUrl(): string
    {
        $url = defined('SEEKMODO_AI_CHATBOT_TICKETS_API_URL')
            ? trim((string) SEEKMODO_AI_CHATBOT_TICKETS_API_URL) : '';
        if ($url === '') {
            return self::DEFAULT_API_URL;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $loopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if ($scheme === 'https' || ($scheme === 'http' && $loopback)) {
            return $url;
        }
        return self::DEFAULT_API_URL;
    }

    /** @return array{email:string,name:string}|null */
    public static function actingAgent(int $adminId): ?array
    {
        global $db;
        if ($adminId < 1 || !isset($db) || !defined('TABLE_ADMIN')) {
            return null;
        }
        $row = $db->Execute(
            'SELECT admin_name, admin_email FROM ' . TABLE_ADMIN
            . ' WHERE admin_id = ' . (int) $adminId . ' LIMIT 1'
        );
        if ($row->EOF) {
            return null;
        }
        $email = strtolower(trim((string) $row->fields['admin_email']));
        if ($email === '' || strpos($email, '@') === false) {
            return null;
        }
        $name = trim((string) $row->fields['admin_name']);
        return ['email' => $email, 'name' => $name !== '' ? $name : $email];
    }

    /**
     * Signed POST to tickets_api.
     *
     * @param array<string, mixed> $payload must include action
     * @return array<string, mixed>
     */
    public static function dispatch(array $payload, int $timeout = 20): array
    {
        $creds = self::credentials();
        if ($creds === null) {
            return ['ok' => false, 'error' => 'not_paired'];
        }
        [$tenant, $secret] = $creds;
        $payload['tenant_id'] = $tenant;
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return ['ok' => false, 'error' => 'encode_failed'];
        }
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'curl_missing'];
        }
        $ch = curl_init(self::apiUrl());
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Seekmodo-Tenant: ' . $tenant,
                'X-Seekmodo-Timestamp: ' . time(),
                'X-Seekmodo-Signature: ' . hash_hmac('sha256', $body, $secret),
            ],
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if (PHP_VERSION_ID < 80000) { // curl_close() is a no-op since PHP 8.0 and deprecated in 8.5
            curl_close($ch);
        }
        if (!is_string($raw) || $raw === '') {
            return ['ok' => false, 'error' => 'network_error', 'detail' => $err];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => 'bad_response', 'status' => $status];
        }
        if ($status >= 400 && !isset($decoded['ok'])) {
            $decoded['ok'] = false;
        }
        return $decoded;
    }

    /**
     * Convert a store chat into a Seekmodo ticket.
     *
     * @param array<string, mixed> $chat ChatArchive::getById row (messages decoded)
     * @param array{email:string,name:string} $agent
     * @return array<string, mixed>
     */
    public static function convertChat(array $chat, array $agent, bool $assignSelf = true): array
    {
        $transcript = [];
        foreach ((array) ($chat['messages'] ?? []) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $content = trim((string) ($m['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $transcript[] = [
                'role' => (string) ($m['role'] ?? 'user'),
                'content' => $content,
                'date' => (string) ($m['date'] ?? ''),
                'admin_name' => (string) ($m['admin_name'] ?? ''),
            ];
        }
        return self::dispatch([
            'action' => 'convert_from_chat',
            'chat_ref' => 'store:' . (int) ($chat['chat_id'] ?? 0),
            'transcript' => $transcript,
            'requester_email' => (string) ($chat['customer_email'] ?? ''),
            'requester_name' => (string) ($chat['customer_name'] ?? ''),
            'assign_self' => $assignSelf,
            'acting_agent' => $agent,
        ]);
    }

    /**
     * The admin as a ticket agent, else the store owner (MCP and other
     * callers without a Zen Cart admin).
     *
     * @return array{email:string,name:string}|null
     */
    public static function agentFor(int $adminId): ?array
    {
        $agent = self::actingAgent($adminId);
        if ($agent !== null) {
            return $agent;
        }
        $email = defined('STORE_OWNER_EMAIL_ADDRESS') ? strtolower(trim((string) STORE_OWNER_EMAIL_ADDRESS)) : '';
        if ($email === '' || strpos($email, '@') === false) {
            return null;
        }
        $name = defined('STORE_OWNER') ? trim((string) STORE_OWNER) : '';
        return ['email' => $email, 'name' => $name !== '' ? $name : $email];
    }

    /**
     * Email the shopper from Seekmodo Tickets instead of the store's SMTP:
     * the chat becomes a ticket (or reuses the one it has; convert is
     * idempotent per chat) and the reply posts there, so it goes out with
     * the same sender and reply address as every other ticket email.
     *
     * Once sent, the reply and a note are added to the local chat and the
     * chat is resolved, so it does not wait for an answer that will arrive
     * in Tickets. Same flow as admin.seekmodo.com's Chat "Email" reply.
     *
     * @param array<string, mixed> $chat ChatArchive::getById row, before the reply
     * @return array{ok:bool,number?:int,error?:string}
     */
    public static function replyViaTicket(array $chat, int $adminId, string $body): array
    {
        $agent = self::agentFor($adminId);
        if ($agent === null) {
            return ['ok' => false, 'error' => 'agent_missing'];
        }
        // Convert before appending the reply locally, or the first
        // conversion would copy it into the ticket ahead of the real reply.
        $number = self::ticketNumberFor($chat, $agent, true);
        if ($number < 1) {
            return ['ok' => false, 'error' => 'ticket_convert_failed'];
        }
        $replied = self::dispatch([
            'action' => 'reply',
            'number' => $number,
            'body' => $body,
            'acting_agent' => $agent,
        ]);
        if (empty($replied['ok'])) {
            return ['ok' => false, 'error' => (string) ($replied['error'] ?? 'reply_failed'), 'number' => $number];
        }
        $chatId = (int) ($chat['chat_id'] ?? 0);
        ChatArchive::appendAdminMessage($chatId, $body, $adminId);
        ChatArchive::appendAgentNote(
            $chatId,
            'Emailed the customer from Seekmodo ticket #' . $number . '. Continue the conversation in Tickets.',
            $adminId
        );
        ChatArchive::setStatus($chatId, 'resolved', $adminId);
        ChatAgent::stampSessionHandedOff((string) ($chat['session_id'] ?? ''));
        return ['ok' => true, 'number' => $number];
    }

    /**
     * Post a shopper's message (storefront portal) on the chat's ticket, so
     * agents see it in Tickets instead of a store SMTP notice.
     *
     * @param array<string, mixed> $chat chat as it was before the message was appended
     * @param array{email:string,name:string} $agent
     * @return array{ok:bool,number?:int,error?:string}
     */
    public static function customerMessageViaTicket(array $chat, array $agent, string $body): array
    {
        $number = self::ticketNumberFor($chat, $agent, false);
        if ($number < 1) {
            return ['ok' => false, 'error' => 'ticket_convert_failed'];
        }
        $result = self::dispatch([
            'action' => 'inbound_email',
            'number' => $number,
            'from_email' => strtolower(trim((string) ($chat['customer_email'] ?? ''))),
            'from_name' => (string) ($chat['customer_name'] ?? ''),
            'subject' => '',
            'body' => $body,
            'channel' => 'portal',
        ]);
        if (empty($result['ok'])) {
            return ['ok' => false, 'error' => (string) ($result['error'] ?? 'inbound_failed'), 'number' => $number];
        }
        return ['ok' => true, 'number' => (int) ($result['number'] ?? $number)];
    }

    /** @param array<string, mixed> $chat */
    private static function ticketNumberFor(array $chat, array $agent, bool $assignSelf): int
    {
        $converted = self::convertChat($chat, $agent, $assignSelf);
        if (empty($converted['ok'])) {
            return 0;
        }
        return (int) ($converted['number'] ?? ($converted['ticket']['number'] ?? 0));
    }

    /**
     * Hand a parsed inbound email to Seekmodo. Seekmodo threads it onto the
     * matching ticket (by reply token / subject number) or opens a new one.
     *
     * @return array<string, mixed>
     */
    public static function inboundEmail(
        string $fromEmail,
        string $fromName,
        string $subject,
        string $body,
        string $messageId,
        string $inReplyTo = '',
        string $references = ''
    ): array {
        return self::dispatch([
            'action' => 'inbound_email',
            'from_email' => $fromEmail,
            'from_name' => $fromName,
            'subject' => $subject,
            'body' => $body,
            'message_id' => $messageId,
            'in_reply_to' => $inReplyTo,
            'references' => $references,
            'channel' => 'store_imap',
        ]);
    }
}
