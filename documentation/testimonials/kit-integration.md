# Real Testimonials and Shaped Kit integration

Real Testimonials does not depend on Shaped Kit classes. The product module integrates through documented WordPress hooks and the MCP adapter.

## Product registration

At module registration, Real Testimonials attaches:

```text
shaped_kit/products
shaped_kit/mcp_toggle_handlers
```

The product entry includes:

- slug: `real-testimonials`
- display name and edition
- current MCP enabled state
- current tool count
- product MCP endpoint
- adapter availability/status

The toggle handler exposes `get_enabled` and `set_enabled` callbacks. Shaped Kit calls those callbacks and reads the resulting product state back; it does not update the product’s kill-switch option itself.

## Server registration

When the product module is enabled and the WordPress/adapter prerequisites are present, it creates an MCP server with:

- server slug and route for `real-testimonials`
- the product version and description
- the active ability names
- the active prompt names
- the product transport permission callback

The adapter supplies the HTTP transport. Shaped Kit’s bundled adapter is only the shared adapter provider; the product still owns the server definition and ability callbacks.

## Request authorization

The product transport gate fails closed unless:

1. The product kill switch is on.
2. The caller is authenticated.
3. The caller has the product’s base capability, which defaults to `manage_options`.

Each tool then applies its own permission callback. Management operations additionally require the content-management capability; read operations and write operations are not treated as the same permission class.

## Toolset filtering

The product filters its own namespaced ability list against active toolsets. Core is always included. The product also filters the prompt list separately, so `build-testimonial-block` is not counted as a tool and is served only with Block Builder enabled.

## Audit handoff

Every wrapped tool call emits:

```text
shaped_kit/mcp_tool_called
```

The payload includes the product slug, fully qualified ability name, outcome, error ID when applicable, duration, and argument metadata. The product sends argument keys with null values; Shaped Kit stores only those keys in its audit table.

The product reports `ok`, `error`, `denied`, `confirmation_required`, or `confirmed`. If the Kit is not installed, the product still executes independently; the action simply has no Kit listener.

## Separation boundary

The integration direction is deliberately narrow:

```text
Real Testimonials → WordPress filters/actions → Shaped Kit
Shaped Kit        → registered toggle callbacks → Real Testimonials
AI client         → MCP adapter → Real Testimonials server
```

Neither plugin reaches into the other plugin’s private options or classes. This keeps the product usable without the Kit and lets the Kit manage multiple products through one common contract.
