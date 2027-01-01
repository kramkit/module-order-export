# KramKit Order Export

> [Guided demo](https://kramkit.com/extensions/order-export/#demo) · [Screenshots](https://kramkit.com/extensions/order-export/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/order-export/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=order-export)

Configure outbound sales feeds in **Sales → Operations → KramKit Order Export**. Start with one of up to 20 recipes, choose what one row represents, map fields and inspect the results before delivery. Profiles start disabled with a private local destination. Installation creates no exports and makes no changes to orders.

Order Export 1.3.0 supports nine sales sources, ten standard file formats, two document template engines and seven delivery methods. Export orders with documents and their lines, choose among eight text encodings and deliver to a private archive, HTTPS, SFTP, Amazon S3, email, Google Drive or Dropbox. Build a flat ledger, a JSON order with its items, an XML invoice with its lines, or a fixed-width fulfillment file. Design custom documents with Twig or XSLT, render a sample, compare revisions, repeat selected orders and monitor delivery from the same workspace.

Optional order actions can add internal notes, update a status, create an offline invoice or record a shipment after confirmed delivery. All order actions are disabled by default. Review the impact on payments and inventory before enabling them, including when you use a private archive.

## Install on staging

Use a Magento and PHP combination supported by your store. The verification environment was Magento Open Source 2.4.9 with PHP 8.4. Check the dependencies in [composer.json](composer.json), including the PHP extensions, mail stack, AWS SDK and phpseclib. Use one copy of the module. For an app/code installation, extract the package contents directly into `app/code/KramKit/OrderExport`. The ZIP contains module source. Install its Composer dependencies in the Magento project. For a manual app/code installation, add any missing dependencies, including the following, from the Magento root. Review the dependency changes on staging before deployment.

```sh
composer require 'twig/twig:^3.32.1' 'phpseclib/phpseclib:^3.0.60'
```

Check PHP DOM, XSL, iconv and mbstring in the CLI and web runtimes. Document rendering and multiple writers require a Unix-like host where PHP can launch a CLI process and use pipes. The web process expects the CLI executable at `PHP_BINDIR/php`. When a capability is unavailable, the editor flags it and standard single-writer profiles remain available. Run these commands as the Magento filesystem owner from the Magento root.

```sh
php bin/magento module:enable KramKit_OrderExport
php bin/magento setup:upgrade
php bin/magento cache:clean config layout block_html
php bin/magento kramkit:order-export fields
```

Include the following build steps for production mode, adding any other installed Admin locales to the deployment command.

```sh
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
```

Enable Magento cron. The default cron group runs the scheduler, queue worker and archive cleanup once per minute. All queue workers and web processes need the same private, writable `var/kramkit_order_export` filesystem and compatible ownership. Use a shared Magento lock provider in a multi-node deployment. Restrict HTTP access to Magento's pub directory.

## First export

1. Grant the appropriate Order Export role permissions and sign in again. Start with a test store and the **Sales ledger** recipe.
2. Click **Filters**, select the intended **Store views** and add conditions. Without a store condition the profile can include orders from all stores.
3. Review **Preview** and **Check up to 10,000 rows**. Resolve missing required values or unexpected totals. Use **Download sample** to test the actual file format.
4. Keep **Private archive**, turn on **Enabled**, then **Save profile** and **Queue export**. Use **Process now** for a small test or let cron process the job.
5. Under **Runs**, verify the row count, download the file, and check its contents. Use **New or changed values** for incremental feeds. An unchanged repeat should report an empty result.

## Reference

- [Merchant handbook](docs/Handbook.md)
- [Order hierarchies](docs/Hierarchy.md)
- [CSV, TSV and TXT encodings](docs/Encoding.md)
- [Actions after delivery](docs/Actions.md)
- [Twig and XSLT documents](docs/Templates.md)
- [Product attributes and purchased options](docs/ProductData.md)
- [Delivery configuration](Model/Delivery/README.md)
- [Command line](docs/CLI.md)
- [REST and extra fields](docs/Integration.md)
- [Test results and limits](docs/Verification.md)
- [Implementation plan](docs/Plan.md)
- [Release notes](CHANGELOG.md)
- [License](LICENSE)
