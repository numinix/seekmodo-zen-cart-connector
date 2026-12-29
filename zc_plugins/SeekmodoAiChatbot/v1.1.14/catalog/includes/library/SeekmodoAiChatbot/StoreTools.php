<?php
declare(strict_types=1);

namespace SeekmodoAiChatbot;

/**
 * Tools the store registered with Numinix MCP and marked for shoppers.
 * See docs/CUSTOM_MCP.md.
 */
final class StoreTools
{
    private const REFRESH_SECONDS = 300;

    /** What a tool may ask the chatbot to fill in from the shopper's login. */
    private const IDENTITY = ['email', 'customers_id', 'first_name', 'last_name'];

    private McpClient $mcpClient;

    /** @var array{logged_in: bool, customers_id: int, email: string, first_name: string, last_name: string} */
    private array $shopper;

    private bool $orderChanges;

    /** @var array<string, array<string, mixed>>|null function name => tool as listed by Numinix MCP */
    private ?array $tools = null;

    /**
     * @param array{logged_in: bool, customers_id: int, email: string, first_name: string, last_name: string} $shopper
     */
    public function __construct(McpClient $mcpClient, array $shopper, bool $orderChanges)
    {
        $this->mcpClient = $mcpClient;
        $this->shopper = $shopper;
        $this->orderChanges = $orderChanges;
    }

    public function has(string $name): bool
    {
        return isset($this->tools()[$name]);
    }

    /**
     * Definitions for the assistant, for the tools this shopper may use.
     *
     * @return array<string, array<string, mixed>> by function name
     */
    public function definitions(): array
    {
        $out = [];
        foreach ($this->offered() as $name => $tool) {
            $schema = is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [];
            $schema['type'] = 'object';
            $schema['properties'] = self::assistantArguments($tool);
            $schema['required'] = array_values(array_intersect(
                is_array($schema['required'] ?? null) ? $schema['required'] : [],
                array_keys($schema['properties'])
            ));
            $out[$name] = [
                'type' => 'function',
                'function' => [
                    'name' => $name,
                    'description' => $this->withFunctionNames((string) ($tool['description'] ?? '')),
                    'parameters' => self::emptyPropertiesAsObjects($schema),
                ],
            ];
        }
        return $out;
    }

    /** The offered tools' own instructions, for the system prompt. */
    public function guidance(): string
    {
        $text = '';
        foreach ($this->offered() as $name => $tool) {
            $instructions = trim((string) ($tool['shopper']['instructions'] ?? ''));
            if ($instructions !== '') {
                $text .= "\n- {$name}: " . $this->withFunctionNames($instructions);
            }
        }
        return $text === '' ? '' : "\n\nThis store's own tools:" . $text . "\n";
    }

    /**
     * @param array<string, mixed> $arguments what the assistant chose
     * @return array<string, mixed>
     */
    public function call(string $name, array $arguments): array
    {
        $tool = $this->tools()[$name] ?? null;
        if ($tool === null) {
            return ['ok' => false, 'error' => 'store_tool_unavailable', 'message' => 'That tool is not available.'];
        }
        if (self::needsLogin($tool) && !$this->shopper['logged_in']) {
            return [
                'ok' => false,
                'error' => 'login_required',
                'message' => 'This is only available when the shopper is logged in to their store account.',
            ];
        }
        if (self::changesOrder($tool) && !$this->orderChanges) {
            return [
                'ok' => false,
                'error' => 'order_mutations_disabled',
                'message' => 'In-chat order changes are disabled. Share self-service links or open a support ticket.',
            ];
        }

        $arguments = array_intersect_key($arguments, self::assistantArguments($tool));
        foreach (self::identity($tool) as $argument => $field) {
            $arguments[$argument] = $this->shopper[$field];
        }

        try {
            return $this->mcpClient->toolAnswer((string) $tool['name'], $arguments);
        } catch (ChatbotException $e) {
            $error = strtolower((string) ($e->context()['curl_error'] ?? ''));
            if (!empty($tool['mutates']) && (strpos($error, 'timed out') !== false || strpos($error, 'timeout') !== false)) {
                return [
                    'ok' => false,
                    'error' => 'store_tool_timeout',
                    'message' => 'This is taking longer than expected and may still finish. Ask the shopper to wait a moment, then check the result before you try again or open a ticket.',
                ];
            }
            return [
                'ok' => false,
                'error' => 'store_tool_unavailable',
                'message' => 'The store could not answer that right now.',
            ];
        }
    }

    /**
     * Ask the store for its list again. The shopper never waits for this: it
     * runs when the page or reply has been sent.
     */
    public function refreshAfterResponse(): void
    {
        register_shutdown_function(function (): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            $this->refresh();
        });
    }

    public function refresh(): void
    {
        $path = self::cachePath();
        if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0750, true) && !is_dir(dirname($path))) {
            return;
        }
        // When the store does not answer, the last list stays and nobody asks
        // again until it is due.
        if (is_file($path)) {
            @touch($path);
        } else {
            @file_put_contents($path, '[]', LOCK_EX);
        }
        try {
            $listed = $this->mcpClient->listTools(5);
        } catch (ChatbotException $e) {
            return;
        }
        $tools = [];
        foreach ($listed as $tool) {
            if (is_array($tool) && isset($tool['name']) && is_array($tool['shopper'] ?? null)) {
                $tools[] = array_intersect_key($tool, array_flip(['name', 'description', 'inputSchema', 'mutates', 'shopper']));
            }
        }
        $encoded = json_encode($tools);
        if (is_string($encoded)) {
            @file_put_contents($path, $encoded, LOCK_EX);
        }
    }

    public static function isListed(): bool
    {
        return is_file(self::cachePath());
    }

    /** @return array<string, array<string, mixed>> */
    private function tools(): array
    {
        if ($this->tools !== null) {
            return $this->tools;
        }
        $path = self::cachePath();
        $listed = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($listed) || filemtime($path) < time() - self::REFRESH_SECONDS) {
            $this->refreshAfterResponse();
        }
        $this->tools = [];
        foreach (is_array($listed) ? $listed : [] as $tool) {
            $name = is_array($tool) ? self::functionName($tool) : '';
            if ($name !== '' && !isset($this->tools[$name])) {
                $this->tools[$name] = $tool;
            }
        }
        return $this->tools;
    }

    /** @return array<string, array<string, mixed>> */
    private function offered(): array
    {
        return array_filter($this->tools(), function (array $tool): bool {
            return ($this->shopper['logged_in'] || !self::needsLogin($tool))
                && ($this->orderChanges || !self::changesOrder($tool));
        });
    }

    /** @param array<string, mixed> $tool */
    private static function functionName(array $tool): string
    {
        // An identity that is not a known login field for one of the tool's own
        // arguments would leave the real argument to the assistant.
        $identity = $tool['shopper']['identity'] ?? [];
        $properties = $tool['inputSchema']['properties'] ?? [];
        if (!is_array($identity) || array_diff_key($identity, is_array($properties) ? $properties : []) !== []) {
            return '';
        }
        foreach ($identity as $field) {
            if (!in_array($field, self::IDENTITY, true)) {
                return '';
            }
        }
        if (self::replacesOrderLookup($tool)) {
            return 'mcp_order_lookup';
        }
        return substr('store_' . preg_replace('/[^A-Za-z0-9_]/', '_', (string) ($tool['name'] ?? '')), 0, 64);
    }

    /**
     * @param array<string, mixed> $tool
     * @return array<string, mixed> argument name => shopper field
     */
    private static function identity(array $tool): array
    {
        return is_array($tool['shopper']['identity'] ?? null) ? $tool['shopper']['identity'] : [];
    }

    /** @param array<string, mixed> $tool */
    private static function needsLogin(array $tool): bool
    {
        return !empty($tool['shopper']['login']) || self::identity($tool) !== [] || self::replacesOrderLookup($tool);
    }

    /** @param array<string, mixed> $tool */
    private static function replacesOrderLookup(array $tool): bool
    {
        return ($tool['shopper']['replaces'] ?? '') === 'mcp_order_lookup';
    }

    /** @param array<string, mixed> $tool */
    private static function changesOrder(array $tool): bool
    {
        return !empty($tool['mutates']) && ($tool['shopper']['changes_order'] ?? true) !== false;
    }

    /**
     * The arguments the assistant sets. It does not see the ones filled in
     * from the login.
     *
     * @param array<string, mixed> $tool
     * @return array<string, mixed>
     */
    private static function assistantArguments(array $tool): array
    {
        $properties = $tool['inputSchema']['properties'] ?? [];
        return array_diff_key(is_array($properties) ? $properties : [], self::identity($tool));
    }

    /** Descriptions name tools as the store does; the assistant knows them by function name. */
    private function withFunctionNames(string $text): string
    {
        $names = [];
        foreach ($this->tools() as $name => $tool) {
            $names[(string) $tool['name']] = $name;
        }
        return $names === [] ? $text : strtr($text, $names);
    }

    /**
     * JSON decoding turns {} into an empty list, which AI providers reject.
     *
     * @param array<string|int, mixed> $schema
     * @return array<string|int, mixed>
     */
    private static function emptyPropertiesAsObjects(array $schema): array
    {
        foreach ($schema as $key => $value) {
            if (is_array($value)) {
                $schema[$key] = $key === 'properties' && $value === []
                    ? new \stdClass()
                    : self::emptyPropertiesAsObjects($value);
            }
        }
        return $schema;
    }

    private static function cachePath(): string
    {
        return dirname(ChatAgent::sessionsDirectory()) . '/seekmodo_ai_chatbot/mcp-store-tools.json';
    }
}
