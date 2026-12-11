# Examples

These examples show the shape of a conversation between an AI client and the Real Testimonials MCP server. Values are illustrative; the available fields and safety behavior come from the product tool schemas.

## Read a testimonial

User request:

> Find the latest published testimonials with a rating of five.

The client can call:

```json
{
  "name": "real-testimonials/list-testimonials",
  "arguments": {
    "page": 1,
    "per_page": 10,
    "status": "publish",
    "rating": 5,
    "orderby": "date",
    "order": "desc"
  }
}
```

Illustrative result:

```json
{
  "items": [
    {
      "id": 123,
      "title": "A helpful experience",
      "rating": 5,
      "status": "publish",
      "reviewer": {
        "name": "Example Customer"
      }
    }
  ],
  "pagination": {
    "page": 1,
    "per_page": 10,
    "total": 1
  }
}
```

The actual response can include additional testimonial metadata. The client should use the returned pagination information rather than assuming that the first page contains every record.

## Create a draft testimonial

User request:

> Create a draft testimonial from this customer feedback and give it a five-star rating.

The client can call:

```json
{
  "name": "real-testimonials/create-testimonial",
  "arguments": {
    "title": "Example Customer",
    "content": "The support team was fast and helpful.",
    "rating": 5,
    "status": "draft"
  }
}
```

Illustrative result:

```json
{
  "id": 124,
  "status": "draft",
  "saved": ["title", "content", "rating", "status"],
  "dropped": []
}
```

The product returns the saved record and reports accepted or dropped fields. A draft is the default status, so an AI client should not publish content unless the user explicitly asks it to.

## Preview permanent deletion

User request:

> Permanently delete testimonial 124.

The first call includes the requested ID and force flag:

```json
{
  "name": "real-testimonials/delete-testimonial",
  "arguments": {
    "id": 124,
    "force": true
  }
}
```

Illustrative first result:

```json
{
  "code": "confirmation_required",
  "preview": {
    "id": 124,
    "action": "permanent_delete"
  },
  "confirmation_token": "single-use-token-returned-by-server"
}
```

The client must show the preview and obtain confirmation before sending the token. It then repeats the same canonical arguments with the token:

```json
{
  "name": "real-testimonials/delete-testimonial",
  "arguments": {
    "id": 124,
    "force": true,
    "confirmation_token": "single-use-token-returned-by-server"
  }
}
```

If the testimonial changed, the token expired, the arguments differ, or another request already consumed the token, the delete is refused and a fresh preview is required.

## Build and insert a testimonial block

Builder is an opt-in toolset. A safe sequence is:

1. Call `real-testimonials/get-block-catalog` to discover supported blocks and design rules.
2. Call `real-testimonials/validate-block-attributes` with the selected block and attributes.
3. Call `real-testimonials/insert-block` against a new draft or an explicitly selected post.

Example validation call:

```json
{
  "name": "real-testimonials/validate-block-attributes",
  "arguments": {
    "block": "testimonial-grid",
    "attributes": {
      "columns": 3
    }
  }
}
```

The validation result contains normalized accepted attributes, dropped or invalid attributes, and validation messages. Existing-content insertion can require the same confirmation flow used by other mutating operations.

## Import an image safely

Media Import is also opt-in. The client first finds or selects a remote image, then calls `real-testimonials/import-image` with HTTPS URLs. The product validates the address, destination, response, image bytes, and size before importing.

```json
{
  "name": "real-testimonials/import-image",
  "arguments": {
    "images": [
      {
        "url": "https://example.com/customer-story.jpg",
        "alt": "Customer story"
      }
    ],
    "dry_run": true
  }
}
```

A dry run returns whether the image would be imported without changing the media library. A real import reports `imported` or `reused` status and a media ID for each accepted image.
