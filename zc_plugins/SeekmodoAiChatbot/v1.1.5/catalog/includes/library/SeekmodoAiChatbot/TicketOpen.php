<?php
declare(strict_types=1);

namespace SeekmodoAiChatbot;

/**
 * Cross-connector chatbot → ticket open shape.
 * Keep in sync with packages/seekmodo-chat TicketOpen (Seekmodo monorepo).
 */
final class TicketOpen
{
    /**
     * @param list<array{role?: string, content?: string, date?: string, admin_name?: string}> $transcript
     * @return list<array{role: string, content: string, date?: string, admin_name?: string}>
     */
    public static function shapeLines(string $customerQuestion, array $transcript = [], string $aiSummary = ''): array
    {
        if (class_exists('\\Numinix\\SeekmodoChat\\TicketOpen', false)
            || (function_exists('class_exists') && class_exists('\\Numinix\\SeekmodoChat\\TicketOpen'))) {
            /** @var list<array{role: string, content: string, date?: string, admin_name?: string}> $shaped */
            $shaped = \Numinix\SeekmodoChat\TicketOpen::shapeLines($customerQuestion, $transcript, $aiSummary);
            return $shaped;
        }
        $question = trim($customerQuestion);
        $qn = $question !== '' ? self::norm($question) : '';
        $out = [];
        if ($question !== '') {
            $out[] = ['role' => 'user', 'content' => $question];
        }
        foreach ($transcript as $line) {
            if (!is_array($line)) {
                continue;
            }
            $content = trim((string) ($line['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $role = trim((string) ($line['role'] ?? 'user')) ?: 'user';
            if ($role === 'user' && $qn !== '' && self::norm($content) === $qn) {
                continue;
            }
            $row = ['role' => $role, 'content' => $content];
            $date = trim((string) ($line['date'] ?? ''));
            if ($date !== '') {
                $row['date'] = $date;
            }
            $admin = trim((string) ($line['admin_name'] ?? ''));
            if ($admin !== '') {
                $row['admin_name'] = $admin;
            }
            $out[] = $row;
        }
        $ai = trim($aiSummary);
        if ($ai !== '') {
            $out[] = [
                'role' => 'agent_note',
                'content' => strpos($ai, 'AI context:') === 0 ? $ai : ("AI context:\n" . $ai),
            ];
        }
        return $out;
    }

    /**
     * @param list<array{role?: string, content?: string, date?: string, admin_name?: string}> $transcript
     * @param array{email: string, name?: string}|null $actingAgent
     * @return array<string, mixed>
     */
    public static function createFromChatbotPayload(
        string $customerQuestion,
        string $requesterEmail,
        string $requesterName = '',
        string $aiSummary = '',
        array $transcript = [],
        string $subject = '',
        string $chatRef = '',
        ?array $actingAgent = null,
        bool $assignSelf = false,
        bool $sendAck = false
    ): array {
        $payload = [
            'action' => 'create_from_chatbot',
            'customer_question' => trim($customerQuestion),
            'requester_email' => strtolower(trim($requesterEmail)),
            'requester_name' => trim($requesterName),
            'assign_self' => $assignSelf,
            'send_ack' => $sendAck,
        ];
        $ai = trim($aiSummary);
        if ($ai !== '') {
            $payload['ai_summary'] = $ai;
        }
        if ($transcript !== []) {
            $payload['transcript'] = $transcript;
        }
        $subject = trim($subject);
        if ($subject !== '') {
            $payload['subject'] = $subject;
        }
        $chatRef = trim($chatRef);
        if ($chatRef !== '') {
            $payload['chat_ref'] = $chatRef;
        }
        if ($actingAgent !== null && trim((string) ($actingAgent['email'] ?? '')) !== '') {
            $payload['acting_agent'] = [
                'email' => strtolower(trim((string) $actingAgent['email'])),
                'name' => trim((string) ($actingAgent['name'] ?? '')),
            ];
        }
        return $payload;
    }

    public static function formatEmailBody(
        string $customerName,
        string $customerEmail,
        string $customerQuestion,
        string $transcriptText,
        string $aiSummary = '',
        string $sessionId = '',
        int $chatId = 0,
        ?bool $loggedIn = null
    ): string {
        $question = trim($customerQuestion) !== '' ? trim($customerQuestion) : '(No customer question provided.)';
        $ai = trim($aiSummary);
        $transcript = trim($transcriptText) !== '' ? trim($transcriptText) : '(No prior messages in this chat.)';
        $lines = [
            'A shopper asked the storefront chatbot to contact customer support.',
            '',
            'Customer name: ' . $customerName,
            'Customer email: ' . $customerEmail,
        ];
        if ($sessionId !== '') {
            $lines[] = 'Chat session: ' . $sessionId;
        }
        if ($chatId > 0) {
            $lines[] = 'Support ticket: #' . $chatId;
        }
        if ($loggedIn !== null) {
            $lines[] = 'Logged in: ' . ($loggedIn ? 'yes' : 'no');
        }
        $lines[] = '';
        $lines[] = '----- Customer request -----';
        $lines[] = $question;
        $lines[] = '';
        if ($ai !== '') {
            $lines[] = '----- AI context (internal — not from the customer) -----';
            $lines[] = $ai;
            $lines[] = '';
        }
        $lines[] = '----- Chat transcript -----';
        $lines[] = $transcript;
        $lines[] = '----- End transcript -----';
        return implode("\n", $lines);
    }

    private static function norm(string $s): string
    {
        $s = trim((string) preg_replace('/\s+/', ' ', $s));
        return strtolower($s);
    }
}
