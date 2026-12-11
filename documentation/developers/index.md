# Developers

Shaped Kit is the coordination layer for product MCP modules. A product registers its name, slug, status, endpoint, tool count, and enable/disable handler; the Kit presents that information in the dashboard and delegates state changes back to the product.

## Extension model

The integration is deliberately one-way:

1. A product publishes its registration through the `shaped_kit/products` filter.
2. The product publishes its enable/disable callback through `shaped_kit/mcp_toggle_handlers`.
3. The Kit normalizes the registration and removes invalid or duplicate slugs.
4. When an administrator changes a switch, the Kit calls the product callback and reads the state back.
5. The product owns its MCP server, tools, settings, data access, and product options.

The Kit does not write product options and does not call product classes directly. This keeps the Kit usable with products that are installed, updated, or removed independently.

## Public integration points

| Hook | Type | Purpose |
| --- | --- | --- |
| `shaped_kit/products` | Filter | Register a product’s display data and current MCP state. |
| `shaped_kit/mcp_toggle_handlers` | Filter | Register the callback that changes a product’s MCP state. |
| `shaped_kit/mcp_tool_called` | Action | Notify the Kit that a product tool completed so it can write an activity record. |
| `shaped_kit/allow_default_mcp_server` | Filter | Control whether the adapter’s shared default server may be enabled. |
| `shaped_kit/store_live` | Filter | Enable or disable the product store integration for a site. |
| `shaped_kit/oauth_connect_capability` | Filter | Customize the capability required for OAuth connection management. |
| `shaped_kit/oauth_status` | Filter | Add or adjust OAuth status information shown by the Kit. |

Use the product-module template for the registration shape, settings tab, tool registration, write protection, media handling, and audit event. See [Product module adoption](/developers/product-module).

## Product registration shape

The Kit normalizes the following product fields:

| Field | Meaning |
| --- | --- |
| `name` | Human-readable product name. |
| `slug` | Lowercase product identifier. Invalid or duplicate slugs are discarded. |
| `enabled` | Whether the product’s MCP surface is currently enabled. |
| `toggleable` | Whether the dashboard may change the state. |
| `status` | Product availability/status text. |
| `edition` | Edition label, such as Free or Pro. |
| `tools_count` | Number of exposed tools. |
| `endpoint_url` | Product MCP endpoint displayed to administrators. |
| `adapter_version` | Adapter version associated with the product surface. |

The toggle callback receives the requested boolean state. It must change state using the product’s own settings and return a value that lets the Kit verify the resulting state. Returning a WordPress error stops the operation and exposes the error to the REST client.

## Tool completion and activity records

Products emit `shaped_kit/mcp_tool_called` after a tool completes. The Kit listens to that action and records the product, tool, outcome, user, and argument names. Argument values are not part of the activity record.

For destructive operations, the product’s write guard must complete its preview-and-confirmation flow before the completion event is emitted. The Kit’s audit listener is not a replacement for product-level authorization or confirmation.

## Compatibility expectations

Product modules should:

- keep MCP disabled until the site administrator enables it;
- enforce product permissions before reading or changing product data;
- validate and sanitize all tool arguments;
- use the product’s own storage APIs rather than writing Kit options;
- emit the completion action only after the operation’s final outcome is known;
- return structured success or error data suitable for an MCP client.

The Kit’s REST management routes require `manage_options`. Product MCP routes use the product module’s permission gate and are separate from the Kit management API.
