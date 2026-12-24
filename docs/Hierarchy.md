# Export orders with document details

An order can include a collection of invoices, shipments, or credit memos. Each document can include its own collection of details.

| First collection | Available detail collection |
| --- | --- |
| Invoices | Invoice items |
| Shipments | Shipment items or tracking numbers |
| Credit memos | Credit memo items |

Use JSON, JSONL, XML, Twig, or XSLT for related collections. Each collection has its own columns, filters, and condition groups. Configure one detail collection per document.

For example, this JSON configuration exports each invoice with its own item SKUs and quantities. A split order can have several invoices. Each item stays with the invoice that contains it, even when two invoices refer to the same original order item.

```json
{
  "name": "Orders with invoices and items",
  "entity": "order",
  "format": "json",
  "columns": [
    {"field": "order.increment_id", "label": "number"}
  ],
  "lines": {
    "entity": "invoice",
    "key": "invoices",
    "row": "invoice",
    "columns": [
      {"field": "invoice.increment_id", "label": "number"}
    ],
    "lines": {
      "entity": "invoice_item",
      "key": "items",
      "row": "item",
      "columns": [
        {"field": "invoice_item.sku", "label": "sku"},
        {"field": "invoice_item.qty", "label": "quantity"}
      ]
    }
  }
}
```

In JSON and JSONL, each `key` names an array of objects. In XML, each `key` names a collection element and each `row` names the elements inside it. In Twig, the example exposes `order.invoices` and `invoice.items` when you use those loop variables. In XSLT, from an order record, select `collection[@name='invoices']/record/collection[@name='items']/record` to reach its invoice items. See [Document templates](Templates.md) for engine settings and limits.

With the default `require_match` setting, a collection with no matches is empty and its parent still appears. Set `require_match` to `true` in the item collection to export only invoices with matching items. Set it in the invoice collection to export only orders with qualifying invoices. When both are enabled, an order needs at least one invoice with matching items.

Preview shows the first three documents and up to three details per displayed document, with counts for the complete matching collections. The audit reports separate related record and detail counts. Changed-only runs compare the mapped hierarchy, so an added, removed, or changed detail can cause its order to be exported again.
