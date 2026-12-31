=== Webkul Data Sync for Magento and WooCommerce ===
Contributors: Webkul
Requires at least: 6.6
Tested up to: 7.2
Stable tag: 1.0.0
Requires PHP: 7.4
Requires Plugins: woocommerce
WC tested up to: 11.4
Tags: magento, woocommerce, product import, product export, migration
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import Magento products and CMS pages into WooCommerce and WordPress. Export WooCommerce products to Magento and update linked products.

== Description ==

[Webkul](https://webkul.com/) Data Sync for Magento and WooCommerce connects one Magento 2 store to WooCommerce. Import a single product by SKU or Magento ID, or import all supported products in the background. You can also export WooCommerce products to Magento individually or in bulk.

Choose which fields to transfer and how to match categories, attributes, and options across stores. The connector saves links between products so you can update them later. You can leave the screen while a job runs and return to review individual results.

== Features ==

= Store connection and product mapping =

* Set up one Magento connection with the guided wizard, save a draft, and resume setup later.
* Choose separate store views and product fields for imports and exports.
* Match category hierarchies and choose which missing categories to create during product transfers.
* Pair WooCommerce global attributes and their terms with Magento dropdown or multiselect attributes and options.

= Product imports and exports =

* Import Magento simple products as WooCommerce simple products and configurable products as variable products with variations.
* Export simple and variable products created in WooCommerce and update their linked Magento products.
* Transfer featured, gallery, and variation images independently in each direction.
* Import category images from Magento and choose whether to replace existing WooCommerce category images.
* Transfer product tags in either direction using a Magento multiple-select attribute with the code `tags`.

= CMS pages and background jobs =

* Search Magento CMS pages by store view and import selected pages or all pages as WordPress drafts.
* Update linked WordPress pages while keeping their publication status and slugs.
* Track progress, stop and resume jobs, and retry failed items without repeating successful transfers.
* Filter synchronization logs by date, status, or item type.
* Choose how long to cache Magento listings under **Settings > Performance**.

= Deleting linked records =

On the product import and export lists, select rows, choose Delete selected under Bulk action and click Apply to selected. On CMS Pages, select linked pages and click Delete selected. Lite runs the same background queue with or without Pro. With Pro, use the synced lists for orders, customers and coupons.

Choose the destination and click Start deletion in the same dialog. The connector checks eligibility automatically and queues eligible records. Unlink keeps both records. Local removal uses Trash by default for products, orders, coupons and CMS pages. For permanent actions, acknowledge the warning in that dialog. WordPress customer deletion is permanent and restricted to eligible customer accounts without order history or authored content.

Magento product, customer and coupon deletion is permanent and may affect other views. Removing a variable product includes linked variations locally. Magento keeps the child SKUs. Deleting a coupon keeps its cart price rule. CMS removal affects WordPress only. For Magento orders, a separate action can cancel eligible unpaid pending orders. It keeps the order and its link.

Action Scheduler runs confirmed jobs after you close the page. In the background queue, click a status count to open the matching records across all pages. Click the same count again or choose Show all results to clear the filter. In Background deletion, View details opens the live results table. Each row shows the local and Magento IDs, action, result and details. Use it to stop, resume or retry failed items. Clear finished hides the result without changing sync prevention. Check both stores before retrying an unconfirmed write. The connector retains job IDs, record IDs, outcomes and synchronization blocks. Sync prevention is on by default. Under Logs → Manage sync blocks, select the record type and choose Allow sync again to release a job’s block. This does not restore deleted records. Deleting a record outside the connector does not trigger a background deletion.

= Requirements =

* WordPress 6.6 or later and WooCommerce 9.0 or later.
* PHP 7.4 or later with Sodium for credential encryption and cURL for Magento requests.
* A Magento 2 store with a public HTTPS address on port 443, direct IPv4 access, and an active integration that supports OAuth 1.0a.
* WooCommerce Action Scheduler and working WordPress cron and loopback requests for background jobs.

= External services =

The connector sends signed requests to the Magento store you configure when you test the connection, load store data, or run an import, export, update, Magento deletion or order cancellation. Requests include integration identifiers, a signature, the selected store view where applicable, and any search terms or item identifiers needed for the operation.

Imports read catalog data, store settings, or CMS page content. Image imports download files from your Magento store or its media host. Exports send the selected product fields, category assignments, attribute values, and any enabled product images to Magento. Background jobs continue after you leave the screen.

Your store and media host operators determine the terms and privacy policies for these requests. The connector stores encrypted credentials in WordPress and sends no store data to Webkul. See [Magento API authentication](https://developer.adobe.com/commerce/webapi/get-started/authentication/) for integration details.

The connector sends requests through the WordPress HTTP API. In `includes/api/class-client.php`, two cURL calls use the handle that WordPress provides. The HTTP API does not expose an option to pin a validated IP address or include connection timings in its errors.

* `curl_setopt()` pins the connection to the validated IPv4 address while keeping the original hostname for TLS verification.
* `curl_getinfo()` reads only the connection, TLS handshake and first-byte timings to help diagnose failures.

= Source and build =

The plugin includes JavaScript and SCSS sources in `src/`, the webpack and Grunt configuration, and `package-lock.json`. To rebuild the assets in `build/` and the translation template in `languages/`, use Node.js 22.22.2 (supported range `^22.22.2 || ^24.15.0 || >=26.0.0`), npm 10 or later and PHP CLI. Run `npm ci` followed by `npm run build` in the plugin directory.

The development-only command `npm run zip` requires a source checkout containing `bin/zip.sh`. The release ZIP excludes this packaging script.

= Support =

For setup assistance or technical questions, [browse Webkul’s help desk](https://webkul.uvdesk.com/) or [submit a support ticket](https://webkul.uvdesk.com/en/customer/create-ticket/).

== Installation ==

1. Install and activate WooCommerce.
2. Upload the plugin ZIP through **Plugins > Add New Plugin > Upload Plugin**, or copy the `webkul-data-sync-for-magento-and-woocommerce` folder to `/wp-content/plugins/`.
3. Activate **Webkul Data Sync for Magento and WooCommerce** on the **Plugins** screen.
4. Open **WooCommerce > Webkul Data Sync for Magento and WooCommerce**.

= Setup wizard =

On the **Dashboard** tab, select **Start setup** on the **Magento accounts** card.

1. **Welcome** – Review the setup requirements and select **Let's go**. You need Magento Admin access to create an integration.
2. **Account** – Enter your store's public HTTPS URL without `/rest` and the exact store-view code. Select **Save and continue** to save these details.
3. **Authorize** – In Magento Admin, open **System > Extensions > Integrations**. Create and activate an integration with read access to store views and catalog products. Grant write access for exports and access to CMS pages for page imports. In the wizard, enter the consumer key, consumer secret, access token, and access token secret. Select **Save & verify connection**.
4. **Done** – Once the connector verifies access to the store view and product catalog, review the store URL and store-view code. Select **Go to dashboard**.

If you need to finish later, select **Exit** after saving your account details. Select **Resume setup** on the **Magento accounts** card to return to **Authorize**.

Setup does not start an import. Review **Settings**, then open **Mapping** and save your **Import Mapping** or **Export Mapping** settings. To test an import with one product, open **Products > Import Products** and select **Import by SKU**.

== Frequently Asked Questions ==

= Can I use different store views for imports and exports? =

Yes. Both directions default to the connected store view. Choose a different view under **Import Mapping** or **Export Mapping** to use that view's values. Choose **All Store Views** for shared values.

= What happens when I import the same product again? =

The connector updates the linked WooCommerce product using your saved import settings. To refresh one product, open **Products > Import Products** and select **Update** for that product.

= Can I still update products if I deactivate Pro? =

Yes. Lite continues to sync supported products using its standard price and stock mappings. Pro inventory, pricing, advanced field and product type rules stay saved for the same connection and resume when you reactivate Pro.

= What do I need to export a variable product? =

Give each variation its own SKU. Create the corresponding attributes and options in Magento and assign the attributes to the product's attribute set. Use **Mapping > Attribute Mapping** to pair options with different labels.

= How many products does a bulk export include? =

A bulk export processes all eligible products created in WooCommerce, including products outside the current search, filter, or page. It skips products imported from Magento and unsupported product types. Use the individual export action to send just one product.

= Why are product images still pending after an import or export? =

Images transfer in separate background jobs after the connector saves the product details. Open **Image details** to review errors. Use **Retry images** to retry the transfer without updating the rest of the product.

= Do Magento CMS pages keep their original layout? =

The connector imports page content without converting Magento widgets, directives, or Page Builder layouts. It does not download embedded CMS images. Review the draft and any import warnings before publishing.

= How do I disconnect my store? =

Open **Account** and select **Disconnect** to remove the saved credentials and mappings from WordPress. To revoke API access, disable the integration in Magento as well.

= What happens when I delete the plugin? =

Deactivation stops scheduled work and keeps your data. Deleting the plugin also keeps your data by default, including encrypted credentials. To remove connector data, an administrator must enable the checkbox under **Settings > Uninstall** and click **Save changes** before deleting the plugin through WordPress. On multisite, each site chooses separately.

Removal permanently deletes Lite credentials, settings, cached listings, link metadata and the connector's database tables, including job history, logs and sync prevention records shared with Pro. Separate Pro options and tables remain. Products, orders, customers, coupons, pages and media files stay in place. Reconnecting without the old links may create duplicates. Back up your database first. To revoke remote access, disable the integration in Magento.

== Changelog ==

= 1.0.0 =
* Initial release of Webkul Data Sync for Magento and WooCommerce.
* Added guided store setup, product imports and exports, category and attribute mapping, and image transfers.
* Added CMS page imports, background job controls, and synchronization logs.
