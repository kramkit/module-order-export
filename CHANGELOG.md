# Release notes

## 1.3.0

- Adds Google Drive and Dropbox delivery with server-managed OAuth credentials, bounded uploads and remote file checks.
- Adds two order history recipes and a second collection level for invoices, shipments, credit memos, lines and tracking records.
- Adds eight text encodings for CSV, TSV and TXT with a decoded preview, strict loss checks and per-part manifest information.
- Adds optional actions after delivery with separate permissions, an impact estimate, per-order receipts, independent recovery and operational alerts. Native operations support private notes, a status in the current state, offline invoicing and single-source shipments.
- Adds failure, recovery, native Sales and large-volume hierarchy tests. Existing profiles keep UTF-8 output and have no order actions. No new database tables or columns are required. Refresh role permissions, generated code and Admin assets during deployment. New Composer requirements include iconv and the Magento inventory API packages.

## 1.2.0

- Adds full-part Twig and XSLT templates, two recipes, mapped-field insertion, guarded rendering, text preview and sample downloads.
- Adds up to four concurrent encoders for large standard files and concurrent document rendering for split template exports. The default stays at one writer.
- Resolves current catalog attributes against the applied Content Staging version. Rejects ambiguous or unavailable versions and keeps purchase snapshots independent.
- Adds template-aware change detection and tests for parallel consistency, failure cleanup, compatibility and staged product data.
- Requires Twig 3.32.1 or later in the 3.x series, phpseclib 3.0.60 or later in the 3.x series, PHP DOM and XSL. Existing profiles require no schema migration.

## 1.1.0

- Adds five recipes and fixed-width text. JSON, JSONL and XML can group related records under orders, invoices, shipments and refunds.
- Adds store-aware product attributes, purchased option summaries, field combinations and configurable file names.
- Introduces mandatory store scope when selected, grouped conditions and independent filters for related records.
- Adds recipe search, downloadable samples, revision comparison, order-number selection, scoped repeat delivery and an optional history column in Orders.
- Adds queue health in Admin and CLI, optional failure emails, grouped event runs and configurable query page sizes.
- Buffers file writes and prepares mapping steps once per export. Existing flat profiles and delivery marks remain usable.

## 1.0.0

- Introduces a Sales workspace with 11 recipes, nine row sources, 299 distinct built-in field keys and nine export formats.
- Adds versioned profiles, ordered mappings, field coverage, currency controls, selection from Orders, CLI operations and restricted REST endpoints.
- Supports private files, HTTPS, SFTP, Amazon S3 and email, optional ZIP partitions with a manifest, and recovery of unconfirmed transfers.
- Adds manual, scheduled and event triggers with per-profile delivery tracking for all, new or changed records.

See [verification notes](docs/Verification.md) for environments and limits.
