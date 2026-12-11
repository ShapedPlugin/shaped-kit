# Troubleshooting

Use the dashboard’s **Diagnostics** tab first. It checks the environment type, whether the request is using SSL, and whether WordPress Application Passwords are available.

## The dashboard does not appear

Confirm that:

- Shaped Kit is activated.
- The signed-in user has the `manage_options` capability.
- The release includes the compiled `build/admin/` files.

Source-code archives do not include the compiled dashboard. Install the release ZIP or run `npm ci` followed by `npm run build` in a source checkout.

## The client receives 401 and the credential looks correct

The web server may be removing the `Authorization` header before PHP receives it. The Kit tries to recover the header on MCP routes and adds a host configuration hint to relevant 401 responses.

Check the server configuration for the environment:

- Apache commonly needs the authorization header passed through to PHP.
- Nginx commonly needs `HTTP_AUTHORIZATION` passed through FastCGI.

After changing the host configuration, run **Test connection** again and inspect the response without publishing the credential.

## Application Passwords are unavailable

The dashboard reports whether Application Passwords are unavailable because WordPress does not support them, the site has disabled them, or the current user is not allowed to use them. Check HTTPS and the user’s WordPress profile settings before retrying.

## OAuth discovery or sign-in fails

Check that OAuth is enabled, both stored site addresses are correct and secure, and the client is reaching the same canonical host that WordPress advertises. A plain HTTP request to an HTTPS site is intentionally refused for OAuth.

If OAuth was disabled or the user’s capability changed, reconnect the client. Existing grants may have been revoked as part of that state change.

## CORS or browser requests fail

The Kit adds the required authorization-related CORS headers only for MCP routes. A reverse proxy or security layer that strips or replaces those headers can still prevent a browser client from completing a request. Inspect the response headers and keep the endpoint restricted to the intended client origins.

## A tool is missing

Check the product’s MCP switch and its own **MCP for AI Agents** settings. Product toolsets can be opt-in; a disabled toolset is removed from the server’s tool list rather than merely hidden in the dashboard.

## A connection works but a destructive action stops

That is expected when the tool requires confirmation. Repeat the same tool call with the returned confirmation token before it expires. If the record changed, the arguments changed, or another request consumed the token, make a fresh preview call.
