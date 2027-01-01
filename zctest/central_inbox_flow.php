<?php
/**
 * zctest custom test (remote_php): centralized staff-inbox HMAC contract.
 *
 * The store no longer ships local Chats/Tickets staff consoles. This test
 * exercises the encapsulated storefront inbox API exactly as the centralized
 * Seekmodo inbox does: timestamp-covered v2 HMAC, replay protection, ticket
 * creation from a chat session, staff claim/note/live reply/assignment, and
 * resolve/reopen/archive lifecycle. It uses only the disposable fixture's
 * configured test tenant credentials and never prints secrets.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root']) || empty($context['base_url'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
$failures = 0;

function central_check(bool $ok, string $message, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $message . ($ok || $detail === '' ? '' : ' -- ' . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}

require $root . '/includes/configure.php';
$db = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
central_check(!$db->connect_errno, 'fixture database connection opened');
if ($db->connect_errno) {
    exit(1);
}

function central_config(mysqli $db, string $key): string
{
    $table = DB_PREFIX . 'configuration';
    $stmt = $db->prepare("SELECT configuration_value FROM {$table} WHERE configuration_key = ? LIMIT 1");
    if (!$stmt) {
        return '';
    }
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return is_array($row) ? trim((string) $row['configuration_value']) : '';
}

$tenant = central_config($db, 'SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_ID');
$secret = central_config($db, 'SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET');
if ($tenant === '' || $secret === '') {
    $tenant = central_config($db, 'NUMINIX_SEEKMODO_TENANT_ID');
    $secret = central_config($db, 'NUMINIX_SEEKMODO_SHARED_SECRET');
}
central_check($tenant !== '' && $secret !== '', 'fixture has paired inbox credentials');
if ($tenant === '' || $secret === '') {
    exit(1);
}

$endpoint = rtrim((string) $context['base_url'], '/') . '/index.php?seekmodo_ai_chatbot_endpoint=inbox-api';

/**
 * @param array<string, mixed> $payload
 * @return array{status:int,json:array<string,mixed>,raw:string,error:string,request:array{body:string,ts:string,sig:string}}
 */
function central_call(array $payload, string $tenant, string $secret, string $endpoint, array $context, ?string $fixedTs = null, ?string $fixedSig = null): array
{
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($body)) {
        return ['status' => 0, 'json' => [], 'raw' => '', 'error' => 'json_encode_failed', 'request' => ['body' => '', 'ts' => '', 'sig' => '']];
    }
    $ts = $fixedTs !== null ? $fixedTs : (string) time();
    $sig = $fixedSig !== null ? $fixedSig : hash_hmac('sha256', $ts . "\n" . $body, $secret);
    $curl = curl_init($endpoint);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Seekmodo-Tenant: ' . $tenant,
            'X-Seekmodo-Timestamp: ' . $ts,
            'X-Seekmodo-Signature-V2: ' . $sig,
        ],
    ]);
    if ((string) ($context['basic_user'] ?? '') !== '') {
        curl_setopt($curl, CURLOPT_USERPWD, $context['basic_user'] . ':' . ($context['basic_password'] ?? ''));
    }
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    if (PHP_VERSION_ID < 80000) {
        curl_close($curl);
    }
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'status' => $status,
        'json' => is_array($decoded) ? $decoded : [],
        'raw' => is_string($raw) ? $raw : '',
        'error' => (string) $error,
        'request' => ['body' => $body, 'ts' => $ts, 'sig' => $sig],
    ];
}

function central_error(array $result): string
{
    return 'http=' . $result['status'] . ' error=' . (string) ($result['json']['error'] ?? $result['error']) . ' raw=' . substr($result['raw'], 0, 240);
}

$presencePayload = ['action' => 'presence', 'admin_id' => 1, 'admin_name' => 'ZCTest Central Inbox'];
$bad = central_call($presencePayload, $tenant, str_repeat('0', 64), $endpoint, $context);
central_check($bad['status'] === 401 && (($bad['json']['error'] ?? '') === 'signature_mismatch' || ($bad['json']['error'] ?? '') === 'bad_signature_format'), 'inbox API rejects a bad v2 signature', central_error($bad));

$presence = central_call($presencePayload, $tenant, $secret, $endpoint, $context);
central_check($presence['status'] === 200 && ($presence['json']['ok'] ?? false) === true && ($presence['json']['online'] ?? false) === true, 'central presence heartbeat succeeds', central_error($presence));

$replay = central_call(
    $presencePayload,
    $tenant,
    $secret,
    $endpoint,
    $context,
    (string) $presence['request']['ts'],
    (string) $presence['request']['sig']
);
central_check($replay['status'] === 401 && ($replay['json']['error'] ?? '') === 'replay_detected', 'inbox API rejects an exact replay inside the timestamp window', central_error($replay));

$mail = central_call(['action' => 'mail_status'], $tenant, $secret, $endpoint, $context);
$forbiddenMailKeys = [];
foreach (($mail['json'] ?: []) as $key => $value) {
    if (preg_match('/password|imap_host|smtp_host|username/i', (string) $key)) {
        $forbiddenMailKeys[] = (string) $key;
    }
}
central_check($mail['status'] === 200 && ($mail['json']['ok'] ?? false) === true && $forbiddenMailKeys === [], 'mail status succeeds without mailbox secrets', implode(',', $forbiddenMailKeys) . ' ' . central_error($mail));

$create = central_call([
    'action' => 'create',
    'from_email' => 'zctest-central-create@example.invalid',
    'from_name' => 'ZCTest Central Create',
    'subject' => 'ZCTest central create evidence',
    'body' => 'Central inbox create action evidence.',
], $tenant, $secret, $endpoint, $context);
$createdChatId = (int) ($create['json']['chat_id'] ?? 0);
central_check($create['status'] === 200 && ($create['json']['ok'] ?? false) === true && $createdChatId > 0, 'central email-ticket create action reaches the core mail bootstrap', central_error($create));
if ($createdChatId > 0) {
    $table = DB_PREFIX . 'seekmodo_ai_chatbot_chats';
    $stmt = $db->prepare("DELETE FROM `{$table}` WHERE chat_id = ?");
    if ($stmt) {
        $stmt->bind_param('i', $createdChatId);
        $stmt->execute();
        $stmt->close();
    }
}

$runPart = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($context['run_id'] ?? 'run'));
$sessionId = 'zctest-central-' . substr($runPart !== '' ? $runPart : bin2hex(random_bytes(4)), 0, 40);
$open = central_call([
    'action' => 'open_from_session',
    'session_id' => $sessionId,
    'customer_email' => 'zctest-central@example.invalid',
    'customer_name' => 'ZCTest Central',
    'email_verified' => true,
    'messages' => [
        ['role' => 'user', 'content' => 'I need help with a ZCTest central inbox order'],
        ['role' => 'assistant', 'content' => 'I am opening a staff ticket for you'],
    ],
], $tenant, $secret, $endpoint, $context);
$chatId = (int) ($open['json']['chat_id'] ?? 0);
central_check($open['status'] === 200 && ($open['json']['ok'] ?? false) === true && $chatId > 0, 'open_from_session creates a staff ticket through the inbox API', central_error($open));

if ($chatId > 0) {
    $listed = central_call(['action' => 'list', 'q' => 'ZCTest central inbox', 'per_page' => 20, 'page' => 1], $tenant, $secret, $endpoint, $context);
    $listedIds = [];
    foreach (($listed['json']['rows'] ?? []) as $row) {
        if (is_array($row)) {
            $listedIds[] = (int) ($row['chat_id'] ?? 0);
        }
    }
    central_check($listed['status'] === 200 && in_array($chatId, $listedIds, true), 'central inbox list returns the new ticket', central_error($listed));

    $detail = central_call(['action' => 'get', 'chat_id' => $chatId, 'include_notes' => true, 'evidence_nonce' => 'initial-detail'], $tenant, $secret, $endpoint, $context);
    central_check($detail['status'] === 200 && (int) ($detail['json']['chat_id'] ?? 0) === $chatId && is_array($detail['json']['messages'] ?? null), 'central inbox get returns transcript detail', central_error($detail));

    $claim = central_call(['action' => 'claim', 'chat_id' => $chatId, 'admin_id' => 1, 'admin_name' => 'ZCTest Agent'], $tenant, $secret, $endpoint, $context);
    central_check($claim['status'] === 200 && ($claim['json']['ok'] ?? false) === true && ($claim['json']['status'] ?? '') === 'live', 'central inbox claim takes the chat live', central_error($claim));

    $noteText = 'ZCTest internal central note — not shopper visible';
    $note = central_call(['action' => 'note', 'chat_id' => $chatId, 'admin_id' => 1, 'admin_name' => 'ZCTest Agent', 'body' => $noteText], $tenant, $secret, $endpoint, $context);
    central_check($note['status'] === 200 && ($note['json']['ok'] ?? false) === true, 'central inbox stores an internal staff note', central_error($note));

    $replyText = 'ZCTest central live reply **safe bold**';
    $reply = central_call(['action' => 'reply', 'chat_id' => $chatId, 'mode' => 'live', 'admin_id' => 1, 'admin_name' => 'ZCTest Agent', 'body' => $replyText], $tenant, $secret, $endpoint, $context);
    central_check($reply['status'] === 200 && ($reply['json']['ok'] ?? false) === true && ($reply['json']['status'] ?? '') === 'live', 'central inbox live staff reply succeeds', central_error($reply));

    $afterReply = central_call(['action' => 'get', 'chat_id' => $chatId, 'include_notes' => true, 'evidence_nonce' => 'after-reply-detail'], $tenant, $secret, $endpoint, $context);
    $roles = [];
    $contents = [];
    foreach (($afterReply['json']['messages'] ?? []) as $message) {
        if (is_array($message)) {
            $roles[] = (string) ($message['role'] ?? '');
            $contents[] = (string) ($message['content'] ?? '');
        }
    }
    central_check(
        in_array('agent_note', $roles, true) && in_array($noteText, $contents, true),
        'staff detail retains the internal note as staff-only content',
        central_error($afterReply) . ' roles=' . implode(',', $roles) . ' contents=' . substr(json_encode($contents, JSON_UNESCAPED_UNICODE), 0, 360)
    );
    central_check(
        in_array('admin', $roles, true) && in_array($replyText, $contents, true),
        'staff detail retains the exact live reply',
        central_error($afterReply) . ' roles=' . implode(',', $roles) . ' contents=' . substr(json_encode($contents, JSON_UNESCAPED_UNICODE), 0, 360)
    );

    // Central Seekmodo mail pushes customer email replies back into the
    // store transcript with the inbound_email action. The current webhook
    // sends no RFC message id, so a signed delivery retry carrying the same
    // body must dedupe rather than double-post the shopper message.
    $emailReplyText = 'ZCTest central customer email reply';
    $inboundPayload = ['action' => 'inbound_email', 'chat_id' => $chatId, 'body' => $emailReplyText];
    $inbound = central_call($inboundPayload + ['evidence_nonce' => 'inbound-email-initial'], $tenant, $secret, $endpoint, $context);
    central_check($inbound['status'] === 200 && ($inbound['json']['ok'] ?? false) === true && ($inbound['json']['status'] ?? '') === 'handed_off', 'central inbound email reply appends to the ticket transcript', central_error($inbound));
    $inboundRetry = central_call($inboundPayload + ['evidence_nonce' => 'inbound-email-retry'], $tenant, $secret, $endpoint, $context);
    central_check($inboundRetry['status'] === 200 && ($inboundRetry['json']['deduplicated'] ?? false) === true, 'central inbound email retry deduplicates the same reply', central_error($inboundRetry));
    $afterInbound = central_call(['action' => 'get', 'chat_id' => $chatId, 'include_notes' => true, 'evidence_nonce' => 'after-inbound-detail'], $tenant, $secret, $endpoint, $context);
    $emailReplyRows = 0;
    foreach (($afterInbound['json']['messages'] ?? []) as $message) {
        if (is_array($message) && ($message['role'] ?? '') === 'user' && ($message['channel'] ?? '') === 'email' && trim((string) ($message['content'] ?? '')) === $emailReplyText) {
            $emailReplyRows++;
        }
    }
    central_check($emailReplyRows === 1, 'staff detail retains exactly one central inbound email reply', central_error($afterInbound) . ' matches=' . $emailReplyRows);

    $assigned = central_call(['action' => 'assign', 'chat_id' => $chatId, 'seekmodo_user_id' => 'zctest-central', 'seekmodo_name' => 'ZCTest Central', 'seekmodo_email' => 'zctest-central@example.invalid'], $tenant, $secret, $endpoint, $context);
    central_check($assigned['status'] === 200 && ($assigned['json']['assigned_seekmodo_user_id'] ?? '') === 'zctest-central', 'central inbox assigns a Seekmodo teammate', central_error($assigned));
    $unassigned = central_call(['action' => 'assign', 'chat_id' => $chatId, 'seekmodo_user_id' => ''], $tenant, $secret, $endpoint, $context);
    central_check($unassigned['status'] === 200 && ($unassigned['json']['assigned_seekmodo_user_id'] ?? null) === '', 'central inbox clears a Seekmodo teammate assignment', central_error($unassigned));

    $resolved = central_call(['action' => 'resolve', 'chat_id' => $chatId, 'admin_id' => 1], $tenant, $secret, $endpoint, $context);
    central_check($resolved['status'] === 200 && ($resolved['json']['status'] ?? '') === 'resolved', 'central inbox resolve succeeds', central_error($resolved));
    $reopened = central_call(['action' => 'reopen', 'chat_id' => $chatId, 'admin_id' => 1], $tenant, $secret, $endpoint, $context);
    central_check($reopened['status'] === 200 && ($reopened['json']['ok'] ?? false) === true && ($reopened['json']['status'] ?? '') !== 'resolved', 'central inbox reopen succeeds', central_error($reopened));
    $archived = central_call(['action' => 'archive', 'chat_id' => $chatId], $tenant, $secret, $endpoint, $context);
    central_check($archived['status'] === 200 && ($archived['json']['archived'] ?? false) === true, 'central inbox archive succeeds', central_error($archived));
    $unarchived = central_call(['action' => 'unarchive', 'chat_id' => $chatId], $tenant, $secret, $endpoint, $context);
    central_check($unarchived['status'] === 200 && ($unarchived['json']['archived'] ?? true) === false, 'central inbox unarchive succeeds', central_error($unarchived));

    // The fixture is disposable, but remove the synthetic row so later shopper
    // access assertions cannot confuse it with their own chats.
    $table = DB_PREFIX . 'seekmodo_ai_chatbot_chats';
    $stmt = $db->prepare("DELETE FROM `{$table}` WHERE chat_id = ?");
    if ($stmt) {
        $stmt->bind_param('i', $chatId);
        $stmt->execute();
        $stmt->close();
    }
}

$db->close();
exit($failures === 0 ? 0 : 1);
