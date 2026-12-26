<?php
declare(strict_types=1);

namespace SeekmodoAiChatbot;

/**
 * The rules a new store starts with, under Additional Prompt Rules. They fit
 * any shop; what a store sells and offers comes from its own pages and tools.
 */
final class DefaultRules
{
    public const TEXT = <<<'TXT'
- If a message contains several questions, answer each one.
- Politely decline jokes and requests that have nothing to do with this store.
- When asked about opening hours, give the hours. Do not say the store is closed.
- When the shopper wants a person, offer the contact page or a support ticket before a phone number.
TXT;

    /** Rules that earlier versions installed, hashed by fingerprint(). */
    private const EARLIER = [
        'af7649c4325c037fbf561f5aba9f3c8447729d39',
        'b3e7f691f42032a09767852f7053f504dfd04d70',
    ];

    /** True when the merchant never edited the rules an earlier version installed. */
    public static function isEarlierDefault(string $rules): bool
    {
        return in_array(self::fingerprint($rules), self::EARLIER, true);
    }

    /** Letters and digits only: older versions stored dashes and quotes in several encodings. */
    private static function fingerprint(string $rules): string
    {
        return sha1((string) preg_replace('/[^a-z0-9]+/', '', strtolower($rules)));
    }
}
