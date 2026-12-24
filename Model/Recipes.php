<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

final class Recipes
{
    public function __construct(private Profile $profile)
    {
    }

    public function all(): array
    {
        $sets = [
            ['Sales ledger', 'order', 'xlsx', 'order.increment_id order.created_at store.code order.status payment.method order.order_currency_code order.subtotal order.shipping_amount order.tax_amount order.discount_amount order.grand_total order.total_paid order.total_refunded'],
            ['Warehouse pick list', 'item', 'csv', 'order.increment_id item.sku item.name item.qty_ordered item.qty_shipped order.shipping_method'],
            ['Shipping labels', 'order', 'csv', 'order.increment_id shipping.firstname shipping.lastname shipping.company shipping.street shipping.city shipping.region shipping.postcode shipping.country_id shipping.telephone order.shipping_method'],
            ['Invoice journal', 'invoice', 'xlsx', 'invoice.increment_id invoice.created_at order.increment_id order.order_currency_code invoice.subtotal invoice.tax_amount invoice.grand_total'],
            ['Refund reconciliation', 'creditmemo', 'ods', 'creditmemo.increment_id creditmemo.created_at order.increment_id order.order_currency_code creditmemo.tax_amount creditmemo.grand_total'],
            ['Shipment register', 'shipment', 'xml', 'shipment.increment_id shipment.created_at order.increment_id shipment.total_qty order.shipping_method'],
            ['Carrier tracking', 'track', 'jsonl', 'order.increment_id shipment.increment_id track.carrier_code track.title track.track_number'],
            ['Invoiced products', 'invoice_item', 'csv', 'invoice.increment_id order.increment_id invoice_item.sku invoice_item.name invoice_item.qty'],
            ['Dispatch lines', 'shipment_item', 'json', 'shipment.increment_id order.increment_id shipment_item.sku shipment_item.name shipment_item.qty'],
            ['Returned products', 'creditmemo_item', 'csv', 'creditmemo.increment_id order.increment_id creditmemo_item.sku creditmemo_item.name creditmemo_item.qty'],
            ['Sales by market', 'order', 'jsonl', 'order.created_at store.code shipping.country_id order.customer_group_id order.order_currency_code order.grand_total']
        ];
        $profiles = [];
        foreach ($sets as [$name, $entity, $format, $fields]) {
            $columns = $this->columns($fields);
            $profiles[] = $this->profile->validate(compact('name', 'entity', 'format', 'columns') + [
                'prefix' => strtolower(str_replace(' ', '-', $name)),
                'items' => $entity === 'item' ? 'children' : 'all'
            ]);
        }
        foreach (
            [
            ['Order packets', 'order', 'json', 'item', 'order.increment_id order.status order.order_currency_code order.grand_total',
                'item.sku item.name item.qty_ordered options.configurable options.custom'],
            ['Invoice with lines', 'invoice', 'xml', 'invoice_item', 'invoice.increment_id invoice.created_at order.increment_id invoice.grand_total',
                'invoice_item.sku invoice_item.qty invoice_item.price invoice_item.row_total'],
            ['Shipment tracking feed', 'shipment', 'jsonl', 'track', 'shipment.increment_id order.increment_id shipment.total_qty',
                'track.title track.carrier_code track.track_number'],
            ['Personalization list', 'item', 'xlsx', '', 'order.increment_id item.sku item.qty_ordered options.custom options.additional options.bundle', ''],
            ['Fixed-width dispatch', 'item', 'fixed', '', 'order.increment_id item.sku item.qty_ordered', '']
            ] as [$name, $entity, $format, $child, $fields, $details]
        ) {
            $columns = $this->columns($fields);
            $lines = $child === '' ? null : [
                'entity' => $child, 'columns' => $this->columns($details),
                'key' => $child === 'track' ? 'tracks' : 'items', 'row' => $child === 'track' ? 'track' : 'item'
            ];
            $profiles[] = $this->profile->validate(compact('name', 'entity', 'format', 'columns', 'lines') + [
                'prefix' => strtolower(str_replace(' ', '-', $name)),
                'header' => $format !== 'fixed', 'mode' => 'changed'
            ]);
        }
        $engines = Output\EncoderProcess::capabilities();
        if ($engines['twig']) {
            $profiles[] = $this->profile->validate([
                'name' => 'Packing slips', 'entity' => 'order', 'format' => 'twig', 'prefix' => 'packing',
                'columns' => $this->columns('order.increment_id order.shipping_description'),
                'lines' => ['entity' => 'item', 'items' => 'parents', 'require_match' => true,
                    'columns' => $this->columns('item.sku item.name item.qty_ordered')],
                'document_template' => <<<'TWIG'
                    {% for record in records -%}
                    ORDER {{ record.order_increment_id }}
                    Shipping {{ record.order_shipping_description }}
                    {% for line in record.items -%}
                    {{ line.item_qty_ordered }} × {{ line.item_sku }} · {{ line.item_name }}
                    {% endfor %}
                    {% endfor %}
                    TWIG
            ], false);
        }
        if ($engines['xslt']) {
            $profiles[] = $this->profile->validate([
                'name' => 'Fulfillment messages', 'entity' => 'order', 'format' => 'xslt',
                'prefix' => 'fulfillment', 'template_extension' => 'xml',
                'columns' => $this->columns('order.increment_id order.status'),
                'lines' => ['entity' => 'item', 'items' => 'children',
                    'columns' => $this->columns('item.sku item.qty_ordered')],
                'document_template' => <<<'XSL'
                    <xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
                      <xsl:output method="xml" encoding="UTF-8" indent="yes"/>
                      <xsl:template match="/">
                        <dispatch>
                          <xsl:for-each select="records/record">
                            <order number="{field[@name='order_increment_id']}" status="{field[@name='order_status']}">
                              <xsl:for-each select="collection[@name='items']/record">
                                <line sku="{field[@name='item_sku']}" units="{field[@name='item_qty_ordered']}"/>
                              </xsl:for-each>
                            </order>
                          </xsl:for-each>
                        </dispatch>
                      </xsl:template>
                    </xsl:stylesheet>
                    XSL
            ], false);
        }
        foreach (
            [
            ['Order billing history', 'invoice', 'invoices', 'invoice_item', 'items', 'item',
                'invoice.increment_id invoice.created_at invoice.grand_total', 'invoice_item.sku invoice_item.qty invoice_item.row_total'],
            ['Order tracking history', 'shipment', 'shipments', 'track', 'tracks', 'track',
                'shipment.increment_id shipment.created_at shipment.total_qty', 'track.carrier_code track.title track.track_number']
            ] as [$name, $document, $key, $detail, $collection, $row, $fields, $children]
        ) {
            $profiles[] = $this->profile->validate([
                'name' => $name, 'prefix' => $key, 'entity' => 'order', 'format' => 'json', 'mode' => 'changed',
                'columns' => $this->columns('order.increment_id order.status order.order_currency_code'),
                'lines' => ['entity' => $document, 'key' => $key, 'row' => $document, 'columns' => $this->columns($fields),
                    'lines' => ['entity' => $detail, 'key' => $collection, 'row' => $row, 'columns' => $this->columns($children)]]
            ]);
        }
        return $profiles;
    }

    private function columns(string $fields): array
    {
        $columns = [];
        foreach (explode(' ', $fields) as $field) {
            $columns[] = [
                'field' => $field, 'label' => str_replace('.', '_', $field),
                'required' => in_array($field, ['order.increment_id', 'item.sku', 'track.track_number'], true),
                'transform' => $field === 'shipping.street' ? 'single_line' : 'raw',
                'width' => $field === 'item.sku' ? 64 : 24,
                'align' => $field === 'item.qty_ordered' ? 'right' : 'left'
            ];
        }
        return $columns;
    }
}
