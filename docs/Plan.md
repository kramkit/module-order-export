# Order Export implementation plan

1. Make row granularity a first-class choice. Cover orders, lines, invoices, shipments, credit memos, document lines and tracking. Read the necessary data by primary key in bounded pages. Keep restricted payment details outside the field catalog.
2. Build reusable recipes for operations, fulfillment, accounting and analysis. Support ordered columns, identity-preserving text, field transformations, required values, typed file options and a sample that uses the same mapping as production.
3. Give each saved edit an immutable revision. Enqueue a reference to that revision, record the actor and selection, and serialize processing per profile. Run on demand, from a grid selection, after sales changes or on a schedule.
4. Publish finished files privately, with optional partitioning and a checksum manifest. Compare delivered row IDs and mapped values separately per profile and entity. Stop on ambiguous delivery and give operators an explicit recovery choice.
5. Provide an accessible Sales workspace, distinct role permissions, a command line interface, status history, retention and operating instructions.
6. Add related collections, current catalog fields, purchased options, grouped rules and reusable file and column patterns. Preserve old profile defaults and flat delivery history.
7. Monitor the queue, compare drafts, check real sample files and repeat selected deliveries without clearing the baseline.
8. Measure file writing separately from the end-to-end private export. Test batch processing and rollback on repeatable generated data.
9. Validate custom document templates against synthetic inputs. Preview real samples, isolate rendering and keep partial artifacts private.
10. Pin the applied catalog version for the duration of a read. Match public product IDs to version-specific attribute rows.
11. Parallelize encoding in bounded blocks, preserve input order, verify spreadsheet contents and test recovery after partial failure.
12. Preserve two levels of document relationships, check encoding fidelity and reconcile cloud transfers against provider metadata.
13. Gate order operations separately and test transactional recovery without repeating a delivery. Exercise the native offline sales flow on disposable fixtures.
14. Verify against Magento, parse every writer format, exercise failed and repeated runs, check changes in a browser where available, validate the archive and document any untested boundaries.
