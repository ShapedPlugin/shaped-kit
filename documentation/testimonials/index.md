# Real Testimonials MCP

This section documents the MCP surface of the Real Testimonials Free product. The product supplies its own tools and registers itself with Shaped Kit through the shared product-module contract.

## Current Free edition surface

The checked-out Free MCP module provides:

- **20 tools**.
- **1 MCP prompt:** `real-testimonials/build-testimonial-block`.
- Product slug: `real-testimonials`.
- Product endpoint: `/wp-json/real-testimonials/mcp`.

Tool names, schemas, callbacks, permission checks, and output shapes are defined in the product module. The Kit dashboard reports the product’s current tool count from that module rather than maintaining a second runtime count.

## Toolsets

| Toolset | Default | Purpose |
|---|---:|---|
| Core / Read-Only | On | Context, testimonials, views, blocks, settings, forms, and media lookup. |
| Management Operations | Off | Create and update testimonials. |
| Permanent Deletion | Off | Delete testimonials with server-side confirmation. |
| Block Builder | Off | Inspect block rules, validate attributes, insert blocks, and use ready patterns. |
| Bulk Import | Off | Create multiple testimonials or use the expanded reviewer fields. |
| Media Import | Off | Download permitted HTTPS images into the media library. |

Core is always included. A disabled toolset is removed from the MCP tool list, so the AI client does not receive its schemas until the owner enables that toolset in the product’s **MCP for AI Agents** settings.

## Tool reference

The [tool reference](/testimonials/tools) lists every Free tool with its exact namespaced name, inputs, output shape, safety classification, toolset, and examples.

## Product settings

The product’s own MCP settings control its kill switch and active toolsets. The Kit dashboard can display and switch the product through the registered handler, but it does not write the product’s options directly.

## Free and Pro

Free and Pro use the same product slug and endpoint shape. The active edition determines which abilities are registered and available. This section documents Free only; Pro-only additions are not presented as Free tools.
