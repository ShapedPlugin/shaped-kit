# FAQ and uninstall

## Does installing Shaped Kit enable MCP automatically?

No. The shared default server and product connections remain off until the site owner enables a product.

## Does the Kit own product settings?

No. The Kit asks each product’s registered toggle handler to change its MCP state. Product options remain owned by the product.

## Where are credentials stored?

WordPress stores only a hash of an Application Password. OAuth token values are also stored as hashes. The plaintext values are returned only when the credential is created or issued and should be copied directly into the intended client.

## What happens when OAuth is switched off?

The Kit revokes the live OAuth grants. Switching OAuth on again does not restore those grants; each client must connect again.

## What does deactivation do?

Deactivation stops the Kit’s scheduled cleanup work. It does not remove product settings or permanently delete the Kit’s database data. Use complete deletion when you intend to remove the Kit-owned data.

## What does uninstall delete?

On uninstall, the Kit removes its audit-log table, OAuth tables and options, OAuth cleanup state, store transients, scheduled cleanup events, and Application Passwords created by the Kit. On multisite, cleanup runs for every site.

The uninstall routine does not delete or alter product-owned options or settings. Export or review any information you need before deleting the plugin; removed audit and connection records are not recoverable from the Kit.

## Can I use the Kit on multisite?

Yes. The dashboard and product state are evaluated in the site context, while uninstall cleanup iterates through all network sites and then revokes Kit-minted passwords shared across the network.

## Where should I report a connection problem?

First capture the non-secret error ID, endpoint, product, WordPress/PHP versions, and the relevant Diagnostics result. Never include an Application Password, OAuth token, licence key, customer text, or full tool arguments in a report.
