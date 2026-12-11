# Security model

The Kit treats every connection and product switch as an administrative operation. The main safeguards are enforced on the server, not only in the React dashboard.

## Administrator access

The Kit dashboard and its management REST routes require the WordPress `manage_options` capability. The REST routes declare permission callbacks, so a client cannot use the dashboard API merely by discovering its URL.

Product MCP requests then continue through the product module’s own permission gate and input validation.

## Product switches

The Kit does not write a product’s option directly. It asks the product-registered toggle handler to change its state and, when available, reads the product state back to confirm that the requested state was reached.

This keeps product ownership of the setting and prevents the Kit from silently changing another plugin’s database options.

## Application Passwords

The connection drawer creates a credential only for the currently signed-in WordPress user. The plaintext password is returned once, while WordPress stores only its hash. The Kit does not store or log the plaintext value.

If Application Passwords are unavailable for the site or user, the dashboard reports that condition instead of creating a credential.

## OAuth boundaries

OAuth is off unless explicitly enabled. It also requires secure site addresses and a secure request when the site is configured for HTTPS. A `Bearer` token with the Kit’s `skat_` prefix is checked against the exact product endpoint, the user’s current site membership and connection capability, and the granted MCP scope.

## Destructive actions

Destructive product tools use a two-call confirmation flow:

1. The first call returns a preview and a short-lived confirmation token.
2. The second call must repeat the same arguments and include that token.

The token is bound to the WordPress user, canonical arguments, and the target record’s current state. It expires after five minutes and is atomically consumed, so a replay or concurrent second execution is refused. An idempotency key can protect a retry after a timeout where the product supports it.

## Credential handling

Never paste an Application Password or OAuth token into a public issue, screenshot, prompt example, or documentation page. If a credential is exposed, revoke it and create a new one.
