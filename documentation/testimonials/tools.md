# Real Testimonials Free tools

This is the source-checked reference for the Free MCP module on `feat/mcp-module`. It serves **20 tools** and one separate MCP prompt. All names are fully namespaced with `real-testimonials/`.

Tool availability depends on the active toolset. The schemas below describe the tool inputs; omitted optional fields use the product’s defaults.

## Core / Read-Only

Core is always enabled and never writes testimonial content.

| Name | Inputs | Output |
|---|---|---|
| `real-testimonials/get-context` | No required fields. | Site/user context, edition/version, entity counts, and callable tool names. |
| `real-testimonials/list-testimonials` | `page`, `per_page` (maximum 100), `status`, `rating` (1–5), `search`, `orderby` (`date`, `modified`, `title`, `id`), `order` (`asc`/`desc`). | Paginated testimonial records with IDs, titles/content metadata, reviewer details, rating, status, and pagination information. |
| `real-testimonials/get-testimonial` | Required `id`. | One complete testimonial record, or a not-found/permission error. |
| `real-testimonials/list-testimonial-views` | `page`, `per_page` (maximum 100), and `search`. | Paginated saved view/layout summaries. |
| `real-testimonials/get-testimonial-view` | Required `id`. | One saved view’s layout and configuration. |
| `real-testimonials/find-testimonial-blocks` | `page`, `per_page` (maximum 100), optional `block`, and optional `view_id`. | Matching posts/pages and embedded testimonial block or shortcode information, with truncation protection. |
| `real-testimonials/get-settings` | No required fields. | Active feature blocks, builder integrations, and safe license-status information. |
| `real-testimonials/list-testimonial-forms` | `page`, `per_page` (maximum 100), and `search`. | Paginated classic submission-form summaries including ID, title, status, shortcode, and dates. |
| `real-testimonials/get-testimonial-form` | Required `id`. | One form’s fields, new-submission status, allowed settings, and names of withheld settings. |
| `real-testimonials/find-media` | Optional `search`, `ids`, `type` (`image`/`video`), `page`, and `per_page`. | Matching media-library records or IDs suitable for use by other tools. |

## Management Operations

Management is off by default and requires product access plus the relevant content-management capability.

| Name | Inputs | Output |
|---|---|---|
| `real-testimonials/create-testimonial` | Testimonial content and reviewer fields, rating, status, categories, and supported media/custom fields. | The created testimonial record plus `saved` field names and any `dropped` fields that were not accepted. Draft is the default status. |
| `real-testimonials/update-testimonial` | Required `id`; optional title, content, status, rating, reviewer metadata, categories, media, and supported fields. | The updated testimonial record and the fields changed or dropped. |

## Bulk Import

Bulk Import is off by default because its schema is larger and it can create multiple records.

| Name | Inputs | Output |
|---|---|---|
| `real-testimonials/create-testimonials` | Required `items` array, maximum five; optional default `status`, `dry_run`, `confirmation_token`, and `idempotency_key`. | Per-item results with created IDs or errors, dropped fields, and preview/confirmation status when required. A dry run writes nothing. Publishing more than three items requires confirmation. |

## Permanent Deletion

| Name | Inputs | Output |
|---|---|---|
| `real-testimonials/delete-testimonial` | Required `id`; optional `force`, `confirmation_token`, and `idempotency_key`. | Trash result for normal deletion, or a `confirmation_required` preview followed by a confirmed permanent-delete result when `force` is true. |

Permanent deletion uses the product’s WriteGuard implementation. The confirmation token is bound to the user, arguments, and current testimonial state.

## Block Builder

Block Builder is off by default. The AI client supplies structured settings; the product validates them against the registered block catalog.

| Name | Inputs | Output |
|---|---|---|
| `real-testimonials/get-block-catalog` | No required fields; optional block filtering where supported. | Registered testimonial block names, supported attributes, and design rules. |
| `real-testimonials/validate-block-attributes` | Required block type and attribute object. | Normalized valid attributes plus dropped/invalid attributes and validation messages. |
| `real-testimonials/insert-block` | Block type and attributes; target is a new draft or an existing `post_id`, with position/replace controls where supported. | Inserted block/post result, target ID, and changed content metadata; existing-content edits can require confirmation. |
| `real-testimonials/list-ready-patterns` | Optional block/category or search filters. | Ready-pattern summaries and whether a pattern is available to the Free edition. |
| `real-testimonials/insert-ready-pattern` | Pattern identifier plus target `new_draft` or existing `post_id`, with insertion controls. | Created draft or updated target result, including the inserted pattern and target identifiers. |

## Media Import

Media Import is off by default because it makes controlled outbound HTTPS requests.

| Name | Inputs | Output |
|---|---|---|
| `real-testimonials/import-image` | Required `images` array, maximum five; each item has an HTTPS `url` and optional `alt`/`title`. Optional `dry_run` and `idempotency_key`. | Per-image `would_import`, `imported`, or `reused` status with media ID and safe media metadata. |

The media guard rejects unsafe addresses, private/local destinations, credentials in URLs, invalid image files, and failed or unverified downloads.

## Prompt

`real-testimonials/build-testimonial-block` is an MCP prompt, not one of the 20 tools. It accepts a required natural-language `request` and optional `block`, `page_title`, and `post_id`, then returns guided messages for constructing and inserting a testimonial block. It is served only while the Block Builder toolset is active.

## Common error behavior

Invalid input, missing records, insufficient capability, disabled toolsets, stale confirmation tokens, and unsafe media requests return structured errors. Unexpected exceptions are replaced on the wire by a generic failure and an error ID; the detailed exception remains server-side.
