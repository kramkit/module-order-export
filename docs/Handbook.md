# Merchant handbook

## Pick the right record

Choose the level at which the receiver will create a record. A single order can produce many invoices, packages or refunds. The row source controls both the output count and the unit of delivery tracking.

| One row per | Useful for | Fields in test catalog |
| --- | --- | ---: |
| Order | Sales ledger, address list or market totals | 106 |
| Order item | Picking and product reporting | 170 |
| Invoice | Accounting and settlement | 141 |
| Shipment | Dispatch register | 115 |
| Credit memo | Refund reconciliation | 148 |
| Invoice item | Invoiced SKU detail | 228 |
| Shipment item | Contents of each shipment | 190 |
| Credit memo item | Refunded products | 235 |
| Tracking record | Carrier and tracking feeds | 125 |

The test installation offered 323 distinct qualified keys. The exact count depends on your catalog attributes and configured fields. Fields shared by several sources appear in each applicable list. Order fields include transaction-time customer information. The store code and current store name come from today's store record. The original store name is available separately. Shipping and billing use the addresses on the order. The payment field exposes the first recorded payment method code, ordered by payment ID. There are no card details or raw gateway payloads.

An order total repeats on every line of an item export. Use document sources to add financial totals. Use line-level amounts for product reports. A credit memo records a refund. It does not prove that a physical item arrived at a warehouse.

## Build a profile

Choose **New profile**, then a recipe. Change the profile name at the top. **One row per** switches the source. When fields would disappear, review the prompt before accepting the change. The old revision remains available after you save.

Search by plain field name or its qualified key. Select a result to append it. Use the drag handle or the arrow buttons to reorder columns. Set a distinct heading for every column. Up to 200 columns and 32 conditions are supported per source, including the related source. Choose the options button on a row to add a fallback, prefix, suffix or required check. A star identifies required columns.

A constant field uses its fallback as its value. Set its heading to the receiver's expected name. A typical example is a fixed warehouse code such as `WH-03`. Order number, invoice number and SKU are text. Spreadsheet writers preserve leading zeros.

**Combine fields** creates one column from literal text and up to 16 tokens. Choose **Append a field** to add another value. For example, use `{{order.increment_id}}-{{item.sku}}` on order items. Only fields offered for the current source are available. Missing fields become empty strings. The transform and required check apply to the combined result. Literal punctuation can keep it nonempty, so validate individual inputs separately if they are essential.

### Related records

For one record per document with a collection inside, start with **Order packets**, **Invoice with lines** or **Shipment tracking feed**. In **Related records**, choose a collection and set its key. XML also has a child element name. Use JSON, JSONL, XML, Twig or XSLT.

| Parent | One supported collection per parent |
| --- | --- |
| Order | Order items, invoices, shipments, credit memos or tracking records |
| Invoice | Invoice items |
| Shipment | Shipment items or tracking records |
| Credit memo | Credit memo items |

Choose the columns, transforms and conditions for the collection independently. For a carrier feed, attach tracking records and require a nonempty tracking number. Enable **Skip parents without matching related records** to omit shipments still awaiting a number. Otherwise the file includes an empty collection. A required-value error on any included child blocks the export. Document items and tracks are matched by the document ID, including split shipments and partial invoices. A part boundary never divides a parent collection.

For a second level, start with **Order billing history** or **Order tracking history**. Choose the documents to include, then choose the rows beneath each document. Check the matching counts at both levels in the preview and audit.

### Mapping rules

1. Read the selected source value. Null, empty and whitespace-only inputs use the fallback.
2. Apply one transformation. Available choices include trimming, case conversion, collapsing whitespace to one line, keeping digits, local date, ISO 8601, two decimals, cents, masking, last four characters, SHA-256 and exact value replacement.
3. Validate required values before adding the prefix or suffix. An invalid date or decimal also blocks the run. The file stays unpublished if any row fails.
4. Add the prefix and suffix to a nonempty result. In delimited files, the formula guard then applies to values and headings.

**Value map** takes a JSON object with string values. For example, `{"pending":"P","processing":"W","complete":"C"}` preserves other statuses as supplied. Date transformations read UTC database timestamps or dates and convert them using the profile timezone. Two decimals and cents use decimal arithmetic with half cases rounded away from zero. Use original amounts for currencies whose minor unit differs from two decimals. SHA-256 is deterministic and can still be linkable. Omit personal fields whenever possible.

## Set boundaries

**Filters** offers equality, inequality, set inclusion or exclusion, contains, starts with, numerical or date comparisons, empty and nonempty. Use comma-separated values for sets. Sales field string comparisons follow database collation. Contains and starts with treat percent and underscore literally. Inequality on a null value does not match. Use an explicit empty condition when you need nulls. Filter timestamps use UTC.

Use **Store views** for a mandatory scope. An empty selection includes every store. Within each condition group, **Match all** joins rules with AND and **Match any** joins them with OR. Each group must pass. Add up to eight extra groups. For example, match either of two shipping methods in one group and require a minimum order total in another. Store scope, order selection, product-line policy, rolling days and delivery history still apply to the result.

Current product attributes and purchased options are checked after each database page is enriched. Their string comparisons ignore case. Ordered comparisons use decimal arithmetic when both values are decimal numbers. For these fields a missing value is treated as empty text.

The rolling window uses the order creation timestamp, even for invoices or shipments. Zero removes the window. For a monthly invoice journal, select invoices and filter `invoice.created_at` at or after the first day of the month and before the first day of the next month. Keep the order window at zero so late invoices remain eligible.

For product lines, **Top level and standalone** omits children. **Leaf and standalone** omits parent records with child order lines. Both use the original order item hierarchy. Check bundle pricing and configurable SKUs with representative purchases.

### Incremental delivery

| Policy | Effect after the first successful delivery |
| --- | --- |
| All matching rows | Every matching record is eligible on each run. |
| Only rows never delivered | A source ID already delivered by this profile for this entity stays excluded. |
| New or changed values | A source ID becomes eligible when the ordered headings or mapped values differ from the last successful delivery. |

Every successful run updates the baseline, including an all-rows run. The comparison uses the mapped text before file formatting. Changing between standard file formats, or changing the filename, schedule, destination or an unused source field alone keeps the baseline. Switching to or from a custom template, changing its engine or editing its source makes matching records eligible again in changed mode. Changing only the template extension or worker count keeps the baseline. For related records, the comparison includes the collection and child names, ordered child headings and mapped child values. A changed child can make its parent eligible again. Changed mode compares matching rows in pages. It can read a large range even if only a few rows changed. Rows leaving a filter or being deleted do not emit removal records.

For a new recipient, use **Duplicate** to start a separate delivery history and select its destination. To send a one-time backfill, a separate local profile also keeps the production baseline intact.

## Validate before sending

**Preview** shows the first ten matching records, shorter display values and sample blank counts. It never writes a file or delivery mark. **Check up to 10,000 rows** counts invalid rows and missing output values, with examples of the first ten failures. If the check is partial, use the CLI audit on a saved profile to scan the entire matching set. The CLI has no Admin grid selection.

For nested records, expand a row to see its child count and the first three children. The audit counts all included children across the checked parents. **Download sample** creates up to ten matching parent records using the actual writer and full values. It skips ZIP, queueing, destination delivery and delivery marks. A split template sample is limited to the first part or ten rows, whichever is smaller. Keep the downloaded file private. The sample is limited to 2 MiB of JSON-encoded input values and 4 MiB of output.

Order, invoice and credit memo checks total source grand totals by order currency, with four decimal places and separate missing amount counts. These controls are independent of mapped headings and rounding. An empty result can mean that the recipient already has every eligible record.

## Choose a file

| Format | Contract |
| --- | --- |
| CSV, TSV, TXT | UTF-8 by default, eight encodings available. Values are double-quoted when necessary. CRLF records, optional headings and an optional byte order mark for UTF-8 or UTF-16LE. TSV uses a tab. CSV and TXT accept one printable ASCII separator other than a double quote. |
| XLSX, ODS | One sheet with text cells and an optional heading. |
| Excel XML | SpreadsheetML with text cells and an optional heading. |
| Fixed-width text | UTF-8 fields padded with spaces on the left or right to the configured byte width, followed by CRLF. Each column accepts 1–4,096 bytes. Line breaks and oversized values block delivery. |
| JSON | Array of objects using the column headings as keys, with an optional child collection. |
| JSONL | One complete JSON object per line. |
| Twig | Full UTF-8 document with loops and conditions over mapped columns and nested records. |
| XSLT | A complete XSLT 1.0 stylesheet over the mapped records in XML form. |
| XML | Configurable root and row names. A heading unsuitable as a simple element name is emitted as a field element with a name attribute. |

For a custom layout, start with **Packing slips** or **Fulfillment messages**. In **File & delivery**, choose a heading and insert it into the template at the cursor. Select **Render sample output** to inspect plain text or download the exact sample file. The editor displays the first 16 KiB. Changing formats keeps separate draft text while you edit the same profile. Only the chosen format is saved.

The default formula guard prefixes risky cells with an apostrophe in delimited exports. This can affect negative amounts and phone numbers beginning with +. Keep it enabled for files opened in spreadsheets. For a machine feed that needs exact signed values, use JSON or another typed file contract. The spreadsheet outputs use text cells. Test the receiver with the actual file format.

Set a short filename prefix. The default pattern is `{prefix}-{date}-{time}-{run}`. Keep `{run}` to identify the job. Other available tokens are `{profile}`, `{revision}`, `{entity}` and `{format}`. Date and time use UTC in YYYYMMDD and HHMMSS form. Use ASCII letters, digits, hyphens and underscores. Leave the extension and part number to the writer. Allow up to ten digits per identifier within the 140-character limit. **Rows per part** applies to data rows, excluding the heading. Set it to zero for a single file. A positive value produces a ZIP even if the run fits in one part. Each part is a complete file. The ZIP includes `manifest.json` with run ID, profile revision, source, upper ID bound, headings, row counts, part names and SHA-256 values. The maximum is 10,000 parts.

## Run and automate

- **Queue export** captures the saved, enabled revision and any current order selection. Magento cron picks it up. **Process now** runs one job in the Admin request. Use cron or CLI for jobs that may exceed the web timeout.
- In **Sales → Orders**, open **Columns** and enable **Export history**. The link opens retained runs for the selected order. It shows the number of distinct profiles with completed deliveries or **Check receipt** if a transfer is held. A dash means no retained completed or held record. Older delivery baselines may still apply after history expires.
- In **Sales → Orders**, select up to 5,000 orders and choose **Export with KramKit**. The banner shows the count. The profile conditions still apply. The selection applies only to manual preview, checks and queueing. It expires with the Admin session or when another selection replaces it. Use **Clear selection** to return to the whole profile.
- In the editor, **Select order numbers** accepts up to 250 customer-facing order numbers separated by commas or new lines. Keep leading zeros. Missing or ambiguous numbers stop the request. Resolve duplicates by narrowing **Store views**. Use **Include delivered rows once** with explicit numbers or an Orders grid selection to repeat those orders under the current filters. A successful repeat updates those baselines. It leaves other orders and the saved policy untouched.
- The scheduler supports 5-minute, 15-minute and hourly UTC intervals. Daily and weekly schedules use the profile timezone. A due slot is queued once, on the next cron tick in the same interval or eligible day. Entirely missed slots are not backfilled.
- A sales event queues the affected order after an order, invoice, shipment or credit memo save commits. By default each save produces a job. **Group up to 250 changed orders into one queued run** combines distinct order IDs for the same event, profile and revision while the latest job remains queued. Once processing begins, later events can create another job. The order scope includes all matching documents on that order. Use incremental mode for a receiver that needs only new records or mapped changes. A schedule can reconcile missed events.

In **Automation**, start with one **Parallel worker**. For a large XML or ODS file, try three and compare the total runtime on your server. Small jobs may take longer with multiple workers. Template exports use parallelism across files. Choose a part size in **File & delivery** before increasing their worker count.

Under **Automation**, choose 25–2,000 source rows per query. Start with 500. For large catalog attributes or wide documents, reduce the page size and monitor peak memory. Larger batches reduce database round trips. The nested loader collects at most 100 parents at a time and subdivides large groups.

A save creates a new revision. Earlier jobs keep their original definitions, including the destination alias. Edits do not freeze sales records. The worker reads current matching values up to the maximum source ID captured at the start of generation. Concurrent edits can become visible between pages. Disable a profile to stop new triggers, then review and cancel any pending runs that should not proceed.

## Recovery and review

Open **Runs** for one profile or **All runs** across profiles. **Needs attention** shows held deliveries, generation failures and failed order actions. Search by Magento order entity ID to see jobs with file membership for that order. The search uses the internal ID, which can differ from the customer-facing number.

The workspace shows queued and processing runs, unconfirmed deliveries, failures in the last 24 hours and the age of the oldest queued job. **Review runs** appears for a held run, paused order actions, a recent failure or a queue wait of at least 15 minutes. Use **Refresh counts** to update the snapshot. Configure operational email separately on the server.

| State | Operator action |
| --- | --- |
| Queued | Wait for cron, process now or cancel. |
| Building | Wait for the worker. Interrupted builds are marked failed on the next worker pass. |
| Sending | Wait for the destination. An interrupted send enters held state. |
| Order actions pending | File delivered. Wait for cron or process the next group of orders. |
| Order actions failed | File delivered. Review the affected order and retry the actions or skip the remainder for this run. |
| Complete | Check row count, revision, destination and checksum. Download before expiry. |
| Empty | No file was produced. Check the selection, filters and delivery history. |
| Failed | Correct the source or profile and queue a new run. No rows were marked. |
| Held | Reconcile with the recipient. Later jobs for this profile wait for resolution. |
| Cancelled | No new delivery marks were recorded by this run. |

If the receiver confirms that it stored the file, choose **Confirm receipt**. If it did not receive the file, **Retry file** verifies the checksum and sends the original bytes with the same run ID. **Cancel** releases the profile without recording delivery. A remote system may already have accepted the transfer when its response was lost. Review that possibility before retrying or cancelling.

A local success means the private file was produced and verified. A remote success means the configured transport accepted it. Downstream business processing and mailbox receipt require confirmation from the receiver.

Files are retained for 1–365 days, seven by default. Expired files become unavailable for download and retry. A held run still requires a decision after expiry. Completed, cancelled, failed and empty histories without files become eligible for removal after 90 days since their last update. Delivery baselines and saved revisions persist. Include them in retention planning.

In **Revisions**, use **Compare** to inspect earlier settings alongside the current draft. Compare column order, field options, related records and filters before choosing **Load as draft**. Saving it creates another revision. An intervening save by a second administrator requires a reload. **Export JSON** includes the draft settings, filters and constants. Keep this file private. Import and duplication always start disabled on the private archive with all order actions cleared.
