# REST API

The Kit management API uses the `shaped-kit/v1` namespace. These routes manage the Kit dashboard’s product switches, connection credentials, and activity records. They are not the MCP tool endpoints owned by individual products.

## Authentication and permissions

Every route in this reference uses the Kit’s management permission callback, which requires the current user to have the WordPress `manage_options` capability.

For browser requests from the WordPress dashboard, use the normal authenticated WordPress REST request flow. Do not expose these management routes as a replacement for a product’s MCP endpoint.

## Routes

| Method | Route | Purpose |
| --- | --- | --- |
| `GET` | `/wp-json/shaped-kit/v1/mcp` | Return the Kit overview and registered product states. |
| `POST` | `/wp-json/shaped-kit/v1/mcp/products/{slug}` | Enable or disable one registered product. |
| `POST` | `/wp-json/shaped-kit/v1/mcp/app-password` | Create an application password for the current administrator. |
| `DELETE` | `/wp-json/shaped-kit/v1/mcp/app-password` | Revoke the current administrator’s Kit application password. |
| `GET` | `/wp-json/shaped-kit/v1/mcp/logs` | Read filtered, paginated activity records. |

## Get the Kit overview

`GET /wp-json/shaped-kit/v1/mcp` returns the dashboard overview, including the registered products, their normalized status, enabled state, endpoint URL, and tool count. The product list is built from the public registration filters described in [Developers](/developers/).

## Change a product switch

`POST /wp-json/shaped-kit/v1/mcp/products/{slug}` accepts:

```json
{
  "enabled": true
}
```

The `slug` is restricted to lowercase letters, numbers, underscores, and hyphens. `enabled` must be a boolean. The Kit delegates the change to the product’s registered handler, then verifies the state returned by the product. It does not write the product’s option directly.

## Create or revoke an application password

`POST /wp-json/shaped-kit/v1/mcp/app-password` accepts an optional name up to 100 characters and an optional `replace_previous` boolean. The generated password is returned once and must be copied immediately. The response is marked `no-store`; do not place the value in logs, analytics, screenshots, or source control.

`DELETE /wp-json/shaped-kit/v1/mcp/app-password` revokes the current administrator’s Kit application password.

## Read activity logs

`GET /wp-json/shaped-kit/v1/mcp/logs` supports these query parameters:

| Parameter | Rules |
| --- | --- |
| `page` | Positive integer; defaults to `1`. |
| `per_page` | Positive integer from `1` to `100`; defaults to `20`. |
| `product` | Sanitized product slug filter. |
| `outcome` | Sanitized outcome filter. |
| `user_id` | Positive integer user filter. |

The response is paginated and contains activity metadata rather than tool argument values. Use this route for operational review; use the product MCP endpoint for tool execution.

## Product MCP endpoints

The Kit overview exposes each product’s endpoint URL when the product is registered. A product owns the route behind that URL, its authentication rules, its permission gate, its tool schemas, and its tool output. For example, Real Testimonials documents its own MCP endpoint and tool reference in the [Real Testimonials](/testimonials/) section.
