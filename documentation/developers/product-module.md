# Product module adoption

The product-module template is the reference implementation for adding MCP support to a ShapedPlugin product. It provides the lifecycle, permission gate, isolated MCP endpoint, Kit registration, tool registration, optional Builder and Media features, audit reporting, pagination, URL validation, secret masking, token budgeting, and destructive-write confirmation.

## What the template contains

| Area | Responsibility |
| --- | --- |
| `Module.php` | Lifecycle bootstrapping, WordPress version check, and lazy registration. |
| `Permission_Gate.php` | Transport authentication, capability checks, kill switch, and active toolsets. |
| `Abilities_Registrar.php` | Tool definitions, execution guards, output buffering, exception handling, and audit wrapping. |
| `Server.php` | The isolated `/wp-json/{slug}/mcp` product endpoint. |
| `Kit_Registration.php` | Product registration with Shaped Kit. |
| `Rest_Controller.php` | Product settings, toolset switches, and Build with AI helper routes. |
| `Support/` | Shared audit, pagination, URL, secret, token-budget, and write-guard helpers. |
| `Builder/` | Optional block catalog, validation, insertion, and ready-pattern tools. |
| `Media/` | Optional guarded media search and image-import tools. |

## Adoption sequence

When copying the template into a product module, replace the placeholders in this order:

1. PHP namespace.
2. Product slug in kebab case. This is also the MCP endpoint identifier.
3. Product prefix for options, hooks, transients, and write-guard keys.
4. Product text domain.
5. Product settings REST namespace.
6. Product metadata: name, edition, version, and entry post type.
7. The admin path for the product’s MCP settings tab.

The Builder and Media folders are optional. If they are omitted, the registrar serves the product’s own tools only.

## Free and Pro editions

Free and Pro editions share one product slug, MCP endpoint, kill switch, and Kit product card. When both are active, one edition owns the module and the other yields, so the site has one endpoint rather than duplicate servers.

Pro tools join through the product’s module hooks:

- `{prefix}/mcp_loaded` registers tools through `Abilities_Registrar::register()`.
- `{prefix}/mcp_ability_names` adds the tool names exposed by the product.
- `{prefix}/mcp_toolset_map` assigns every added tool to its safety/toolset category.

Every Pro tool needs a toolset-map entry. An unmapped tool falls into the always-on `core` set, which could unintentionally expose a write or deletion tool.

## Toolsets and context size

The default toolsets are `core` and `management`. `destructive`, `builder`, `bulk`, and `media` are opt-in from the product settings tab. A product should put large or higher-risk tools in an opt-in set and keep schemas focused.

Measure the definitions exposed by the default-on sets with the template token-budget helper. Add a test that fails when the chosen ceiling is exceeded, so a later schema change is reviewed instead of silently increasing every client message.

Every tool must have:

- a unique namespaced name;
- an input schema with bounded pagination where applicable;
- an explicit toolset assignment;
- a permission callback;
- read/write annotations that match its behavior;
- a structured success or error result.

Register through `Abilities_Registrar::register()`, not directly through the underlying WordPress ability function. The registrar supplies the category, output and exception guards, and audit wrapper.

## Safety requirements for tools

The template’s shared safeguards are part of the product contract:

- Write and deletion tools use `WriteGuard` preview and single-use confirmation tokens.
- Every completed call reports to `shaped_kit/mcp_tool_called`; only argument names, never values, enter the Kit audit log.
- Stored secrets are masked for read operations and rejected from write input.
- Website, video, social, and image addresses pass strict HTTP(S) validation.
- Pagination is clamped and list totals remain correct beyond the last page.
- The transport permission callback returns only boolean `true` or `false`.
- Exceptions and stray output are contained so they cannot corrupt the MCP response.
- Product data is written through the product’s own storage shape and APIs.

The product must still enforce its own capability and entity-level checks. Kit activity logging is observability, not authorization.

## Settings tab

The product’s “MCP for AI Agents” tab owns its connection instructions and toolset switches. Its settings REST response can expose the signed-in login, application-password availability, connection URLs, and enabled toolsets. It must never return the application-password value as a persistent setting or embed secrets in generated commands.

## Testing

At minimum, test the following:

- module boot and WordPress-version behavior;
- product registration and the one-owner Free/Pro case;
- every tool’s toolset assignment;
- default-on context size;
- permission denial and disabled-module behavior;
- write confirmation, replay, and failed-operation outcomes;
- stored data shape against the product editor;
- audit events for successful and failed calls;
- the product endpoint on the wire through the adapter matrix.

The Kit template tests cover the shared implementation. Product-specific tests should pin the product’s own tools, data shape, edition behavior, and tool-budget ceiling.

## Shared-file workflow

`Support/` and `Media/` files are maintained in the Kit template and synchronized into product repositories. Edit the template, run its tests, then use the sync script with `--diff` before `--write`. Free and Pro copies are synchronized together.

The shared-file drift test must pass on a clean product tree before a product commit. If a shared change alters a caller’s arguments, response, or signature, update all callers in the same change and run the affected product suites.
