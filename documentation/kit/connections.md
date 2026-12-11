# Connecting AI apps

The Kit supports two connection paths:

- **Application Passwords**: a simple WordPress credential generated for the signed-in administrator.
- **OAuth**: an optional sign-in flow for clients that support the Kit’s OAuth connection experience.

In both cases, the client sends requests to the enabled product’s MCP endpoint. The product owns its tools; the Kit provides the shared connection and administration surface.

## Application Password connection

1. Open **ShapedPlugin → AI & MCP**.
2. Open the product’s **Connect a client** drawer.
3. Create an Application Password for the current WordPress user.
4. Copy the generated password and the client-specific configuration snippet.
5. Add the snippet to the AI client.
6. Use **Test connection** and then **Try a tool** in the dashboard.

The password is shown once. WordPress stores a hash rather than the plaintext credential, and the Kit does not put the plaintext password in logs or error messages. Treat the one-time value like any other credential.

The dashboard can revoke the Application Passwords created by the Kit. Passwords created manually in the WordPress profile are not part of that Kit-managed group.

## Client configuration

The connection drawer provides snippets for supported clients and a generic HTTP configuration. Use the product endpoint shown in the product card; each product has its own MCP address.

If the client cannot authenticate, open Diagnostics and check HTTPS, Application Password availability, and whether the `Authorization` header reaches PHP. See [Troubleshooting](/kit/troubleshooting) for transport problems.

## OAuth connection

OAuth is controlled by a separate Kit switch and is off until enabled. When it is enabled, the site must satisfy the Kit’s secure-site and secure-request checks. The access token is accepted only for the exact enabled product MCP route for which it was issued.

The detailed discovery documents, authorization flow, token lifecycle, and revocation behavior are covered in [OAuth](/kit/oauth).
