# Integration guide

## Access and boundaries

Grant only the required capabilities under Sales → Operations → KramKit Order Export.

| Permission | Intended use |
| --- | --- |
| View | Open the workspace, inspect profile definitions, health and history. Treat filter values and constants as sensitive. |
| Manage | Save profiles and import definitions. Enabling or saving an enabled profile also requires Run. |
| Run | Queue or process work, cancel, retry or confirm receipt. Grant View for Admin use. |
| Data | Preview sales data, check mapped values and download samples and retained files, including delivered files with pending or failed actions. Grant View for Admin use. |
| Actions | Configure, change or operate profiles with order actions. Also requires the corresponding native Sales permissions and Manage or Run for the requested operation. |
| API | Queue enabled profiles without order actions and retrieve job metadata over the Magento Web API. |

These permissions are module-wide. Store view filters control exported records. They do not create per-user store access restrictions. Use trusted roles and isolated credentials. A user with Manage and Run can route selected data to any server-approved destination. Grant access to profile definitions only to people permitted to see their values. Keep credentials and bearer tokens out of profiles, field names, messages and logs.

Use the same database connection for Magento sales and the export tables. The reader selects allowlisted scalar columns with optional joins and processes records in primary-key order, with a default of 500 and a range of 25–2,000 records per source query. Related records are read in parent batches. Only requested catalog fields and filter dependencies are resolved. The two template engines receive mapped strings and collections. Template designs cannot request other database fields or supply SQL or PHP. File parts use private disk storage. Storage must accommodate temporary spreadsheet XML and the final ZIP. The private archive and saved JSON contain unencrypted business data. Apply filesystem access controls, protected backups and encryption at rest at the infrastructure layer.

Admin, CLI and cron must share the private storage and lock provider. Use the same operating system account for archive operations or an equivalent controlled deployment that preserves access to owner-only files. Configure a separate destination alias per receiving system. Keep alias meanings stable while jobs reference them. The destination configuration is resolved at execution or retry time.

## Profile upgrades

Version 1.3.0 adds no schema changes. Old profile revisions default to UTF-8 with no order actions. Refresh generated dependency injection code, Admin assets and configuration caches. Verify the new role grants. Resolve held jobs before changing a server destination alias. Automatic shipments require Magento Inventory Shipping. Confirm that the order repository supports a fresh read per action in your target Magento version.

Version 1.2 uses the existing export tables. Saved definitions without the new keys still open and run. The defaults are one writer, 500 rows per query, individual event jobs, no extra condition groups, no related collection and no additional store restriction. Existing delivery fingerprints remain valid for unchanged flat mappings. Do not edit historical definitions. Compare the draft and preview before saving an updated revision.

Each new profile can specify `store_ids`, `batch_size`, `event_batch`, `naming`, `groups`, `lines`, `workers`, `document_template`, `template_extension`, `encoding` and `actions`. Each group has a `match` value of `all` or `any` and a list of filters. A related source has its own entity, columns, line policy and rules. A column with `field` set to `@template` uses the approved tokens in `template`. Export a recipe from the CLI to see the normalized structure. API queue requests continue to respect the saved delivery policy.

## Parallel generation

Choose one to four writers per profile. One coordinator reads each source page, maps and checks each record, writes the membership ledger and commits delivery. A standard output part can use several PHP CLI processes for encoding. Each receives projected rows with only the required formatting settings. The coordinator joins the results in submission order, writes one header and footer and finalizes each spreadsheet package. Blocks are bounded by 4,096 rows or about 2 MiB of estimated input. A part fitting one block stays in the coordinator. Individual frames have a 16 MiB input and 64 MiB standard output limit. A particularly wide record can require a single writer.

A template has access to a complete part. Configure a positive part size before selecting multiple workers for Twig or XSLT. Each part uses a separate interpreter. Template and standard worker failures stop publication. The parent removes unfinished output and memberships before recording the failure. A stopped coordinator is recovered by the next worker pass.

The CLI executable needs `proc_open`, `proc_close`, `proc_terminate`, `stream_select` and nonblocking pipes on the coordinating host. The children run without a Magento bootstrap or credentials in their input. The template runtime uses an allowlisted engine, a restricted filesystem path and a 192 MiB PHP memory limit. Budget for simultaneous child processes, native XML library memory, the coordinator, and other running profiles. A per-frame wait limit protects the coordinator. Avoid using the synchronous Admin action to run large exports.

## REST contract

Use an authenticated Magento integration with the Order Export API resource. The example uses order **entity IDs**. The revision is required to reject stale queue requests. A pending job captures a revision, then reads current sales values on execution.

```http
POST /rest/V1/kramkit/order-export/profiles/12/queue
Authorization: Bearer <integration-token>
Content-Type: application/json

{"revision":3,"scope":"selected","orderIds":[101,102]}
```

The response is the numeric job ID. Use `{"revision":3,"scope":"all"}` to queue all eligible records. A selected request without IDs and an all request with IDs are rejected. Each successful POST creates a new run. Check the previous request outcome before submitting again.

```http
GET /rest/V1/kramkit/order-export/runs/84
Authorization: Bearer <integration-token>
```

The response includes `job_id`, `profile_id`, `revision`, `status`, `row_count`, `bytes`, `sha256` and `updated_at`. File contents, destination secrets and the selection are excluded. The API does not expose a public download URL. Use the configured transport or a permitted Admin download.

## Merchant-specific database columns

An integration module can supply additional physical columns through dependency injection. Check the column names against the installed schema and review each field for sensitivity. This example assumes that another installed module already provides both columns.

```xml
<type name="KramKit\OrderExport\Model\Source\Catalog">
    <arguments>
        <argument name="customFields" xsi:type="array">
            <item name="order.fulfillment_reference" xsi:type="string">Fulfillment reference</item>
            <item name="item.pick_zone" xsi:type="string">Warehouse pick zone</item>
        </argument>
    </arguments>
</type>
```

Place the type inside your own module's `etc/di.xml` config element. Refresh compiled configuration and caches, check the field list, and preview the result before enabling a feed. Supported aliases include order, item, billing, shipping, invoice, shipment, creditmemo, their document line aliases and track. Each alias is available only on compatible row sources. Payment extensions and arbitrary joins are excluded. Database columns are distinct from values calculated by a repository plugin or an extension-attribute getter.

## Reliability model

Jobs are serialized per profile. A worker records source membership in batches, finalizes a private file and checks its SHA-256. Delivery and the database are separate systems. Completion updates the last-delivered row index and job state together in a database transaction. An uncertain transfer pauses that profile. Use the original run ID to reconcile the receiver before making a decision.

Order actions are opt-in. The delivery transaction can leave the run in `actions` state. Each order's actions then commit with a separate receipt in the same database. A failed operation moves the run to `action_failed`. It keeps its delivery baseline and blocks later runs for that profile until recovery. The Sales and export connections must be identical. See the actions guide for the operational limits and permissions.
