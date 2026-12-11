# Installation

## Requirements

- WordPress 6.9 or newer.
- PHP 7.4 or newer.
- At least one supported ShapedPlugin product with an MCP module.
- An MCP client to connect after setup.

See the full [compatibility guide](/kit/requirements) for the WordPress version floor and adapter behavior.

## Install a release

1. Download the `shaped-kit-<version>.zip` release package.
2. Do not use WordPress’s source-code archive or the repository’s **Code → Download ZIP** archive. Those archives do not include the compiled dashboard files.
3. In WordPress, open **Plugins → Add New → Upload Plugin**.
4. Upload and install the release ZIP, then activate Shaped Kit.
5. Open **ShapedPlugin → AI & MCP**.
6. Switch on the product you want to expose, then connect an AI client.

## Installing from source

From the plugin directory, install the project dependencies and build the dashboard:

```sh
npm ci
npm run build
```

For an installable package from a source checkout, use:

```sh
npm run package
```

The package command builds, creates the plugin ZIP, and verifies its contents.

## If the dashboard is missing

The admin page can still load when the compiled dashboard is absent, but it displays an error explaining that the built files are missing. Install the release package or build the dashboard before troubleshooting the Kit’s runtime behavior.

## After activation

Installation does not enable a product MCP server automatically. Open the Kit dashboard, choose the product, and enable it deliberately before configuring the client connection.
