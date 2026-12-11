# Tool-call lifecycle

The Real Testimonials Free module and Shaped Kit remain separate plugins. They communicate through the WordPress MCP adapter, product-registration filters, and the audit action.

## Request sequence

1. The AI client sends an MCP request to `/wp-json/real-testimonials/mcp`.
2. The adapter dispatches the product server created by the Real Testimonials module.
3. The product transport gate checks that MCP is enabled, the caller is authenticated, and the caller has the product’s base capability.
4. The adapter exposes only the abilities returned by the product’s active toolset filter. Core stays available; disabled toolsets are omitted.
5. The selected ability’s own permission callback runs. Read tools require product access; create, update, and delete operations also require the relevant content-management capability.
6. The product wrapper executes the callback inside an output buffer. Stray output is discarded so it cannot corrupt the MCP response.
7. A normal result, a handled error, a denial, or a confirmation result is reported to `shaped_kit/mcp_tool_called`.
8. Shaped Kit listens to that action and writes the safe audit row. It stores argument names, not argument values.

## Confirmation lifecycle

Mutating and destructive operations can require a second call:

1. The first call returns `confirmation_required`, a preview, and a single-use confirmation token.
2. The client repeats the same arguments with the token.
3. The product checks the user, canonical arguments, and current record state before consuming the token atomically.
4. If the record changed, the token expired, the arguments differ, or another request used the token, the operation is refused and the client must request a fresh preview.

The delete tool uses this flow for permanent deletion. Bulk publishing can also require confirmation when its configured threshold is exceeded.

## How the product talks to the Kit

At module load, Real Testimonials adds:

- `shaped_kit/products` — product name, edition, slug, endpoint, current state, and tool count.
- `shaped_kit/mcp_toggle_handlers` — callbacks for reading and changing the product switch.

During tool execution, the product emits `shaped_kit/mcp_tool_called` with the product slug, tool name, outcome, error identifier, duration, and argument-key metadata. The product does not call Kit classes directly, and the Kit does not call product classes directly.

## Failure handling

If a tool throws, the wrapper returns a generic failure with an error ID while recording the server-side error. If audit insertion fails, the logging failure is contained and does not replace the tool response.
