# Contributing to Webkul Data Sync for Magento and WooCommerce

Please follow the [code of conduct](CODE_OF_CONDUCT.md). Use the [security policy](SECURITY.md) to report security concerns privately.

## Report a bug or suggest a feature

Search existing issues first. For a bug, include the connector, WordPress, WooCommerce, Magento and PHP versions, the transfer direction and the smallest example that reproduces the problem. Use a fictional SKU and redact store URLs, credentials, customer information and request headers from logs and screenshots.

For a feature request, describe what the store manager needs to accomplish and where the current workflow falls short.

## Set up a development site

1. Use a local WordPress site with WooCommerce and a separate Magento test store for live transfers. See the [requirements](README.md#requirements).
2. Place the checkout in `wp-content/plugins/webkul-data-sync-for-magento-and-woocommerce`.
3. Use the Node.js version in [`.nvmrc`](.nvmrc), npm 10 or later and PHP CLI. Run these commands from the plugin directory.

```sh
npm ci
npm run build
php tests/product-import.php
```

The PHP check covers mapping and product normalization without a database or Magento connection. The [testing guide](README.md#testing) explains how to run browser and database checks. Use a disposable database for integration tests.

## Prepare a pull request

- Keep changes focused. Include the issue number, reproduction steps and the checks you ran. For UI changes, include screenshots at desktop and mobile widths.
- Follow the existing `Webkul\MagentoConnector` namespace and `wkmc_` prefix. Use the literal text domain `webkul-data-sync-for-magento-and-woocommerce` for translatable strings.
- Run `npm run lint:js` and `npm run lint:css` for frontend changes. For PHP coding standards, run `composer install` followed by `composer lint`.
- Run `npm run build` after editing JavaScript, SCSS or translatable strings. Include the updated files in `build/` and `languages/` with their sources.
- Document user-facing changes under **Unreleased** in the [changelog](CHANGELOG.md). Update the [extension documentation](docs/extensions/admin-api.md) if a public hook changes.
- To verify packaging, run `npm run zip` from the checkout. Keep the generated ZIP out of commits.

Contributions use the project's [GPL-2.0-or-later license](LICENSE).
