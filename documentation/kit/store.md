# Products & Store

The Products & Store area lists supported free products and their installation state. It is separate from MCP tool execution: the Store installs or activates plugins, while each product owns its MCP endpoint and tools.

## Availability

The Store is enabled by default when its signed release feed is available. A site can disable it with the `shaped_kit/store_live` filter. When disabled, Store routes return a service-unavailable response after the normal permission checks.

## Catalog safety

The Kit retrieves a catalog and detached signature over HTTPS. It accepts a remote catalog only after signature verification, trusted-host validation, and monotonic serial checks. A verified catalog is cached for 12 hours.

If the remote feed is unavailable or invalid, the Kit falls back to its bundled catalog. Failed remote attempts are throttled, so a temporary feed problem does not cause repeated requests on every dashboard load.

## Store actions

The Store provides these management actions:

- view the normalized catalog and local installation state;
- install a free product from its approved package source;
- activate an already installed product;
- install a signed free-product beta when the catalog permits it.

Paid editions are not installed, licensed, or read by the Kit Store. Product licensing remains owned by the product’s Pro edition.

## Permissions and safeguards

Reading the catalog requires `manage_options`. Installation requires the site’s plugin-install capability and file modifications to be allowed. Activation requires `activate_plugins`. Multisite installation checks are performed at the network-admin level.

Package installation verifies the package hash before unpacking and restricts package hosts to the approved allowlist. The installer also prevents unsafe package paths and validates the product state after the operation.

## REST routes

Store routes use the `shaped-kit/v1` namespace:

| Method | Route | Required capability | Purpose |
| --- | --- | --- | --- |
| `GET` | `/wp-json/shaped-kit/v1/store/catalog` | `manage_options` | Read the catalog and local product status. |
| `POST` | `/wp-json/shaped-kit/v1/store/install` | Install capability | Install a free product. |
| `POST` | `/wp-json/shaped-kit/v1/store/activate` | `activate_plugins` | Activate an installed product. |
| `POST` | `/wp-json/shaped-kit/v1/store/install-beta` | Install capability | Install an approved signed beta. |

Installation and activation requests accept a sanitized product `slug`. Installation requests also accept an `activate` boolean, which defaults to true.

## Relationship to MCP

Installing a product does not enable its MCP tools automatically. After installation, the site owner must open the product’s MCP settings and explicitly enable the product. The Kit then discovers the product through its registration filters and displays its endpoint and tools in the dashboard.
