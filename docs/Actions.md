# Actions after delivery

Use these settings only when delivery is the business event that should trigger the change. Start with a disabled order profile and an internal note on a disposable test order. Even the private archive counts as a successful delivery. Acceptance by a remote transport does not establish that the receiver imported the order.

## Set up a controlled run

1. Choose **Order** as the source, select specific store views and add conditions that define the eligible orders. A recent date range and a payment method filter can narrow the initial run.
2. Open **After delivery** under **File & delivery**. Enable only the operations your workflow requires. The new Order Export actions permission and the matching Sales permissions are required.
3. Preview a small selection and choose **Check up to 10,000 rows**. The report counts first-time action candidates and orders already processed for this profile. A partial audit covers only the checked rows. Execution checks each current order in Magento. The audit cannot predict a future stock change.
4. Save and confirm the warning. Run against one eligible test order. In **Runs**, verify the destination and file. Check the order history, invoice, shipment and source stock as appropriate before turning on a schedule or event trigger.

**Actions apply to the entire matching order.** A filtered related collection, custom document layout or omitted template row does not limit fulfillment quantities. Preview, sample and audit operations never send the file or apply order actions. An enabled local profile can also change orders. A duplicate or imported definition resets actions, uses the private archive and starts disabled.

## What changes in Magento

| Setting | Behavior | Sales permission |
| --- | --- | --- |
| Create an invoice | Uses the Magento invoice service for remaining quantities. Limited to offline methods without a pending transaction or payment gateway. Magento can mark the invoice paid. Only enable this after confirming offline payment. | Invoice |
| Create a shipment | Uses Magento shipment creation for remaining physical quantities. Requires Inventory Shipping and a single enabled source assigned to the website stock. Magento deducts inventory. Use only after the actual dispatch is authorized. | Ship |
| Order status | Selects a status assigned to the state that exists after the document operations. An incompatible choice pauses processing. Leave blank to keep Magento's resulting status. | Edit |
| Internal note | Adds a private order history entry with the run ID. The note can be used alone. Plain text, up to 500 characters. | Comment |

The module does not request online capture, send customer notifications, create refunds, purchase shipping labels or split a shipment across multiple sources. Magento extensions can have their own external side effects. Test those integrations separately. See the Adobe Commerce documentation for [invoices](https://developer.adobe.com/commerce/webapi/rest/tutorials/orders/order-create-invoice) and [shipments](https://developer.adobe.com/commerce/webapi/rest/tutorials/orders/order-create-shipment).

## Recover without resending

After confirmed delivery, the run stores delivery marks before any order actions. In a separate phase, the worker takes up to 25 orders per pass and checks a ten-second budget between orders. Magento sales and the export tables must share one transactional connection. The worker locks each order and verifies store scope, selection conditions and the exported values again. An unmapped field can change without altering this comparison.

Each order's database changes and action receipt commit together. One profile applies its configured group of actions at most once to an order, including across saved revisions and explicit repeats. Adding a new action to that profile will leave orders with existing action receipts untouched. The receipt persists after local file expiry. A separate profile has its own receipts. A sales change originating from the processing profile does not enqueue that same profile again. Other subscribed profiles still receive Magento events.

- **Order actions pending** means the file has been delivered. Allow cron to continue or choose **Process order actions**.
- **Order actions failed** pauses later runs of this profile. Check the reported order and the actual documents, payment and stock. Earlier committed orders remain processed. **Retry order actions** resumes unfinished orders without another transmission. A database rollback cannot retract a third-party call made by another extension.
- **Skip remaining actions** finalizes this run with its delivery marks intact. A later matching export can apply actions to orders without a receipt. A changed or disabled profile stops pending work at the next batch. Review the order and skip the obsolete batch before scheduling a replacement.
- **Held** means that delivery is unresolved. Reconcile with the receiver first. **Confirm receipt** can start the configured actions immediately.
