# Server configuration

For database synchronization in 0.2.4, reliable external cron is required during maintenance, along with MySQL 8.0+ / MariaDB 10.6.1+, compatible InnoDB schemas, DDL privileges and capacity for retained restore tables. See [database prerequisites and cron setup](database-sync.md). Changing the encryption key also invalidates encrypted export chunks; prepare new exports after a key change.

## HTTPS and proxies

Set the WordPress installation URL to its canonical HTTPS address. Use a valid publicly trusted certificate; never disable `sslverify`. Connections use port 443, no redirects, a 15-second timeout and a 32 KB maximum response. PHP must resolve a public IPv4 address for the receiver. IPv6-only/private-network receivers are unsupported in this release.

Forward all `X-WES-*` headers through Apache, Nginx, Cloudflare and other reverse proxies. Exclude authenticated discovery responses from caches. The normal WordPress front controller must serve `/?rest_route=/wes/v1/connect`; a proxy must not silently remove its router argument or alter the body.

WordPress `is_ssl()` must reflect the trusted external connection. If TLS terminates at a proxy, configure HTTPS detection at the web-server/trusted proxy boundary. Do not blindly trust arbitrary client `X-Forwarded-Proto` or `X-Forwarded-For` headers in PHP. Keep origin access restricted to the trusted proxy when appropriate. Rate limits use direct `REMOTE_ADDR`, so multiple clients behind one proxy can share a bucket; use your proxy's own per-client rate limiting as well.

Outbound requests use WordPress safe HTTP validation plus explicit rejection of private/reserved IPv4 resolutions. As with the WordPress HTTP API generally, DNS validation and connection are separate operations; use outbound network policy to prevent internal-service access if untrusted parties can control destination DNS. TLS certificate checks stay enabled. No deployment secrets are sent in query strings.

## Private credential storage

Create a directory outside **every** served document root, readable/writable only by the relevant PHP service account and trusted operators. On Unix use directory mode 0700 and file mode 0600. On Windows configure the directory's NTFS ACL for the PHP service account and intended administrator; Unix `chmod` does not establish Windows ACL isolation. Avoid shared temporary directories on multi-tenant hosts.

The plugin rejects locations inside its known WordPress root, wp-content and current HTTP document root. CLI cannot discover unrelated virtual-host aliases; operators must ensure the chosen private path is not served by another site. Files are created exclusively and cannot overwrite an existing file. Import files are bounded to 16 KB. Symbolic-link files and stream-wrapper paths are rejected. Transfer exchange files using SFTP/private file management, then remove them after import. No token is put in a browser download or REST response.

No archive/storage directory exists in this phase. Later archive and backup storage must fail closed unless it is genuinely private on Apache and Nginx. An `.htaccess` file alone does not protect Nginx.

## Encryption keys

Default key derivation uses `hash_hkdf('sha256', wp_salt('auth') . wp_salt('secure_auth'), 32, 'wes-secret-storage-v1')`. Encryption is AES-256-GCM with fresh 12-byte nonces, 16-byte tags and record-specific associated data. Credential and connection records cannot swap encrypted envelopes.

For independent key management, define `WES_ENCRYPTION_KEY` as the base64 encoding of 32 cryptographically random bytes in private server configuration. Provision it using your organization's secret manager; never put the key in the database, browser, logs, shared project repository or transferred site files. Keep it stable and back it up separately. This release has no bulk key-rotation migration: if you change the key or salts, revoke/reissue inbound credentials and reimport outbound credentials.

## Database and scheduled cleanup

The normal WordPress database user needs CREATE/ALTER/INDEX during install/upgrade and SELECT/INSERT/UPDATE/DELETE during runtime. Replay protection relies on a unique primary key and database writes. Read-only replicas must not handle these writes. Authentication fails if nonce persistence or audit logging fails.

Hourly `wes_housekeeping` removes expired nonce/rate rows (up to 5000 of each) and expired activity logs (up to 1000), honoring 7–365-day log retention. Use reliable system cron to trigger WordPress cron on low-traffic sites. Clock synchronization via NTP is required; the protocol allows at most 90 seconds of skew.

Schema identity, credentials, connection records and future deployment state must be protected from all content/database synchronization. Back up the WES database records together with their independent server-side encryption key when disaster recovery is needed.
