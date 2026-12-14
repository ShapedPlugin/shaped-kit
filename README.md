# Shaped Kit

**Unified AI & MCP Workspace for ShapedPlugin Products**

[![WordPress](https://img.shields.io/badge/WordPress-6.9%2B-blue.svg)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-purple.svg)](https://php.net/)
[![MCP Adapter](https://img.shields.io/badge/MCP%20Adapter-v0.7.2-green.svg)](https://github.com/WordPress/mcp-adapter)
[![License: GPLv2+](https://img.shields.io/badge/License-GPL%20v2%2B-orange.svg)](LICENSE)

Shaped Kit is the free companion plugin for ShapedPlugin products. It lets AI clients (chat apps, code editors and command-line coding agents) work with ShapedPlugin products on a WordPress site through the Model Context Protocol (MCP).

The Kit bundles the official WordPress MCP Adapter and hosts the **AI & MCP** dashboard in WordPress Admin. From there the site owner switches each product's MCP server on or off, connects AI clients by sign-in (OAuth 2.1) or by Application Password, tries tools, and reads an audit log of every tool call. Each product serves its own tools at its own address. The Kit runs no AI model and has no chat: your AI client does the thinking, and the site answers tool calls.

> **Status:** 1.1.0. The latest release is [1.1.0](https://github.com/ShapedPlugin/shaped-kit/releases/tag/v1.1.0). The Kit updates itself from ShapedPlugin's signed release feed.

---

## Highlights

- **Off by default.** Installing the Kit turns on no MCP server, no endpoint and no sign-in. Each product stays off until the site owner switches it on.
- **Sign in instead of pasting passwords.** OAuth 2.1 with PKCE: the AI client sends you to your own WordPress login, you approve it, and the client never sees a password.
- **Connect any MCP client.** Ready-made setup for 8 AI clients, one-click install links where the client supports them, and a generic setup for any other MCP client.
- **One switch locks everything.** A `wp-config.php` constant or a filter locks all AI access on the site.
- **Confirm before delete.** Destructive tools need a second call with a single-use token, enforced on the server.
- **Audit log, names only.** Every tool call is logged with the names of its arguments, never their values.
- **Opt-in toolsets.** Owners turn tool groups on only when they need them, so the AI client's context stays small.
- **Build with AI.** AI clients build and insert product blocks and ready designs, checked on the server.
- **One address per product.** Every product has its own MCP endpoint, `/wp-json/{slug}/mcp`. Free and Pro editions share it, so upgrading changes nothing in the AI client.

---

## Supported products

| Product | Endpoint | Free | Pro | Toolsets |
|---|---|---|---|---|
| **Real Testimonials** | `/wp-json/real-testimonials/mcp` | 18 tools | 22 tools | Core, Management, Permanent Deletion, Block Builder, Bulk Import, Media Import |
| **WP Carousel** | `/wp-json/wp-carousel/mcp` | 17 tools | 17 tools | Core, Management, Permanent Deletion, Block Builder, Bulk Import, Media Import |
| **Location Weather** | `/wp-json/location-weather/mcp` | 10 tools | 11 tools | None: every tool is on once MCP is on |

- Real Testimonials also serves the `build-testimonial-block` MCP prompt, and WP Carousel the `build-carousel` prompt.
- By default only **Core** and **Management** are on. **Core** cannot be turned off. The other toolsets are turned on in each product's own **MCP for AI Agents** settings tab.
- The MCP modules ship with the product plugins, not with the Kit. The Kit's tool list (`assets/admin/toolsCatalog.js`) describes every tool with sample prompts.

---

## Connect any AI client to WordPress

The connect wizard has a ready-made setup for **8 AI clients**, plus a generic setup for any other MCP client. Pick the client, choose the products, follow the steps, then let the Kit confirm the first tool call.

| Client type | Ready-made setups | How they connect |
|---|---|---|
| Chat apps (web, mobile and desktop) | 3 | Sign-in (OAuth 2.1): paste the site address in the app, approve on your site. No config file, no password |
| Code editors | 2 | Sign-in, with a one-click install link; one of them needs **Allow open registration** turned on. An Application Password setup is offered too |
| Command-line coding agents | 3 | One sign-in with a single command; two by Application Password with a ready-made config |
| Any other MCP client | generic | The endpoint URL and an `Authorization` header, plus a `curl` check |

- **Every product at once:** the wizard sets up one connection per product endpoint you tick.
- **Confirm the first call:** after setup, the Kit gives a test prompt and watches for the first real tool call from that client.
- **Test connection and Try a tool:** the browser checks the connection the way a client would and runs a real tool call.
- **Connection failing?** The Kit traces each sign-in attempt step by step (challenge, discovery, server, token, tool) and shows where it stopped, for example when a host firewall blocks a request.
- **Deep link:** each product's settings tab links straight to the Kit's connect wizard for that product.

---

## Architecture and transport flow

Shaped Kit is a WordPress MCP hub. It manages separate MCP servers for the installed ShapedPlugin products; the Kit itself does not run an AI model.

```mermaid
flowchart LR
    Owner[Site owner] --> Kit[Shaped Kit dashboard]
    Kit --> Switches[Product switches]
    Switches --> RT[Real Testimonials server]
    Switches --> LW[Location Weather server]
    Switches --> WC[WP Carousel server]

    RT --> Adapter[MCP Adapter]
    LW --> Adapter
    WC --> Adapter

    Web[Hosted AI client] -->|HTTP| RT
    Desktop[Desktop AI client] -->|HTTP| LW
    CLI[CLI or coding agent] -->|STDIO via WP-CLI| WC

    Adapter --> Tools[Product tools and prompts]
    Tools --> Checks[Permissions, WriteGuard and audit log]
    Checks --> Data[WordPress product data]
```

### HTTP transport

Each product exposes one HTTP MCP endpoint:

```text
/wp-json/real-testimonials/mcp
/wp-json/location-weather/mcp
/wp-json/wp-carousel/mcp
```

An HTTP client connects to the selected product, authenticates, initializes an MCP session, lists the available tools, and calls those tools through WordPress. The product permission gate and tool-level checks run before the product changes or returns data.

### STDIO transport

The bundled adapter also provides a WP-CLI STDIO bridge. A local MCP client launches a command such as:

```bash
wp mcp-adapter serve --server=real-testimonials --user=1
```

The bridge reads MCP JSON-RPC messages from standard input and writes responses to standard output. This is useful for local desktop clients and coding agents. The server is selected with `--server`; without it, the adapter uses the first registered server.

### Multiple MCP servers

The adapter supports multiple servers at the same time. Shaped Kit uses one server per product, so each product has its own endpoint, tools, permissions and switch. Free and Pro editions of the same product share one endpoint; Pro adds its tools to that endpoint rather than creating a second server.

The adapter's shared default server remains off by default. Installing Shaped Kit therefore does not expose a global, combined server automatically. To connect to several products, an AI client creates one connection per product endpoint.

In short:

| Capability | Shaped Kit behavior |
|---|---|
| HTTP MCP transport | Supported through product REST endpoints |
| STDIO MCP transport | Supported through the WP-CLI adapter bridge |
| Multiple MCP servers | Supported |
| Server organization | One MCP server per product |
| Global combined server | Off by default |
| Product permissions | Checked before transport/tool access |
| Destructive actions | Require server-side confirmation |

The product modules register the HTTP transport in `templates/product-module/Server.php`; the adapter's HTTP route is registered in `libs/mcp-adapter/includes/Transport/HttpTransport.php`; and the STDIO bridge is started by `libs/mcp-adapter/includes/Cli/McpCommand.php`.

---

## Security & control

| Feature | What it does |
|---|---|
| **Off by default** | No MCP server, endpoint or sign-in is on after install. The adapter's shared default server always stays off |
| **OAuth 2.1 sign-in** | The client signs in through your own WordPress login with PKCE (S256). Tokens are bound to one product endpoint on one site. Details below |
| **Application Passwords** | Made through WordPress core, shown once (`Cache-Control: no-store`); WordPress keeps only a hash. **Revoke all** removes every password the Kit made and never touches your own |
| **Hashed tokens** | Access tokens, refresh tokens and codes are stored only as SHA-256 hashes; the raw value is never stored |
| **WordPress capability checks** | Every dashboard route checks a capability and a nonce; the public sign-in routes take only what the OAuth standards allow. Every tool checks the acting user's capability. Who may sign in an AI client is a capability the owner sets (default: administrators) |
| **Site-level lock** | `define( 'SHAPED_MCP_DISABLED', true );` in `wp-config.php` (or the `shaped_mcp/disabled` filter) refuses every MCP request, OAuth and Application Password alike. Nothing is revoked or deleted; turning MCP on is refused until the lock is removed |
| **Per-product switches** | Each product's MCP server is switched on or off on its own; the Kit verifies the change by reading it back |
| **Opt-in toolsets** | Risky tool groups (Permanent Deletion, Bulk Import, Media Import, Block Builder) are off until the owner turns them on. A toolset that is off is removed from the tool list completely |
| **Confirm before delete (WriteGuard)** | A destructive call first returns a preview and a single-use token, valid 5 minutes, bound to the user, the exact arguments and the record's current state |
| **Drafts for new content** | New blocks from the Build with AI tools are saved as drafts; changing a live page needs a confirmation with a preview |
| **Trusted apps only** | The owner can allow every app or only chosen ones. Tightening the list ends the sign-ins of apps no longer allowed |
| **Audit log** | Every tool call, refused ones included: time, user, credential (Application Password name or `OAuth: {app}`), product, tool, outcome, duration and argument **names**. Values are never stored |
| **New-connection email** | When an app signs in for the first time, the user gets an email: "{app} was connected to {site} as you" |
| **Safe image import** | Private network addresses, unchecked redirects, oversized files and non-images are refused; TLS certificates are always checked |
| **Clean responses** | Stray PHP notices or plugin output are removed from MCP responses, so the JSON stays valid |

---

## OAuth 2.1 authorization

The Kit is a full OAuth 2.1 authorization server and resource server for MCP sign-in. It is off by default and is turned on in **Connections**.

- ✅ Authorization code flow with PKCE (S256 only), per OAuth 2.1 and RFC 7636
- ✅ Client ID Metadata Documents, with the document fetched safely (HTTPS only, no redirects, size and time limits, private addresses refused)
- ✅ Dynamic Client Registration (RFC 7591), **off by default** ("Allow open registration (older apps)"), rate limited per address and capped in total
- ✅ Authorization Server Metadata (RFC 8414) and Protected Resource Metadata (RFC 9728), also served under the REST prefix so host firewalls cannot block discovery
- ✅ Resource indicators (RFC 8707): each token works only on the product endpoint it was issued for, bound to the site's own address
- ✅ Refresh token rotation, done atomically in a database transaction, with a short grace for a client's retry
- ✅ Token revocation (RFC 7009)
- ✅ Fixed lifetimes: access token 1 hour, refresh token 30 days of idle time, at most 1 year per sign-in
- ✅ A consent page in WordPress Admin that names the app, its publisher and the product it asks for
- ✅ Connections end automatically when a user is deleted or removed from the site, when their password changes, or when OAuth is turned off
- ✅ **Connections** lists every signed-in app; disconnect one or all
- ✅ Self-checks in the dashboard: HTTPS, whether the `Authorization` header reaches PHP, and whether sign-in discovery answers
- ✅ Needs HTTPS and InnoDB tables; without HTTPS, sign-in pauses and the dashboard says why
- ✅ Locked by the `SHAPED_MCP_DISABLED` constant or the `shaped_mcp/disabled` filter

---

## Features

### 1. Opt-in toolsets

Every tool a server lists is sent to the AI model on every turn, so unused tools cost tokens. Toolsets let the owner keep the read-only tools on and turn the rest on only when needed.

### 2. WriteGuard: confirm before delete

- A destructive call first returns `confirmation_required`, a preview of what will change, and a token.
- The token works once and expires after 5 minutes. It is bound to the user, the exact arguments and the current state of the record.
- Changed arguments, a changed record, another user or a reused token are refused. Two parallel confirmations cannot both run.
- An optional idempotency key makes a retry after a timeout return the first result.

### 3. Build with AI

The AI client builds blocks without opening the block editor:

- `get-block-catalog`: the block's allowed settings and design rules.
- `validate-block-attributes`: checks a set of settings and reports what was dropped.
- `insert-block`: saves the block. A new draft is saved in one call; a change to an existing page needs a WriteGuard confirmation with a preview.
- `list-ready-patterns` and `insert-ready-pattern`: ready-made designs. On a Free edition, Pro designs are listed as "needs Pro" and refused on insert.

The AI only ever sends settings, never HTML. The site builds the block itself and checks every setting against the block's own list.

### 4. MCP prompts

Products can serve MCP prompts (`prompts/list`, `prompts/get`) that guide the AI through a task step by step, such as `build-testimonial-block`. A prompt is listed only while its toolset is on.

### 5. Images for your AI agent

- `find-media` (on with MCP): searches the media library by title, file name or alt text. Read only.
- `import-image` (Media Import toolset, off by default): downloads up to 5 https images into the media library. The same address imported twice reuses the first image.

### 6. Audit log

- One row per tool call in `{$wpdb->prefix}shaped_kit_mcp_log`, with outcome `ok`, `error`, `denied`, `confirmation_required` or `confirmed`.
- Argument values, customer text, API keys and licence keys are never stored.
- Rows older than 90 days are removed daily, with a cap of 100,000 rows.
- Products report to the log through an action, so the log shows what products report. It is not tamper-proof.

### 7. MCP adapter and safe loading

- Bundles the official [`WordPress/mcp-adapter`](https://github.com/WordPress/mcp-adapter), pinned to 0.7.2, as an unmodified copy.
- Steps aside when another plugin already supplies an adapter, so two copies never load.
- WordPress 6.9 or newer is required for MCP. On older versions the Kit skips MCP without errors.
- When a product's Free and Pro editions are both active, only one serves the module.

### 8. Products & Store

**Products & Store** lists ShapedPlugin's free plugins from WordPress.org with their install, activate and update state, and installs and activates them in one click.

- Versions and download addresses come live from WordPress.org; a download is accepted only from WordPress.org's own download host.
- The Kit's own updates come from a signed catalog (Ed25519, checked against pinned keys), and each zip's SHA-256 is checked before it is unpacked.
- The `shaped_kit/store_live` filter turns the Store off for one site.

### 9. Product module template

`templates/product-module/` is the drop-in MCP module every product copies (adoption guide: `templates/product-module/README.md`). Free and Pro run the same code; only their data differs.

Its shared safety files (`Support/`: Audit, Pagination, Secret_Mask, Token_Budget, Url, WriteGuard; and `Media/`) are kept equal in every product:

- `php tools/sync-product-module.php <product>` reports changes, `--diff` shows them and `--write` writes them into the Free and Pro copies together.
- The `SharedFileCopyTest` drift test fails on any difference and names the command that fixes it.

---

## Dashboard

The dashboard is under **ShapedPlugin → AI & MCP**, in five tabs:

1. **Dashboard:** overview strip, one card per product with its endpoint, switch and toolsets, the connect wizard, a Diagnostics summary and the **Products & Store** view.
2. **Connections:** the connect wizard, OAuth sign-in (switch, who may sign in, trusted apps, open registration, signed-in apps, self-checks) and Application Passwords.
3. **Tools:** every tool with sample prompts, and **Try a tool**.
4. **Activity:** the audit log, with filters for product, user and outcome.
5. **Settings:** full Diagnostics: environment type, HTTPS, Application Passwords and whether the `Authorization` header reaches PHP.

Action results show as short messages in the corner; standing problems stay on the page. Other plugins' admin notices are hidden on this page only.

---

## Installation

### Requirements

- WordPress 6.9 or newer.
- PHP 7.4 or newer. The signature check uses the PHP `sodium` extension; without it, the built-in catalog is used.
- For OAuth sign-in: HTTPS and a database that supports InnoDB tables.
- At least one ShapedPlugin product with an MCP module (Real Testimonials, WP Carousel or Location Weather).
- Any MCP client.

### Install a release

1. Download `shaped-kit-<version>.zip` from the [Releases page](https://github.com/ShapedPlugin/shaped-kit/releases).
2. **Do not use "Source code (zip)" or "Code → Download ZIP".** They leave out the built dashboard (`build/` is not in git), so the page would show no dashboard.
3. In WordPress, go to **Plugins → Add New → Upload Plugin**, install the zip and activate it.
4. Open **ShapedPlugin → AI & MCP**, switch a product on and connect your client.

Later versions appear in the normal WordPress update list.

### Run from source

Build the dashboard once after cloning: `npm ci && npm run build`. To make an installable zip from your checkout, run `npm run package` (it builds, zips and verifies the package).

---

## Development

The Kit uses its own isolated toolchains, never global binaries.

```bash
# Install the PHPUnit and PHPCS toolchains (first run)
composer tools:install

# Everything: loader scripts, unit, integration, and integration on a real multisite
composer test

# Single suites
composer test:scripts      # dependency-free loader tests, one PHP process per scenario
composer test:unit         # PHPUnit without WordPress
composer test:integration  # PHPUnit inside real WordPress
composer test:multisite    # the integration suite on a real multisite

# What CI runs (needs tools/install-wp-tests.sh first)
composer test:integration:ci
composer test:multisite:ci

# Product tools on the wire, through every adapter copy found
composer test:adapter
SHAPED_KIT_PRODUCTS=template composer test:adapter   # the template alone, no product plugin needed

# Dashboard
npm run test:js            # Jest
npm run build              # compile the admin bundle

# Code standards (WordPress Coding Standards + PHPCompatibilityWP)
composer lint
composer lint:fix

# Release package
npm run package            # build, zip and verify
npm run package:verify     # check the zip against the allow/denylist

# Shared product files
php tools/sync-product-module.php <product> --diff
```

Some integration tests load the sibling product plugins. They run on a developer machine; CI runs the suite without them.

Releases are automatic: pushing a `vX.Y.Z` tag on `main` runs `.github/workflows/release.yml`, which tests, builds, signs and publishes the release.

---

## Privacy

- **No telemetry.** The Kit sends no usage data anywhere.
- **MCP stays on your site.** Tool calls go between your WordPress site and your own AI client.
- **Outbound requests:** the signed release catalog and the Kit's own update check, the WordPress.org version list for the Store, and, during sign-in, the client's own metadata document. No site data is added; WordPress adds its usual User-Agent, which includes the site address.
- **Credentials:** Application Passwords and OAuth tokens are stored only as hashes. The dashboard keeps a new Application Password in your browser for up to 8 hours, never on the server, and removes it on expiry, on **Clear** and when you revoke.
- **Audit log:** argument names only, never values.
- **Uninstall** removes the Kit's tables, options and scheduled events on every site.

---

## License

Shaped Kit is licensed under **GPLv2 or later**; see [`LICENSE`](LICENSE).
The bundled WordPress MCP Adapter is copyright its contributors, under **GPL-2.0-or-later**.
