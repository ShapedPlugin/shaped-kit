# Dashboard

The dashboard is available in WordPress Admin at **ShapedPlugin → AI & MCP**. Access is restricted to users who have the `manage_options` capability.

The page is a React application mounted inside the `#shaped-kit-dashboard` container. The PHP page provides the mount point and loads the compiled dashboard assets for the authorized admin page.

## AI & MCP

The main tab provides the shared MCP overview and product cards. From here you can:

- See the active adapter and connected product information.
- Switch a product’s MCP availability on or off.
- View the product’s tools and sample prompts.
- Open the client connection drawer.
- Test a connection and try a tool.

Product tools remain owned by the product module. The Kit dashboard is the shared administration surface around those tools.

## Products & Store

When the Store feature is available, this tab shows product installation and update information. Store behavior is documented separately from MCP tool execution.

## Diagnostics

The Diagnostics tab checks connection prerequisites such as the environment type, HTTPS, application-password support, and whether the authorization header reaches PHP.

## Activity Log

The Activity Log tab displays recorded MCP tool-call activity. It supports filtering by product, user, and outcome. See [Activity Log](/kit/activity-log) for the retention and privacy details.

## Dashboard access and missing assets

Users without `manage_options` do not receive the dashboard page or its REST-backed admin data. If the compiled dashboard asset file is absent, the page shows an installation/build notice instead of loading a script that cannot exist.
