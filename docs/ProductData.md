# Product attributes and purchased options

Line-item exports can combine values from the current product catalog with selections saved when the order was placed. The fields apply to order items and to invoice, shipment, and credit memo items that reference an order item.

## Current product fields

Use `product.sku`, `product.name`, or another `product.*` field for the current catalog value of the product referenced by that line. Order snapshots such as `item.sku` and `item.name` still show the values saved at purchase. On configurable orders the parent and child lines reference different catalog products. Choose the item scope that includes the product whose attributes you need.

The field picker includes standard catalog fields and visible merchant-created EAV attributes with supported storage. Text, dates, numeric values, booleans, and standard Magento dropdown and multiselect attributes are supported. Multiselect labels appear in selection order, separated by commas. Product price fields contain stored catalog amounts. Use sales item price fields for actual transaction amounts.

The export uses each order item's store view to look up product values and option labels. Missing store values fall back to the default catalog value. A saved empty override stays empty. Global attributes use the default catalog value. A deleted or unlinked product produces empty current product fields.

Product records are resolved through Magento entity metadata. On Adobe Commerce with Content Staging, the export uses the applied live catalog version across all pages. The exported product ID is the public entity ID. Static fields and store-scoped attributes come from the selected version row. A product with no active row has empty current product fields and its purchased options remain available. If the export needs current catalog data and cannot resolve the live version, it fails with guidance to check Content Staging. If multiple active rows exist for a product in the export, the export fails and reports that product ID. See [Adobe Commerce scheduled product updates](https://experienceleague.adobe.com/en/docs/commerce-admin/catalog/products/product-scheduled-changes).

## Purchased option fields

| Field | Order-time values |
| --- | --- |
| `options.custom` | Selected product custom options, including text, dropdown, and date options |
| `options.configurable` | Saved configurable attribute labels and selected values |
| `options.bundle` | Bundle option labels, selected product titles, and quantities |
| `options.additional` | Additional labels and display values saved by Magento extensions |

Each field shows one label and value per line. The purchase snapshot can still be exported if the product or its option has been removed. Missing or malformed snapshots produce empty option fields. File uploads, custom-rendered options, raw option metadata, and the original buy request are omitted. Only Magento's JSON order item snapshots are read.

## Verification

Run the read-only smoke test from the module directory against a local Magento Open Source installation with an existing product.

```bash
php Test/ProductDataTest.php /path/to/local/magento
```

The test checks the local product lookup and default store fallback, scoped values and localized labels using synthetic inputs, and order snapshots that include Unicode, configurable and bundle selections, and omitted upload data.

Run the staged catalog fixture against an isolated local Magento database with permission to create temporary tables.

```bash
php Test/VersionedProductTest.php /path/to/local/magento --isolated-test
```

The fixture uses connection-local tables for the versioned schema and supplies controlled live version IDs. It checks version boundaries, version selection across pages, public and row IDs, scoped values, localized option labels, overlapping versions, and purchase fields from the order snapshot.
