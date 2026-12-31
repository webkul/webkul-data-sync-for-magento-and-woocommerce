# Webkul Data Sync for Magento and WooCommerce

Connect one Magento 2 store to WooCommerce. Import products and CMS pages, export WooCommerce products to Magento, and update linked products without recreating them.

![Lite version 1.0.0](https://img.shields.io/badge/Lite-1.0.0-00875a.svg)
[![License GPL v2 or later](https://img.shields.io/badge/License-GPLv2%2B-blue.svg)](LICENSE)
![WordPress 6.6+](https://img.shields.io/badge/WordPress-6.6%2B-21759b.svg)
![WooCommerce 9.0+](https://img.shields.io/badge/WooCommerce-9.0%2B-96588a.svg)
![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4.svg)

Use the [setup wizard](#setup-wizard) to connect your store, then try [one product by SKU](#import-products) before transferring a larger catalog. Background jobs keep running when you leave the screen.

---

## Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Getting Started](#getting-started)
  - [Setup Wizard](#setup-wizard)
  - [Configure Mappings](#configure-mappings)
  - [Import Products](#import-products)
  - [Export Products](#export-products)
  - [Import CMS Pages](#import-cms-pages)
  - [Review Background Jobs](#review-background-jobs)
- [Development](#development)
- [Extending the Plugin](#extending-the-plugin)
- [Documentation](#documentation)
- [Contributing](#contributing)
- [Security](#security)
- [License](#license)

---

## Features

| Area | What you can do in Lite |
| --- | --- |
| **Store connection** | Save a setup draft, verify Magento integration credentials, and choose a store view for each transfer direction. |
| **Product imports** | Import simple and configurable products by SKU, Magento ID, or across the catalog. Configurable products become WooCommerce variable products. |
| **Product exports** | Create or update simple and variable products in Magento individually or in bulk. |
| **Categories and attributes** | Match category hierarchies, create missing categories during transfers, and pair attributes and options across stores. |
| **Images and tags** | Transfer featured, gallery, and variation images and product tags in either direction. Import Magento category images into WooCommerce. |
| **CMS pages** | Search by store view, import selected pages or all pages as drafts, and update linked WordPress pages. |
| **Progress and logs** | Stop and resume jobs, retry failed items, and filter logs by date, status, or item type. |
| **Performance** | Adjust how long the connector reuses Magento listings under **Settings → Performance**. |

---

## Requirements

| Component | Requirement |
| --- | --- |
| WordPress | 6.6 or later |
| WooCommerce | 9.0 or later, installed and active |
| PHP | 7.4 or later with Sodium and cURL |
| Magento | Magento 2 with an active OAuth 1.0a integration and a public HTTPS URL reachable directly over IPv4 on port 443 |
| Database | MySQL-compatible database with support for `GET_LOCK()` |
| Background jobs | WooCommerce Action Scheduler, WordPress cron, and working loopback requests |

Use the same base currency in Magento and WooCommerce. The connector does not convert currencies or taxes.

---

## Installation

### From a release ZIP

1. In WordPress, open **Plugins → Add New Plugin → Upload Plugin**.
2. Choose the connector ZIP and select **Install Now**.
3. Activate **Webkul Data Sync for Magento and WooCommerce** on the site where WooCommerce is active.

### From source

Place the repository in `wp-content/plugins/webkul-data-sync-for-magento-and-woocommerce/`. The repository includes compiled assets in `build/`. If you change the source files, [rebuild the assets](#development) before opening the connector.

Activate the plugin from the **Plugins** screen or use WP-CLI from the WordPress root.

```bash
wp plugin activate webkul-data-sync-for-magento-and-woocommerce
```

---

## Getting Started

Open **WooCommerce → Webkul Data Sync for Magento and WooCommerce** in WordPress.

### Setup Wizard

On the **Dashboard** tab, find **Magento accounts** and select **Start setup**.

1. **Welcome** – Select **Let's go**. Have your Magento store URL and store-view code ready.
2. **Account** – Enter the public HTTPS store URL without `/rest` and the exact store-view code. Select **Save and continue**.
3. **Authorize** – In Magento Admin, open **System → Extensions → Integrations**. Create and activate an integration with read access to store views and catalog products. Enter the consumer key, consumer secret, access token, and access token secret in the wizard. Select **Save & verify connection**.
4. **Done** – Once the store-view and catalog checks pass, review the connection summary and select **Go to dashboard**.

To finish later, select **Exit** after saving your account details. Choose **Resume setup** on the **Magento accounts** card to return to **Authorize**.

Setup verifies the connection without transferring products. Grant additional Magento permissions for the operations you plan to run. Exports require product write access and access to store, attribute set, and product attribute data. CMS imports require read access to **Content → Pages**.

### Configure Mappings

Review **Settings**, then open **Mapping**. Save the settings for each direction you plan to use.

| Tab | What to configure |
| --- | --- |
| **Import Mapping** | Choose the Magento source view, product fields, and images to bring into WooCommerce. |
| **Export Mapping** | Choose the destination view, fields, and defaults for creating Magento products. |
| **Category Mapping** | Pair categories level by level. Choose **Create category during sync** for missing categories. Use **Import category images** separately to copy images for saved pairs. |
| **Attribute Mapping** | Pair WooCommerce global attributes with Magento dropdown or multiselect attributes. Map options explicitly when labels differ, such as `Small` and `S`. |

Both directions default to the connected store view. Select **All Store Views** for shared values. To transfer product tags, assign a Magento multiple-select attribute with the code `tags` to the relevant attribute sets and enable tag synchronization in the desired direction.

### Import Products

1. Open **Products → Import Products** and select **Import by SKU**.
2. Enter one exact SKU, review the selection, and confirm the import.
3. Check the product in WooCommerce. For a configurable product, review the variations, prices, and inventory.
4. To import more products, enter up to 50 unique SKUs or Magento IDs per batch, or select **Import All** for the entire supported catalog.

Use **Import by ID** for Magento product IDs. When a SKU contains a comma or semicolon, use **New line** as the separator. To refresh a linked product, select **Update** in the imported products list.

When Pro is inactive, Lite continues to sync supported products using its standard price and stock mappings. Pro inventory, pricing, advanced field and product type rules stay saved for the same connection and resume when you reactivate Pro.

### Export Products

1. Open **Products → Export Products** and find a physical, non-downloadable product created in WooCommerce.
2. Choose **Edit listing** to review the Magento attribute set, tax class, and weight. Select **Save listing** to keep product-specific values.
3. Select **Export** to queue the product immediately. Review the result in Magento before starting a bulk export.

To fill missing weights on new Magento products, enter an optional **Default weight** in Magento units under **Mapping → Export Mapping → New product defaults → Weight mapping**. A listing override takes priority, followed by the WooCommerce product weight when that source is selected. Variations inherit their parent's weight before using the default. An explicit zero is preserved. Leave the default blank to require a weight on each product.

**Bulk export covers all eligible WooCommerce products**, including those outside the current search, filter, or page. It skips products imported from Magento.

When you change the SKU of a linked WooCommerce product, the connector verifies its original Magento ID and checks the new SKU for conflicts. If Magento accepted a rename but its response was lost, a subsequent export verifies the new SKU and repairs the link without repeating the rename.

If the linked product is missing and **Allow new products** is enabled in **Export Mapping**, **Export** can create a replacement. Magento must confirm that the linked ID, saved SKU and current SKU are absent. The connector keeps the old link until Magento confirms the new product, then saves its new ID. Conflicting SKUs, incomplete results and connection errors stop the export. **Update** never creates a replacement. If the row only shows **Update**, use **Edit listing → Export product** to run a full export.

For a linked product marked **Needs review** after an unconfirmed update, check the item in Magento and click **Export** on that product's row. A fresh export verifies the link before applying the current WooCommerce values.

For variable products, give each variation a unique SKU and a value for every variation attribute. Create the matching Magento attributes and options first. When transferring managed stock, use whole quantities for each variation. The connector supports up to 100 variations per group.

With Pro, enable **Grouped products** under **Settings → Product types**. The grouped parent needs a SKU, attribute set and tax class. Leave the weight to the individual products. Each physical child needs its own SKU and can use the default weight when its weight is missing. The connector checks the group before exporting the children and linking them to the parent in Magento.

### Import CMS Pages

Open **CMS Pages**, choose a store view, and search for the pages you want. Import selected pages or choose **Import All**. New pages arrive as WordPress drafts. Updates preserve the linked page's publication status and slug.

Review imported content before publishing. Magento widgets, directives, and Page Builder layouts require manual adjustments. The connector omits embedded media, so add any required images to the WordPress page manually.

### Review Background Jobs

- Use **Stop** to pause after the current item and **Resume** to continue. **Retry failed** processes failed items again.
- Images run separately after product details are saved. Open **Image details** and use **Retry images** to retry images independently.
- For temporary connection or gateway failures, the connector can retry a Magento catalog read up to twice within the original 60-second request limit. It never automatically repeats a product write. For failed requests, check the queue or **Logs** for the API endpoint, error, attempt count and elapsed time.
- Check **Logs** for individual results. If an export shows **Needs review**, check the SKU in Magento before attempting another write.

---

### Deleting linked records

On the product import and export lists, select rows, choose Delete selected under Bulk action and click Apply to selected. On CMS Pages, select linked pages and click Delete selected. Lite runs the same background queue with or without Pro. With Pro, use the synced lists for orders, customers and coupons.

Choose the destination and click Start deletion in the same dialog. The connector checks eligibility automatically and queues eligible records. Unlink keeps both records. Local removal uses Trash by default for products, orders, coupons and CMS pages. For permanent actions, acknowledge the warning in that dialog. WordPress customer deletion is permanent and restricted to eligible customer accounts without order history or authored content.

Magento product, customer and coupon deletion is permanent and may affect other views. Removing a variable product includes linked variations locally. Magento keeps the child SKUs. Deleting a coupon keeps its cart price rule. CMS removal affects WordPress only. For Magento orders, a separate action can cancel eligible unpaid pending orders. It keeps the order and its link.

Action Scheduler runs confirmed jobs after you close the page. In the background queue, click a status count to open the matching records across all pages. Click the same count again or choose Show all results to clear the filter. In Background deletion, View details opens the live results table. Each row shows the local and Magento IDs, action, result and details. Use it to stop, resume or retry failed items. Clear finished hides the result without changing sync prevention. Check both stores before retrying an unconfirmed write. The connector retains job IDs, record IDs, outcomes and synchronization blocks. Sync prevention is on by default. Under Logs → Manage sync blocks, select the record type and choose Allow sync again to release a job’s block. This does not restore deleted records. Deleting a record outside the connector does not trigger a background deletion.

## Development

### Prerequisites

Use Node.js 22.22.2 from [`.nvmrc`](.nvmrc), npm 10 or later, PHP CLI and a local WordPress site with WooCommerce. The supported Node.js range matches `@wordpress/scripts` (`^22.22.2 || ^24.15.0 || >=26.0.0`). Install Composer for PHP coding standards checks.

### Setup

Run these commands from the plugin directory.

```bash
npm ci
npm run build
composer install
```

### Common Tasks

| Command | Purpose |
| --- | --- |
| `npm start` | Watch JavaScript and SCSS and rebuild during development. |
| `npm run build` | Build admin and wizard assets, RTL styles and dependency metadata, then regenerate the translation template. |
| `npm run zip` | Rebuild assets and create `webkul-data-sync-for-magento-and-woocommerce.zip` in the plugin directory. |
| `npm run zip -- ~/Downloads/connector.zip` | Write the same installable release to a custom file instead. |
| `npm run lint:js` / `npm run lint:css` | Check JavaScript and styles. |
| `composer lint` | Check PHP coding standards. |
| `npm run i18n:pot` | Extract PHP and JavaScript strings into `languages/webkul-data-sync-for-magento-and-woocommerce.pot` using Grunt and Babel. |
| `npm run i18n:json` | Convert local PO translations to JavaScript translation files using WP-CLI. |

Run `npm run zip` only from a development checkout with Bash, `zip` and `unzip`. The release archive excludes the packaging script `bin/zip.sh`. You can still run `npm ci` and `npm run build` from the extracted release.

The packaging script uses the `files` list in `package.json` and replaces the destination ZIP after verifying the new archive. It includes the regenerated `.pot` template and excludes `.po` files without deleting local translations.

### Testing

The [GitHub Actions workflow](.github/workflows/ci.yml) checks PHP syntax, runs the mapping and product import tests, rebuilds the plugin and verifies the release ZIP. Run the same product import test locally before starting the browser preview. It also runs the mapping checks.

```bash
php tests/product-import.php
python3 tests/prepare-admin-preview.py
node tests/admin-browser.cjs
node tests/setup-browser.cjs
node tests/mapping-browser.cjs
```

The browser fixtures simulate Magento responses. Set `CHROME_BIN` if Chrome is installed outside `/usr/bin/google-chrome`. Live Magento compatibility still needs verification.

**Use a disposable MySQL instance for database tests.** These scripts create or reset test databases. Point `WKMC_TEST_SOCKET` at a dedicated socket under `/tmp/wkmc-*`. Never use a live site's database.

```bash
export WKMC_TEST_SOCKET=/tmp/wkmc-mysql-test/mysql.sock
php tests/connection.php
php tests/schema.php
php tests/mapping-settings.php
php tests/import-crud.php
php tests/import-rest.php
```

### Project Layout

```text
includes/         PHP services, REST endpoints, storage, and background jobs
src/admin/        Connector dashboard, tabs, and extension registry
src/components/   Shared React forms, tables, and job controls
src/wizard/       Setup wizard and styles
build/            Compiled JavaScript, CSS, and dependency metadata
languages/        Translation files
tests/            PHP tests and browser fixtures
docs/             Architecture, extension API, and implementation notes
```

---

## Extending the Plugin

Use the `wkmc_ready` action to run code after the connector registers its services. To add admin tabs or settings, enqueue your script through `wkmc_admin_enqueue_extensions` and use the supplied admin script handle as a dependency. The [admin extension API](docs/extensions/admin-api.md) describes the available registration methods.

## Documentation

- [WordPress readme and FAQs](readme.txt)
- [Changelog](CHANGELOG.md)
- [Architecture and database design](docs/architecture.md)
- [Product import notes](docs/phase-4-import-progress.md)
- [Product export and recovery notes](docs/phase-4-export-progress.md)
- [Webkul help desk](https://webkul.uvdesk.com/)
- [Submit a support ticket](https://webkul.uvdesk.com/en/customer/create-ticket/)

## Contributing

See the [contribution guide](CONTRIBUTING.md) for bug reports, local checks and pull requests. Follow the [code of conduct](CODE_OF_CONDUCT.md) in project discussions.

## Security

Report security concerns privately using the [security policy](SECURITY.md). Keep credentials, store URLs and customer data out of public reports.

The connector stores encrypted integration credentials in WordPress. It sends signed requests to your configured Magento store and downloads images from the store or its media host. See [External services](readme.txt) for details.

The connector uses the WordPress HTTP API for all transfers. Two narrowly scoped coding standard exceptions in `includes/api/class-client.php` apply to the WordPress transport handle. The first pins the validated IPv4 address while preserving TLS hostname verification. The second reads connection, TLS and first-byte timings for failure diagnostics. The HTTP API does not expose those settings or failure timings. The connector never opens a separate cURL connection.

Deactivation preserves connector data. An administrator can enable **Settings → Uninstall** before deleting the plugin to remove Lite credentials, settings, links and shared job history for that site. See the uninstall FAQ in [readme.txt](readme.txt) for what is retained.

Use **Account → Disconnect** to remove saved credentials and mappings from WordPress. Disable the integration in Magento to revoke access. Report security issues privately through [Webkul support](https://webkul.uvdesk.com/en/customer/create-ticket/) and omit credentials from reports and screenshots.

## License

Webkul Data Sync for Magento and WooCommerce is licensed under the [GNU General Public License v2.0 or later](LICENSE).
