# Custom MCP tools for Seekmodo AI Chatbot

Seekmodo AI Chatbot talks to the store through **Numinix MCP**. Seekmodo itself is the catalog brain (HMAC / connector search).

You can give the chatbot new abilities, such as warranty checks or booking a fitting, by registering a tool with Numinix MCP. The chatbot finds the tool by itself. You never edit the chatbot. This needs Numinix MCP 1.0.18 and Seekmodo AI Chatbot 1.1.13.

## A working example

This tool tells a logged-in shopper how many reward points they have. It is two files in a Zen Cart plugin of your own. Without a plugin, put the same files in the store's `includes/classes/`.

`zc_plugins/RewardPoints/v1.0.0/catalog/includes/classes/observers/auto.reward_points.php`

```php
<?php
class zcObserverRewardPoints extends base
{
    public function __construct()
    {
        $this->attach($this, ['NOTIFY_NUMINIX_MCP_REGISTER_TOOLS']);
    }

    public function update(&$class, $eventID, $registry)
    {
        require_once dirname(__DIR__) . '/RewardPointsTool.php';
        $registry->register(new RewardPointsTool());
    }
}
```

`zc_plugins/RewardPoints/v1.0.0/catalog/includes/classes/RewardPointsTool.php`

```php
<?php
use Numinix\Mcp\AbstractTool;
use Numinix\Mcp\ShopperTool;
use Numinix\Mcp\ToolContext;

class RewardPointsTool extends AbstractTool implements ShopperTool
{
    public function name(): string
    {
        return 'rewards.balance';
    }

    public function description(): string
    {
        return "Get the shopper's reward points balance.";
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema(['customers_id' => ['type' => 'integer']], ['customers_id']);
    }

    public function shopperOptions(): array
    {
        return [
            'identity' => ['customers_id' => 'customers_id'],
            'instructions' => 'Use this when the shopper asks about points or rewards. 100 points are worth 1.00.',
        ];
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        global $db;
        $row = $db->Execute(
            'SELECT points FROM reward_points WHERE customers_id = ' . (int) $args['customers_id'] . ' LIMIT 1'
        );
        return ['ok' => true, 'points' => $row->EOF ? 0 : (int) $row->fields['points']];
    }
}
```

The chatbot reads the store's list again every five minutes, after it has answered a shopper, so a new tool appears within a chat message or two. To see it at once, delete `cache/seekmodo_ai_chatbot/mcp-store-tools.json` and open the chat.

## What `shopperOptions()` can say

Every key is optional. Return `[]` for a tool that any visitor may use.

| Key | Meaning |
|-----|---------|
| `login` | `true`: only for a shopper who is logged in to an account. Guest checkout does not count. |
| `identity` | Arguments the chatbot fills in from the login, as argument name => `email`, `customers_id`, `first_name` or `last_name`. The assistant never sees or sets them. A tool with `identity` always needs a login. The chatbot leaves the tool out when an argument here is not in its `inputSchema()`. |
| `changes_order` | `false` on a tool that changes something other than an order. Any other tool that changes something is offered only while the chatbot's order changes setting is on. |
| `replaces` | `mcp_order_lookup`: answer order questions with this tool instead of the chatbot's own order lookup. It always needs a login. |
| `instructions` | When and how the assistant should use the tool. Name other tools by their MCP names. |

## Rules that keep shoppers' data safe

- Take the shopper's identity from an `identity` argument, never from an ordinary argument, which the assistant could fill with anything a visitor typed.
- Check ownership in the tool by `customers_id`. Several records can share an email address.
- A tool without `ShopperTool` is never offered to a shopper.
- A tool that changes something must return `'chatbot'` from `requiredScope()`, and your observer must also call `\Numinix\Mcp\Security\ScopePolicy::allowChatbotMutation('your.tool')`.
- Return only what the shopper may read. The assistant can repeat everything in the answer, including error details.

## Errors

Return `['ok' => false, 'error' => 'short_code', 'message' => 'What to tell the shopper.']`. The assistant receives it as it is.

## Upsell

Numinix can implement custom MCP tool packs (order personalisation, CRM, ERP, etc.) as a paid services engagement on top of Seekmodo AI Chatbot.
