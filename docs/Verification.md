# Verification and operating limits

## Tested environment

Magento Open Source 2.4.9, PHP 8.4.18, developer mode, local MySQL sales fixtures. The module was enabled on the local test installation. Its five tables were applied through the Magento declarative schema engine with the comparison restricted to the module. A separate local module had a pending table creation. No unrelated schema changes were applied. An isolated Magento build passed dependency injection compilation. Both template recipes produced ten-row samples using the compiled configuration. Runtime tests used Twig 3.32.1 and phpseclib 3.0.60.

## Checks

| Area | Evidence |
| --- | --- |
| Sales data | Queries executed with every built-in field selected for each of the nine sources. The initial data set contained 16 orders and 16 order items. |
| Sales documents | Two invoices and two shipments on one order, a credit memo, lines and tracking records verified five nested relationships. All 12 fixture rows were rolled back. |
| Products and groups | Checked store overrides and option labels, ordered snapshots, missing products, suppressed uploads, and mixed sales and product conditions. All 25 rows on an initial source page failed the filter and both later matches were found. A warmed metadata test used six enrichment queries for both one line and 500 repeated lines of the same product. |
| Paging | A test exported 1,201 generated lines across three SQL pages, compared each SKU and Unicode name in order and checked that a second new-only query was empty. Fixture rows were rolled back. |
| Order hierarchy | Checked orders with multiple documents, item and tracking details, independent conditions, missing matches, preview counts and detail-only changes. Verified serial and parallel nested output. |
| Text exchange | Checked chunk boundaries, split archives, byte order marks, sample bytes, converted checksums, formula protection and loss rejection with cleanup. |
| Order actions | A synthetic offline order passed Magento invoice and shipment services, source deduction, private history notes, incompatible status rejection and duplicate document checks. Verified stock and table counts after rollback. A separate 35-order simulation used real commits and a failing action double to check atomic recovery, stale values, event suppression, explicit repeats and skipped actions. |
| Cloud transport | Simulated Google Drive and Dropbox HTTP responses covered refresh, upload chunks, timeouts, offsets, conflicts, identity and checksum verification. No live cloud account was used. |
| Mapping and delivery | Verified required values, sample and audit counts, split files and hashes, tamper rejection, revision snapshots and conflicts, event and schedule queueing, new-only and changed-only behavior, unconfirmed transfers, retry of identical bytes, receipt confirmation and cleanup. |
| New workflows | Verified event deduplication and revision separation, queue age and failure counters, selected repeat, child-only changes, required related matches, composite fields and file patterns. |
| Admin | Verified menu, ACL resources, template rendering, controller responses with test roles, duplicate and missing order numbers, nested and fixed-width sample downloads, download response type and Magento grid selection filtering, merged Orders column configuration, a delivery history link, held state and restricted access. |
| UI | Isolated Chromium exercise with simulated request responses covered selection of a recipe, fields, reordering, options, filters, format, schedule, preview, save, queue, process, history and revision restore at 1,440, 900 and 600 pixels. Follow-up checks at 1,536 and 390 pixels covered recipe search, related records, grouped filters, store selection, blocked blank selection, sample download, fixed widths, composite fields, file patterns, health, processing a queued run, revision comparison and restore. Desktop and phone checks also covered the two template starters, mapped heading insertion, unsupported engines, legacy defaults, worker limits, text-only rendering of markup, sample downloads, saving and history. Follow-up checks at 1,536 and 390 pixels covered encoding selection, nested preview, action warnings and recovery, note-only Sales permissions, impact counts and denied controls. Login CAPTCHA prevented a full signed-in browser test against the Magento site. |
| Files | All ten standard formats passed stand-alone tests. Separate tests exercised the two template engines. CSV tests included an oversized multiline value across buffered writes. Independent LibreOffice checks opened XLSX and ODS with leading zeros and whitespace. |
| Templates | Tested nested data, Unicode, escaping, conditional and sorted output, rejected operations, size limits and line diagnostics. Seven selected orders produced four parts in order for each engine. A late render failure left no artifact, member or mark for the run. |
| Parallel generation | Compared all ten standard writers at 18,000 rows, including headings, byte order marks, nested records, two overlapping processes and cleanup on an invalid later block. XLSX and ODS comparisons used the uncompressed sheet contents. |
| Versioned catalog | A controlled staging service and temporary versioned SQL tables verified boundaries, version stability, public and row IDs, scoped options, overlapping versions and unavailable-version behavior. No licensed Adobe Commerce runtime was available. |
| Transports | Verified loopback HTTPS with TLS, exact bytes, HMAC and idempotency key. A temporary SFTP service verified a pinned host key, private key login, upload and rename. Email, alert and S3 tests used test doubles. The native email attachment was also serialized locally. |
| API | Tested the queue and status service, Magento response serialization and an anonymous HTTP rejection. No live integration token, external recipient or production endpoint was used. |

## Magento volume tests for 1.3.0

Single local runs used one writer and private delivery. Times include queue insertion, Magento reads, mapping, file creation, checksum verification, delivery marks and completion. Fixture creation, independent file verification, rollback, network delivery and order actions are outside the timed interval. PHP allocator peaks exclude MySQL, native library allocations and other processes. These are measurements on one installation.

| Source and format | First run | Unchanged | One detail edited | Peak PHP allocation | First file bytes |
| --- | ---: | ---: | ---: | ---: | ---: |
| 100,000 items on one order, CSV | 2.124 s | 0.732 s | — | 24 MiB | 11,088,953 |
| 100,000 items on one order, XLSX | 4.063 s | 1.308 s | — | 24 MiB | 484,663 |
| 100,000 orders and 300,000 items, JSONL | 3.849 s | 2.852 s | 2.853 s | 26 MiB | 23,500,055 |
| 1,000,000 orders and 3,000,000 items, JSONL | 49.825 s | 32.778 s | 32.178 s | 26 MiB | 246,000,064 |

CSV and XLSX each used eight columns and a value map. JSONL used two order fields and three fields per item. The 100,000-order test used temporary source tables and transactional module tables. The million-order test used temporary source tables and temporary copies of the export tables and indexes. The fixture generated predictable IDs and short SKU strings. The verifier streamed every JSONL record, compared all three children against their parent and checked file length and SHA-256. Unchanged passes produced no file. Changing one SKU exported exactly its parent order with all three items. Changed-only selection still scans the matching records. Wider data, catalog enrichment, database latency, locks and concurrent jobs can increase elapsed time.

## Parallel writer measurements for 1.2.0

A local test generated 100,000 rows with eight columns. The three nested formats also included a collection with zero or two child records. Each trial ran a single writer followed by three encoders. Median elapsed times across three trials include process startup, data transfer, serialization and spreadsheet packaging. A negative time change is faster. The data source was a generator. Database reads, queue processing, delivery and the Admin interface are outside this timing.

| Format | One writer, seconds | Three writers, seconds | Change in elapsed time |
| --- | ---: | ---: | ---: |
| CSV | 0.193 | 0.184 | −4.7% |
| TSV | 0.252 | 0.155 | −38.5% |
| TXT | 0.251 | 0.255 | +1.6% |
| Fixed-width text | 0.586 | 0.325 | −44.5% |
| JSON with children | 0.443 | 0.263 | −40.6% |
| JSONL with children | 0.384 | 0.294 | −23.4% |
| XML with children | 1.003 | 0.481 | −52.0% |
| XLSX | 1.543 | 1.427 | −7.5% |
| ODS | 2.136 | 1.545 | −27.7% |

CSV and TXT were close enough for run-to-run variation to matter. Results vary with CPU availability, storage speed, file layout and row width. The coordinator's PHP peak allocation was at most 6 MiB in this test. Each child has its own memory allocation, which is excluded from that figure. Each pair of outputs had identical content hashes for the data file or worksheet. Excel XML was checked separately at 18,000 rows due to its sheet limit. A small part that fits into one block stays sequential.

## Historical Magento run measurements

The same local Magento installation processed 12,000 synthetic order items with eight output columns, one value map, one selected order and a private destination. Each of three trials per version queued and processed a first run and then a repeat with no source changes. The table shows median wall time in seconds. Both versions used the default page size of 500 and the same changed-row policy.

| Scenario | 1.0.0 | 1.1.0 | 1.1.0 individual trials |
| --- | ---: | ---: | --- |
| CSV first run | 0.317 | 0.238 | 0.244, 0.233, 0.238 |
| XLSX first run | 0.859 | 0.321 | 0.356, 0.321, 0.321 |
| CSV unchanged | 0.079 | 0.074 | 0.078, 0.072, 0.074 |
| XLSX unchanged | 0.113 | 0.109 | 0.108, 0.112, 0.109 |

The first run included queue insertion, reading, mapping, file creation and verification, membership, delivery marks and completion. Fixture creation, Magento bootstrap, independent file parsing and transaction rollback were outside the timer. The PHP allocator peak was 24 MiB for both versions, measured through the artifact checks. Each unchanged run wrote no artifact. Small differences in unchanged runs are within observed variation. These local runs exclude network delivery, concurrent production workloads and database commit latency outside the fixture transaction. They do not predict performance on other stores.

## Historical single-writer measurements for 1.1.0

A local single-process PHP test streamed 100,000 synthetic eight-column rows with a 64 MiB PHP memory limit. Each row contained an identifier, SKU, quantity, decimal value, currency, market, Unicode text and a note. These are isolated writer timings. Magento queries, mapping, the job ledger, network transfer and browser rendering are outside this measurement.

| Format | Seconds | Rows per second | File bytes | PHP peak allocation |
| --- | ---: | ---: | ---: | ---: |
| CSV | 0.176 | 569,632 | 6,739,051 | 2 MiB |
| JSONL | 0.147 | 680,924 | 14,639,000 | 2 MiB |
| XML | 0.494 | 202,247 | 19,839,056 | 2 MiB |
| XLSX | 1.033 | 96,847 | 800,120 | 2 MiB |
| ODS | 1.332 | 75,078 | 973,185 | 2 MiB |

Peak allocation uses PHP's memory counter and omits native library allocations. Throughput varies with storage, data size, compression and concurrent work. Use representative orders and run the complete workflow before choosing a production interval.

## Repeat the checks

Run the following inside the module. Run output checks in a private environment with PHP CLI and the module dependencies installed. The parallel test uses temporary files, two or more processes and no order queries. The source and product tests read existing fixture rows. The revision test requires Node.js.

```sh
php Test/OutputTest.php
php Test/DeliveryTest.php
php Test/CloudDeliveryTest.php
php Test/EncodingTest.php
php Test/DocumentTemplateTest.php /path/to/magento/vendor/autoload.php
php Test/ParallelTest.php /path/to/magento 18000
php Test/ParallelTest.php /path/to/magento 100000
php -d memory_limit=64M Test/Benchmark.php 100000
php Test/SourceTest.php /path/to/magento
php Test/ProductDataTest.php /path/to/magento
node Test/RevisionTest.js
```

The following tests require a disposable Magento installation with this module installed, an empty export workspace, transactional sales tables, at least seven test orders, a product line and an active catalog product. Enable both template engines and access to four local workers for the full suite. Pause other work on that test instance. Disable external order integrations on the isolated installation. The native action test creates an offline fixture sale, requires a stocked simple product in the default source and uses the check/money order payment method. The large hierarchy test requires temporary table privileges and adequate free database and archive space. The tests roll back fixture data, but database sequence numbers may advance. They never require a real external destination.

```sh
php Test/VersionedProductTest.php /path/to/magento --isolated-test
php Test/TemplateWorkflowTest.php /path/to/magento --isolated-test
php Test/DocumentsTest.php /path/to/magento --isolated-test
php Test/PaginationTest.php /path/to/magento --isolated-test
php Test/WorkflowTest.php /path/to/magento --isolated-test
php Test/AdminTest.php /path/to/magento --isolated-test
php Test/AdvancedTest.php /path/to/magento --isolated-test
php Test/EncodingWorkflowTest.php /path/to/magento --isolated-test
php Test/ActionsTest.php /path/to/magento --isolated-test
php Test/SalesActionsTest.php /path/to/magento --isolated-test
php Test/RunBenchmark.php /path/to/magento --isolated-test 100000
php Test/HierarchyBenchmark.php /path/to/magento --isolated-test 100000
php -d memory_limit=96M Test/HierarchyBenchmark.php /path/to/magento --isolated-test 1000000
```

## Acceptance before live use

1. Confirm that the intended roles can perform only the appropriate actions. Verify the Orders grid selection, preview, audit, run, download and revision restore in the signed-in Admin using the deployed theme and language.
2. Start with one test order, then exercise a configurable product, a split shipment and a partial refund. Check address fields on virtual orders, all currency totals and the receiver's delimiter, heading and date contract.
3. Use a test recipient for each destination. Confirm the file checksum and business-level import. Test timeout handling and verify that the operator understands the held state.
4. Confirm cron execution, lock sharing, private archive access and expiration in the deployment. Validate multi-node and remote-storage arrangements separately. A job that begins before the worker time budget expires can run beyond that budget.
5. Confirm that the selected Magento edition, patch level, extensions, database and PHP version match the site's operational requirements. Test each target edition and patch level. On Adobe Commerce, verify a product before and after a scheduled update, including the native applied version service and store-specific labels.

## Bounds

XML, JSON, JSONL, Twig and XSLT support up to two collection levels. The mapper subdivides batches at an estimated 8 MiB of related values. If a single parent exceeds that estimate, use a line-level export. Standard writers can encode blocks concurrently. A custom document is processed as one unit and parallel template generation requires splitting. The module does not execute merchant PHP or create SQL exports. Configured order actions can change orders and inventory after delivery. CSV, TSV and TXT support eight encodings. Other text formats use UTF-8. XLSX permits up to 1,048,576 rows per sheet and Excel XML up to 65,536, including the optional heading. Both reject cells longer than 32,767 UTF-16 units. Choose an appropriate part size. Oversized email files require another transport. Archive expiration is local and does not remove copies stored by the receiver.
