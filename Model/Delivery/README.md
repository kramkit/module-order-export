# Server-configured delivery

Define destinations only in Magento's `app/etc/env.php`. Administrators select an alias. Keep this file private. The private archive remains available as `local`. Delivery failures expose only a generic error.

```php
'kramkit_order_export' => [
    // Optional operational alerts. Omit this key to disable alert emails.
    'alerts' => [
        'from' => 'exports@example.com',
        'to' => 'operations@example.com',
    ],
    'destinations' => [
        'warehouse' => [
            'label' => 'Warehouse endpoint',
            'type' => 'https',
            'url' => 'https://warehouse.example.com/import',
            'bearer_token' => 'server-provided-token', // optional
            'hmac_secret' => 'server-provided-secret', // optional
        ],
        'email' => [
            'label' => 'Email recipient',
            'type' => 'email',
            'from' => 'exports@example.com',
            'to' => 'orders@example.com',
        ],
        'archive' => [
            'label' => 'Private S3 archive',
            'type' => 's3',
            'bucket' => 'private-export-bucket',
            'region' => 'us-east-1',
            'prefix' => 'order-exports', // optional
        ],
        'partner' => [
            'label' => 'Partner SFTP',
            'type' => 'sftp',
            'host' => 'sftp.example.com',
            'port' => 22,
            'username' => 'export',
            'private_key' => 'replace-with-private-key-contents',
            'passphrase' => 'server-provided-passphrase', // optional
            'host_key_sha256' => 'SHA256:replace-with-verified-host-key-fingerprint',
            'directory' => '/incoming',
        ],
        'drive' => [
            'label' => 'Google Drive',
            'type' => 'google_drive',
            'folder_id' => 'replace-with-drive-folder-id',
            // 'shared_drive_id' => 'replace-with-shared-drive-id',
            'client_id' => 'server-provided-client-id',
            'client_secret' => 'example-secret',
            'refresh_token' => 'server-provided-refresh-token',
        ],
        'dropbox' => [
            'label' => 'Dropbox',
            'type' => 'dropbox',
            'directory' => '/Order Exports',
            'client_id' => 'server-provided-app-key',
            'client_secret' => 'example-secret',
            'refresh_token' => 'server-provided-refresh-token',
        ],
    ],
],
```

HTTPS sends a streamed binary POST, verifies TLS and rejects redirects. `Idempotency-Key` is `order-export-<job ID>`. The receiver must implement deduplication. If configured, `X-Content-HMAC-SHA256` contains the lowercase hex HMAC-SHA256 of the file bytes. Provision the host key fingerprint through a trusted independent channel. SFTP requires phpseclib v3, uploads to a random temporary name in the destination directory and renames it after upload. The server must support same-directory rename. A remote server controls replacement behavior for existing names. HTTPS requires PHP curl and openssl. S3 uses the AWS SDK default credential provider chain and requires the SDK for PHP, `s3:PutObject` and `s3:GetObject` permissions. Use a private bucket with public access blocked and a bucket policy that prevents public reads. Objects use the bucket's default private access, AES256 server-side encryption, SHA-256 checksum and metadata. The key is `<prefix>/<job ID>/<download name>`. Conditional creation prevents overwrites. On a conflict, a retry succeeds only when the existing object's size, SHA-256 metadata, and encryption match. Do not grant untrusted principals permission to modify objects or metadata in this prefix. Keep the source file stable throughout delivery.

The optional `alerts` configuration applies across profiles. After a run enters failed, held or action-failed state, the worker attempts to notify the configured address through Magento mail. Alerts include the run ID and recovery guidance, without an attachment, customer fields, profile text or remote responses. A failed alert is logged and leaves the delivery outcome unchanged. There is no separate retry queue for alerts. Set up CLI health monitoring for delayed jobs or mail outages.

Email uses Magento 2.4.9 native mail transport and its Symfony MIME stack. The server-defined sender and recipient must be single valid email addresses. Attachments are limited to 5 MiB before encoding. Configure the mail server to accept the larger encoded message. A retry after an uncertain transport result may send a duplicate.

## Google Drive and Dropbox

Create a dedicated private destination folder for each Magento installation and give the authorized cloud user write access. Both providers use `<job ID>-<download name>` inside the configured folder. Folder sharing and retention follow your provider settings. Keep the alias pointed at the same provider account and folder until all runs using it are resolved. Magento keeps exports in its private archive according to the profile's retention policy.

Enable the Drive API for your OAuth client and authorize offline access. Set `folder_id` to the actual destination folder ID. For folders in shared drives, also set `shared_drive_id`. With the `drive.file` scope, the OAuth app must have access to the folder, for example through Google Picker using that client or by creating the folder with that client. The app can search only files visible to its grant. See [Drive scopes](https://developers.google.com/workspace/drive/api/guides/api-specific-auth) and [Google offline access](https://developers.google.com/identity/protocols/oauth2/web-server#offline).

For Dropbox, provision a user-linked app with `files.content.write` and `files.metadata.read` and authorize with `token_access_type=offline`. Use a folder path relative to the app's Dropbox root. For App Folder access, `/` selects the app folder itself. The folder must already exist. See [Dropbox OAuth](https://docs.dropboxapi.com/dropbox-api/docs/oauth) and [Dropbox file access](https://docs.dropboxapi.com/dropbox-api/docs/file-access).

Either destination can use a fixed `access_token` in place of all three refresh credentials, for example during an integration check. Refresh mode obtains an access token in memory and requests a fresh one if the provider rejects it with HTTP 401. Keep secrets in `app/etc/env.php`. PHP curl verifies TLS and uses fixed provider endpoints without following redirects.

Drive creates files under a provider-issued ID saved beside the private artifact. Keep the reservation with the artifact across retries and on shared archive storage when workers run on multiple hosts. Archive cleanup removes the reservation with the artifact. Drive checks visible names before reserving an ID and reconciles uncertain delivery by that ID, folder, file name, size and provider checksum. Drive allows duplicate names, so keep this folder dedicated to this installation. The same reserved ID is reused on every attempt. See [Drive resumable uploads and pre-generated IDs](https://developers.google.com/workspace/drive/api/guides/manage-uploads).

Dropbox creates the target path with strict conflict handling. A matching existing file is accepted when the provider path, size and content hash match. A path occupied by a folder or different file causes delivery to remain unconfirmed. See [Dropbox upload sessions](https://docs.dropboxapi.com/dropbox-api/api-reference/user-endpoints/files/upload-session-finish) and [Dropbox content hashes](https://docs.dropboxapi.com/dropbox-api/docs/technical-reference/content-hash).

Uploads use at most 4 MiB of file data per request and observe provider file size limits, quotas and session behavior. A run stays held when delivery cannot be verified. Resolve the cause and use the run's existing retry action to send the same retained artifact.
