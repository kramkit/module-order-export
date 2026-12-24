<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Source;

final class Catalog
{
    /** Server-approved extra scalar columns, keyed by source alias and database column. */
    public function __construct(private readonly ProductData $products, private readonly array $customFields = [])
    {
    }

    private const ORDER = [
        'entity_id' => 'Order ID',
        'increment_id' => 'Order number',
        'created_at' => 'Order created at (UTC)',
        'updated_at' => 'Order updated at (UTC)',
        'state' => 'Order state',
        'status' => 'Order status',
        'store_id' => 'Order store view ID',
        'store_name' => 'Order store name at purchase',
        'customer_id' => 'Customer ID',
        'customer_group_id' => 'Customer group ID',
        'customer_is_guest' => 'Guest order',
        'customer_email' => 'Customer email',
        'customer_prefix' => 'Customer name prefix',
        'customer_firstname' => 'Customer first name',
        'customer_middlename' => 'Customer middle name',
        'customer_lastname' => 'Customer last name',
        'customer_suffix' => 'Customer name suffix',
        'customer_taxvat' => 'Customer tax or VAT ID',
        'shipping_method' => 'Shipping method code',
        'shipping_description' => 'Shipping method description',
        'weight' => 'Order weight',
        'is_virtual' => 'Virtual order',
        'coupon_code' => 'Coupon code',
        'coupon_rule_name' => 'Coupon rule name',
        'discount_description' => 'Order discount description',
        'applied_rule_ids' => 'Applied sales rule IDs',
        'total_item_count' => 'Order item count',
        'total_qty_ordered' => 'Total quantity ordered',
        'total_paid' => 'Order amount paid',
        'base_total_paid' => 'Order amount paid (base currency)',
        'total_due' => 'Order amount due',
        'base_total_due' => 'Order amount due (base currency)',
        'total_invoiced' => 'Order amount invoiced',
        'base_total_invoiced' => 'Order amount invoiced (base currency)',
        'total_refunded' => 'Order amount refunded',
        'base_total_refunded' => 'Order amount refunded (base currency)',
        'total_canceled' => 'Order amount canceled',
        'base_total_canceled' => 'Order amount canceled (base currency)',
        'shipping_discount_amount' => 'Order shipping discount',
        'base_shipping_discount_amount' => 'Order shipping discount (base currency)',
        'ext_order_id' => 'External order ID',
        'original_increment_id' => 'Original order number',
    ];

    private const CURRENCIES = [
        'order_currency_code' => 'order currency code',
        'base_currency_code' => 'base currency code',
        'store_currency_code' => 'store currency code',
        'global_currency_code' => 'global currency code',
        'base_to_order_rate' => 'base-to-order currency rate',
        'base_to_global_rate' => 'base-to-global currency rate',
        'store_to_base_rate' => 'store-to-base currency rate',
        'store_to_order_rate' => 'store-to-order currency rate',
    ];

    private const TOTALS = [
        'subtotal' => 'subtotal',
        'base_subtotal' => 'subtotal (base currency)',
        'subtotal_incl_tax' => 'subtotal including tax',
        'base_subtotal_incl_tax' => 'subtotal including tax (base currency)',
        'shipping_amount' => 'shipping amount',
        'base_shipping_amount' => 'shipping amount (base currency)',
        'shipping_tax_amount' => 'shipping tax amount',
        'base_shipping_tax_amount' => 'shipping tax amount (base currency)',
        'shipping_incl_tax' => 'shipping amount including tax',
        'base_shipping_incl_tax' => 'shipping amount including tax (base currency)',
        'tax_amount' => 'tax amount',
        'base_tax_amount' => 'tax amount (base currency)',
        'discount_amount' => 'discount amount',
        'base_discount_amount' => 'discount amount (base currency)',
        'discount_tax_compensation_amount' => 'discount tax compensation',
        'base_discount_tax_compensation_amount' => 'discount tax compensation (base currency)',
        'grand_total' => 'grand total',
        'base_grand_total' => 'grand total (base currency)',
    ];

    private const ADDRESS = [
        'prefix' => 'name prefix',
        'firstname' => 'first name',
        'middlename' => 'middle name',
        'lastname' => 'last name',
        'suffix' => 'name suffix',
        'company' => 'company',
        'street' => 'street',
        'city' => 'city',
        'region' => 'region',
        'region_id' => 'region ID',
        'postcode' => 'postal code',
        'country_id' => 'country code',
        'telephone' => 'telephone',
        'fax' => 'fax',
        'email' => 'email',
        'vat_id' => 'VAT ID',
    ];

    private const DOCUMENT = [
        'entity_id' => 'ID',
        'increment_id' => 'number',
        'created_at' => 'created at (UTC)',
        'updated_at' => 'updated at (UTC)',
        'store_id' => 'store view ID',
        'email_sent' => 'email sent',
    ];

    private const PRODUCT = [
        'sku' => 'SKU',
        'name' => 'name',
        'product_id' => 'product ID',
        'description' => 'description',
        'price' => 'unit price',
        'row_total' => 'line subtotal',
    ];

    private const LINE_AMOUNTS = [
        'base_price' => 'unit price (base currency)',
        'price_incl_tax' => 'unit price including tax',
        'base_price_incl_tax' => 'unit price including tax (base currency)',
        'base_row_total' => 'line subtotal (base currency)',
        'row_total_incl_tax' => 'line subtotal including tax',
        'base_row_total_incl_tax' => 'line subtotal including tax (base currency)',
        'tax_amount' => 'tax amount',
        'base_tax_amount' => 'tax amount (base currency)',
        'discount_amount' => 'discount amount',
        'base_discount_amount' => 'discount amount (base currency)',
        'discount_tax_compensation_amount' => 'discount tax compensation',
        'base_discount_tax_compensation_amount' => 'discount tax compensation (base currency)',
    ];

    private const ORDER_ITEM = [
        'item_id' => 'ID',
        'parent_item_id' => 'parent item ID',
        'created_at' => 'created at (UTC)',
        'updated_at' => 'updated at (UTC)',
        'product_type' => 'product type',
        'weight' => 'unit weight',
        'row_weight' => 'line weight',
        'is_virtual' => 'is virtual',
        'qty_ordered' => 'quantity ordered',
        'qty_backordered' => 'quantity backordered',
        'qty_invoiced' => 'quantity invoiced',
        'qty_shipped' => 'quantity shipped',
        'qty_refunded' => 'quantity refunded',
        'qty_canceled' => 'quantity canceled',
        'original_price' => 'original unit price',
        'base_original_price' => 'original unit price (base currency)',
        'tax_percent' => 'tax percentage',
        'discount_percent' => 'discount percentage',
        'amount_refunded' => 'refund amount',
        'base_amount_refunded' => 'refund amount (base currency)',
        'applied_rule_ids' => 'applied sales rule IDs',
        'ext_order_item_id' => 'external item ID',
    ];

    private const DOCUMENT_ITEM = [
        'entity_id' => 'ID',
        'parent_id' => 'document ID',
        'order_item_id' => 'order item ID',
        'qty' => 'quantity',
    ];

    /** @return array<string, string> */
    public function entities(): array
    {
        return [
            'order' => 'Orders',
            'item' => 'Order items',
            'invoice' => 'Invoices',
            'shipment' => 'Shipments',
            'creditmemo' => 'Credit memos',
            'invoice_item' => 'Invoice items',
            'shipment_item' => 'Shipment items',
            'creditmemo_item' => 'Credit memo items',
            'track' => 'Tracking records',
        ];
    }

    /** @return array<string, string> */
    public function fields(string $entity): array
    {
        if (!isset($this->entities()[$entity])) {
            return [];
        }

        $fields = $this->qualify('order', self::ORDER + self::CURRENCIES)
            + $this->qualify('order', self::TOTALS, 'Order ')
            + $this->qualify('shipping', self::ADDRESS, 'Shipping ')
            + $this->qualify('billing', self::ADDRESS, 'Billing ')
            + $this->qualify('payment', ['method' => 'Payment method code'])
            + $this->qualify('store', [
                'store_id' => 'Store view ID',
                'code' => 'Store view code',
                'name' => 'Current store view name',
                'website_id' => 'Website ID',
                'group_id' => 'Store group ID',
            ]);

        $document = match ($entity) {
            'invoice', 'invoice_item' => 'invoice',
            'shipment', 'shipment_item', 'track' => 'shipment',
            'creditmemo', 'creditmemo_item' => 'creditmemo',
            default => null,
        };
        if ($document !== null) {
            $fields += $this->documentFields($document);
        }
        if (in_array($entity, ['item', 'invoice_item', 'shipment_item', 'creditmemo_item'], true)) {
            $fields += $this->qualify('item', self::ORDER_ITEM + self::PRODUCT + self::LINE_AMOUNTS, 'Order item ');
        }

        $fields += match ($entity) {
            'invoice_item', 'creditmemo_item' => $this->qualify(
                $entity,
                self::DOCUMENT_ITEM + self::PRODUCT + self::LINE_AMOUNTS + ['tax_ratio' => 'tax ratio'],
                $entity === 'invoice_item' ? 'Invoice item ' : 'Credit memo item '
            ),
            'shipment_item' => $this->qualify(
                $entity,
                self::DOCUMENT_ITEM + self::PRODUCT + ['weight' => 'unit weight'],
                'Shipment item '
            ),
            'track' => $this->qualify('track', [
                'entity_id' => 'Tracking record ID',
                'parent_id' => 'Tracking record shipment ID',
                'carrier_code' => 'Tracking carrier code',
                'track_number' => 'Tracking number',
                'title' => 'Tracking title',
                'description' => 'Tracking description',
                'weight' => 'Tracked weight',
                'qty' => 'Tracked quantity',
                'created_at' => 'Tracking record created at (UTC)',
                'updated_at' => 'Tracking record updated at (UTC)',
            ]),
            default => [],
        };
        foreach ($this->customFields as $key => $label) {
            if (
                is_string($key) && is_string($label) && $label !== ''
                && preg_match('/^(order|item|invoice|shipment|creditmemo|track|invoice_item|creditmemo_item|shipment_item|billing|shipping)\.([a-z][a-z0-9_]{0,63})$/D', $key, $parts)
                && !preg_match('/password|secret|token|cc_number|card_number|encrypted/', $parts[2])
                && array_filter(array_keys($fields), static fn ($f) => str_starts_with($f, $parts[1] . '.'))
            ) {
                $fields[$key] ??= $label;
            }
        }
        if (isset($fields['item.sku'])) {
            $fields += $this->products->fields();
        }
        return $fields;
    }

    private function documentFields(string $document): array
    {
        return match ($document) {
            'invoice' => $this->qualify('invoice', self::DOCUMENT + self::TOTALS + [
                'state' => 'state code',
                'total_qty' => 'total quantity',
                'discount_description' => 'discount description',
            ], 'Invoice ') + $this->qualify('invoice', self::CURRENCIES, 'Invoice '),
            'shipment' => $this->qualify('shipment', self::DOCUMENT + [
                'total_qty' => 'total quantity',
                'total_weight' => 'total weight',
                'shipment_status' => 'status code',
            ], 'Shipment '),
            'creditmemo' => $this->qualify('creditmemo', self::DOCUMENT + self::TOTALS + [
                'invoice_id' => 'invoice ID',
                'state' => 'state code',
                'creditmemo_status' => 'status code',
                'discount_description' => 'discount description',
                'adjustment' => 'net adjustment',
                'base_adjustment' => 'net adjustment (base currency)',
                'adjustment_positive' => 'adjustment refund',
                'base_adjustment_positive' => 'adjustment refund (base currency)',
                'adjustment_negative' => 'adjustment fee',
                'base_adjustment_negative' => 'adjustment fee (base currency)',
            ], 'Credit memo ') + $this->qualify('creditmemo', self::CURRENCIES, 'Credit memo '),
            default => throw new \InvalidArgumentException('Unknown sales document.'),
        };
    }

    private function qualify(string $namespace, array $fields, string $labelPrefix = ''): array
    {
        $result = [];
        foreach ($fields as $column => $label) {
            $result[$namespace . '.' . $column] = ucfirst($labelPrefix . $label);
        }

        return $result;
    }
}
