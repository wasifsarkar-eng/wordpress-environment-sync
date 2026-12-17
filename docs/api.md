# API contract — protocol 1

All routes are relative to `/wp-json/wes/v1/`. Plain permalinks and subdirectory installs are supported through `https://host/wordpress/?rest_route=%2Fwes%2Fv1%2Fconnect`. Do not redirect API requests between HTTP/HTTPS, hostnames, or paths; configure the exact canonical `site_url()`.

## Remote discovery

`POST /status` and `POST /connect` require HTTPS, `Content-Type: application/json`, and the exact body `{}`. No query parameters other than the routing `rest_route` parameter are accepted. Files, fields projection, JSONP, embed parameters, method overrides, and oversized bodies are rejected by the route's protocol validation. No anonymous status endpoint exists.

Required headers:

| Header | Value |
| --- | --- |
| `X-WES-Audience` | Receiver's exact canonical WordPress installation URL, no trailing slash |
| `X-WES-Project` | Shared `wes_` + 32 hexadecimal character project ID |
| `X-WES-Source-Site` | Credential-bound initiating `site_` ID |
| `X-WES-Source-Environment` | Credential-bound `local`, `staging`, or `production` |
| `X-WES-Target-Site` | Receiver's unique `site_` ID |
| `X-WES-Target-Environment` | Receiver's current environment |
| `X-WES-Key` | Public credential ID: `key_` + 32 hexadecimal characters |
| `X-WES-Timestamp` | Unix seconds, decimal; maximum ±90 seconds |
| `X-WES-Nonce` | 16 cryptographic random bytes encoded as 32 lowercase hexadecimal characters |
| `X-WES-Signature` | Lowercase HMAC-SHA256 hex digest over the canonical request |

Canonical request, joined with literal LF (`\n`), with **no final LF**:

```text
WES1
POST
/wes/v1/connect
<audience>
<project>
<source-site>
<source-environment>
<target-site>
<target-environment>
<key-id>
<timestamp>
<nonce>
<lowercase SHA-256 hex of exact raw body>
```

Decode the private file's base64 secret to 32 raw bytes before HMAC. Never transmit the secret. New attempts require a new nonce and timestamp. Nonces remain in a unique database index for at least 240 seconds after acceptance, covering future timestamp skew as well as the acceptance window. Duplicate insertion or database failure denies authentication. Permission callback repeats for the exact same in-process request object reuse the verified result; a new request object does not.

Each key includes `status,connect`, with optional explicitly granted `database_read` and `database_write` scopes, and is bound to its peer Site ID/environment, shared project and receiving local WordPress user. The user must still exist and hold `wes_view`. Revocation, expiry, project changes, an unexpected target environment, site URL drift and incompatible identity deny access. Rate limit: 120 attempts per direct `REMOTE_ADDR` per minute. Forwarded IP headers are not trusted. Deploy behind an additional infrastructure rate limiter when needed.

Success is HTTP 200 with `Cache-Control: no-store, private` and a signed envelope:

```json
{
  "payload": "{\"site_id\":\"site_…\",\"project_id\":\"wes_…\",\"environment\":\"staging\",\"protocol\":\"1\",\"phase\":2,\"deployments_enabled\":false}",
  "signature": "<HMAC hex>"
}
```

The payload string is the exact JSON byte sequence to verify. The actual payload also includes canonical site/home URLs, REST endpoint, WordPress/PHP/plugin versions, database connectivity, HTTPS configuration and UTC server time. The response signature signs `WES1-RESPONSE`, request nonce, and SHA-256(payload), joined by LF with no final LF. Verify the HMAC before parsing or trusting the payload, then compare target site, project, URL, environment and protocol against the saved connection. Extra response fields are not persisted.

Authentication failures return a generic HTTP 401 `wes_unauthorized`. Invalid status retrieval returns HTTP 503. Error bodies contain no keys, SQL, raw remote responses or stack traces. The response does not need a server timestamp because it is bound to the unique nonce of the caller's current request. Use short transport timeouts.

## Local browser API

Local routes require a signed-in WordPress cookie session, `X-WP-Nonce` from `wp_create_nonce('wp_rest')`, and the specified capability. Application-password authentication without this nonce is intentionally insufficient. A remote HMAC credential never creates a session or grants local route access.

| Method / path | Capability | Response |
| --- | --- | --- |
| `GET /admin/status` | `wes_view` | Current installation status |
| `GET /admin/environments` | `wes_manage_connections` | Current user's first 100 connections; safe metadata only |
| `POST /admin/environments/{id}/test` | `wes_manage_connections` | Fresh verified remote status |
| `DELETE /admin/environments/{id}` | `wes_manage_connections` | `{"disconnected":true}` |
| `GET /admin/logs?page=1` | `wes_manage_settings` | 30 audit records, newest first; page bounded to 1–10000 |

Local failures return HTTP 403 for authorization and HTTP 400 for service errors. Browser forms use `admin-post.php`, POST-only handlers, action-specific WordPress nonces, and the same service-level capability checks. Credential creation/import/rotation is available only through these local forms or CLI; there is no REST secret issuance endpoint.

## Database RPC (database protocol 1)

`POST /database` uses the same HMAC headers, nonce rules and signed response envelope, with the canonical route `/wes/v1/database` and the exact raw JSON body. Request bodies are limited to 2 MiB; clients bound responses to 3 MiB. Browser JavaScript never sends these credentials or row payloads.

| Operation | Scope | Required JSON fields besides `operation` |
| --- | --- | --- |
| `export` | `database_read` | `id`, `mode`, `tables` |
| `export_status` | `database_read` | `id` |
| `chunk` | `database_read` | `id`, `table`, `sequence` |
| `plan` | `database_write` | `manifest` |
| `import` | `database_write` | `id`, `manifest`, `hash`, `confirmation`, `quiescent` |
| `receive` | `database_write` | `id`, `table`, `sequence`, `payload`, `checksum` |
| `finish` | `database_write` | `id` |
| `import_status` | `database_write` | `id` |

IDs are `db_` plus 32 lowercase hexadecimal characters. Export/import creation is idempotent only for the same owner credential and parameters. Every subsequent remote operation checks exact credential ownership. `mode` is content/configuration/selected, and table/sequence numbers are zero-based. Chunk payload is an exact JSON string of ordered column maps with base64 values or null; SHA-256 covers its raw bytes. Rows are never executable SQL. Unknown/mismatched/out-of-order chunks are refused; an identical acknowledged chunk can be repeated safely.

A ready export includes format, source identity, prefix, excluded-user policy, encoded byte count and table descriptors/counts/digests. The destination validates compatible local schemas, route, project, source binding, capabilities and storage before producing a hash-bound plan. Import requires its current hash, exact `IMPORT DATABASE`, and boolean `quiescent=true`. Source/destination URL and option rules are in the plan. Production writes are refused regardless of credential/capability.

Status results contain safe metadata and optional error text; export manifests appear only when ready. Authenticated service refusal returns HTTP 200 with a signed payload containing `error` and no job state. Authentication failure remains HTTP 401. The client verifies the envelope before parsing and does not persist arbitrary peer error text. Destination maintenance can return WordPress HTTP 503 before REST initializes.

`POST /admin/database/jobs/{id}/step` requires local session, REST nonce, `wes_view`, and job ownership; administrators with settings and connection capabilities can also inspect incoming jobs. It advances a bounded worker batch and returns a safe summary, never row data. Prepare/approve/cancel/resume/restore/recover and option-rule forms use action-specific admin POST nonces and matching capabilities. Restore and recovery are destination-local operations, not remote RPC commands.

## Planned file/production API

`/manifest`, `/export`, `/import`, `/transfer`, `/transfer/status`, `/backup`, `/rollback`, `/lock`, and `/unlock` are reserved designs, not registered endpoints. These names are not aliases for the implemented database RPC. Future file/production versions must introduce their own scoped plans, ownership, idempotency and safety checks. Phase 1 discovery credentials must never automatically gain write authority when upgrading.
