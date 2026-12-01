# [Shiptastic for WooCommerce](https://wordpress.org/plugins/shiptastic-for-woocommerce/)

### Handle shipping and order fulfillment in WooCommerce with ease

Shiptastic for WooCommerce is your all-in-one shipping and fulfillment solution for WooCommerce covering (partial) shipments, return management & much more.

- Create (partial) shipments
- Accept customer return requests
- Fulfill your orders by creating shipments and labels
- Ready-made integrations for shipping service providers, e.g. UPS
- Create complex shipping scenarios with table rate shipping options

Find out more about Shiptastic on our [WordPress Plugin Repository Page](https://wordpress.org/plugins/shiptastic-for-woocommerce/) or within our [docs](https://vendidero.com/doc/shiptastic/home-shiptastic).

### Contributing
If you have a patch, or stumbled upon an issue with Shiptastic, you can contribute this back to the code.
Support is provided through our [free support forum](https://wordpress.org/support/plugin/shiptastic-for-woocommerce/) on wp.org.

## Monorepo: Shiptastic integrations

Besides Shiptastic itself, this repository contains the (free) shipping service provider integrations which are released as standalone plugins, e.g. to the wordpress.org plugin directory:

| Directory       | Plugin                                                                                                   | Repository                                                                                            |
|-----------------|----------------------------------------------------------------------------------------------------------|-------------------------------------------------------------------------------------------------------|
| `plugins/dhl`   | [Shiptastic integration for DHL](https://wordpress.org/plugins/shiptastic-integration-for-dhl/)          | [vendidero/shiptastic-integration-for-dhl](https://github.com/vendidero/shiptastic-integration-for-dhl) |
| `plugins/ups`   | [Shiptastic integration for UPS](https://wordpress.org/plugins/shiptastic-integration-for-ups/)          | [vendidero/shiptastic-integration-for-ups](https://github.com/vendidero/shiptastic-integration-for-ups) |
| `plugins/usps`  | Shiptastic integration for USPS (wordpress.org submission pending)                                       | [vendidero/shiptastic-integration-for-usps](https://github.com/vendidero/shiptastic-integration-for-usps) |

The plugin repositories are release targets only: **develop the plugins within this repository** - changes made to the plugin repositories directly are overwritten with the next release.

### Structure

- Each plugin declares its metadata within `plugins/{plugin}/composer.json` (`extra.shiptastic-plugin`): Package class and file, main plugin file, text domain, repository, branch and the wordpress.org slug (`wporg-slug`, leave empty for plugins not available on wordpress.org). `php bin/plugin-info.php <plugin>` prints the metadata, `php bin/plugin-info.php --check` validates it (CI).
- The plugins are **not** shipped with Shiptastic (`plugins/` is excluded via `.distignore` and `.gitattributes`). While developing, Shiptastic loads them (`shiptastic-for-woocommerce.php`) and their classes are autoloaded via `autoload-dev` (`composer.json`). Runtime packages of the plugins (e.g. `league/iso3166`) are required via `require-dev`. A plugin may be disabled via `SHIPTASTIC_DISABLE_{PLUGIN}`, e.g. `define( 'SHIPTASTIC_DISABLE_UPS', true );`. In case the plugin is (additionally) active as a standalone plugin, the standalone plugin is used.
- Assets: plugins containing assets provide their own `plugins/{plugin}/webpack.config.js` (building to `plugins/{plugin}/build`) which is included within the root build (`npm run build`).
- Coding standards: each plugin uses its own ruleset, e.g. `cd plugins/ups && ../../vendor/bin/phpcs`.
- Translations: `bin/i18n.sh` updates the POT files of Shiptastic and of each plugin (own text domain). Translations of wordpress.org plugins are managed via translate.wordpress.org.

### Releases

1. Bump the plugin version: `bin/bump-plugin-version.sh -p ups -v 1.3.0` (updates the Version header, `Package::VERSION` and - for wordpress.org plugins - the `Stable tag` within `readme.txt`) and update the changelog within `plugins/ups/readme.txt`.
2. Run the **Release Plugin** workflow (plugin `ups`, or leave it empty to release all plugins whose current version has not been released yet). The sources are synced to the plugin repository and a GitHub release (incl. `/vendor`, `/build` and the distributable zip) is created there. The **Release (GitHub)** workflow of Shiptastic releases all plugins that need an update too (`release_plugins` input).
3. Run the **Deploy to wordpress.org** workflow with the plugin input (e.g. `ups`) to push the release to wordpress.org SVN. Use the `assets-only` mode to update the banners/icons (`plugins/{plugin}/.wordpress-org`) or the readme only.

The release workflows require the `release` environment containing the `SHIPTASTIC_PLUGINS_RELEASE_TOKEN` secret: a token with contents (read & write) access to the plugin repositories.

A new plugin needs to be submitted to (and approved by) wordpress.org before its first deployment: upload the zip attached to its first GitHub release via https://wordpress.org/plugins/developers/add/.

### Adding a plugin

1. Add the plugin to `plugins/{plugin}` incl. `composer.json` with `extra.shiptastic-plugin` (see `plugins/ups/composer.json`) and its own `phpcs.xml`.
2. Add its namespace to `autoload-dev` (and its runtime packages to `require-dev`) within `composer.json` and run `composer update --lock`.
3. Run `php bin/plugin-info.php --check`.
4. Create the (empty) plugin repository and grant the release token access to it.
