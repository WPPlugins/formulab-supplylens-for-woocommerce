=== Formulab SupplyLens for WooCommerce ===
Contributors: allbdrii
Tags: woocommerce, catalog, supplier, formulab
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free WooCommerce extension for sharing a store-approved public catalog with Formulab Pro. Independent; not affiliated with WooCommerce or Automattic.

== Description ==

This Formulab-owned WooCommerce extension sends only published, catalog-visible simple and variable products that have a price, including published variations. Grouped, external and custom product types are not synchronized. A catalog can contain up to 10,000 products, with up to 250 variations per variable product. Data can include product identifiers, names, descriptions, CAS/product attributes, size/options, price/currency, availability, product URLs, categories and public product images. It does not request or send customer, order, address, payment, account or store credential data.

The store administrator explicitly approves the sharing scope in WooCommerce before connecting. Formulab issues a short-lived one-time code bound to the exact HTTPS store URL. Requests are signed with a per-store secret, timestamps and one-use nonces. The local secret is encrypted using the site's WordPress security keys.

Formulab SupplyLens for WooCommerce connects a store's explicitly approved public catalog to Formulab Pro; it does not provide a local catalog marketplace or purchasing functionality by itself. The extension is free. Formulab service access may be subject to a separate account or plan described in the [Formulab Pro Terms of Service](https://formulabpro.online/terms/) and [Privacy Policy](https://formulabpro.online/privacy-policy/). Review the data-flow and privacy details below before connecting. This is an independent extension and is not affiliated with or endorsed by WooCommerce or Automattic.

== Installation ==

1. Install and activate WooCommerce.
2. Upload and activate the Formulab SupplyLens for WooCommerce ZIP.
3. In Formulab's owner dashboard, create an invitation for this store.
4. In WooCommerce > Formulab SupplyLens, review the scope, paste the one-time code, check consent and connect.
5. Confirm the last successful sync is shown. Formulab keeps a new supplier hidden until its owner publishes it.

== Frequently Asked Questions ==

= Is the WooCommerce extension free? =

Yes. The extension is free. Access to Formulab Pro supplier-catalog features may require a separate Formulab account or plan. No plugin feature is unlocked by purchasing an extension upgrade.

= What does the Formulab Pro service do? =

Formulab Pro is a perfumery workspace for managing materials and formulas. Its supplier feature associates materials with independent suppliers and displays their catalog details, prices, availability and product links. This extension lets a store owner choose to share the store's public catalog with that service.

= Does the extension send orders or customer information? =

No. It sends the store URL and name and published, publicly visible product catalog fields listed in the Privacy section. It does not access WooCommerce customer, order, address or payment records.

= Which WooCommerce product types are synchronized? =

Published, catalog-visible simple products and variable products with a price are synchronized, including published variations. Grouped, external and custom product types are not currently synchronized. The current catalog limit is 10,000 products and 250 variations per variable product.

= How can the store stop sharing its catalog? =

Use WooCommerce > Formulab SupplyLens > Disconnect Formulab. This removes the local connection secret and asks Formulab to revoke the connection and catalog. If the store is offline, a Formulab account owner can revoke it in the supplier dashboard.

== Privacy ==

The extension sends the public catalog fields listed above and the store's public URL and name. It does not call customer, order, payment or user endpoints. The one-time connection code is used only to establish the store owner's approved connection. The connection secret is encrypted in the store's WordPress options and is sent only as an HMAC signature; it is never sent to Formulab as plaintext.

After a confirmed disconnect or revocation, Formulab removes the catalog and connection records from its live database. Encrypted backup copies expire through the backup rotation and may remain for up to six months. If the store cannot reach Formulab during disconnect or uninstall, the Formulab owner can revoke it from the Formulab supplier dashboard. HTTPS certificate verification is enabled and redirects are disabled for API calls.

See the [Formulab Pro Privacy Policy](https://formulabpro.online/privacy-policy/) and [Terms of Service](https://formulabpro.online/terms/). The service policies describe the catalog data flow, connection controls, and backup retention for this integration.

== Support ==

Contact Formulab Pro at https://formulabpro.online/ or support@formulabpro.online. Formulab SupplyLens is developed by Formulab Pro and is independent of WooCommerce and Automattic. Inclusion in the WordPress.org directory is subject to WordPress.org's independent review and approval.

== Screenshots ==

1. Review the public catalog sharing scope and explicitly approve the connection in WooCommerce.

== Changelog ==

= 1.0.0 =
* Initial owner-consented signed catalog sync.
