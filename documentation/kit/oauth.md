# OAuth

OAuth is an optional connection method for AI clients that support browser sign-in. It is off until a site administrator enables it in the Kit settings.

## Security requirements

OAuth is considered enabled only when the switch is on, the stored site addresses are secure, and the request itself is secure. Turning OAuth off or making the site insecure stops new OAuth answers and invalidates the existing grants.

## Discovery

Before a client has a credential, it can read the public discovery documents needed to begin a connection:

- Protected Resource Metadata for the product MCP endpoint, following RFC 9728.
- Authorization Server Metadata, following RFC 8414.
- OpenID configuration and the JSON Web Key Set where those discovery paths are requested.

The metadata advertises authorization-code and refresh-token grants, PKCE with `S256`, public-client authentication, and the MCP scopes supported by the Kit. Dynamic Client Registration is advertised only when open registration is enabled.

## Authorization and consent

The authorization-code flow sends the signed-in WordPress user to the Kit consent page. The user makes an explicit Allow or Deny decision; the Kit does not silently approve a previously accepted client.

The authorization code is short-lived and bound to the client, redirect URI, PKCE challenge, requested resource, scope, user, and grant. The token endpoint requires the matching verifier and refuses reused or mismatched codes.

## Tokens

The token endpoint supports:

- `authorization_code` for the first exchange.
- `refresh_token` for a later rotation.

Access tokens are valid for one hour. Refresh tokens are valid for up to 30 days at a time, but neither token can outlive the connection’s one-year absolute limit. Refresh rotates the old refresh token. Reusing a used refresh token is treated as a security event and can revoke the grant.

The raw token is returned only in the token response. The database stores a hash rather than a usable token value.

## Resource binding

An OAuth Bearer token is accepted only on the exact enabled product MCP endpoint for which it was issued. The user must still exist, belong to the site (or be a network administrator), retain the configured connection capability, and hold the MCP scope.

## Revocation

Clients can use the revocation endpoint. Site administrators can disconnect connections from the dashboard. Disabling OAuth, deleting a connected user, or removing the user from the site revokes the related grants.

For connection troubleshooting, return to [Connecting AI apps](/kit/connections). For transport failures, see [Troubleshooting](/kit/troubleshooting).
