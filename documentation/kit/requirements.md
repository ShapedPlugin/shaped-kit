# Requirements

## WordPress and PHP

Shaped Kit requires:

- WordPress 6.9 or newer.
- PHP 7.4 or newer.

The MCP adapter support is tied to WordPress 6.9 because that is where the required core Abilities API became available to the supported adapter line.

## Older WordPress versions

On an older WordPress version, the Kit does not load its bundled MCP adapter. This lets the site continue without enabling the Kit’s MCP functionality on an unsupported core version.

Upgrade WordPress to a supported version before troubleshooting MCP connections.

## Adapter compatibility

The Kit checks for an adapter already supplied by another active component before loading its bundled copy. This prevents duplicate adapter classes and allows the existing compatible adapter to remain the active copy.

When the Kit supplies the adapter, the shared default MCP server remains off. Product connections are enabled separately by the site owner.

## Supported site shapes

The Kit is designed to run in both single-site and multisite WordPress installations. Network activation and per-site behavior should be verified against the site’s own administrator and product configuration before enabling connections.
