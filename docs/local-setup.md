# Local workstation setup — 0.2.5

For two Local sites, keep the initiating installation configured as `local` and use `staging` for the receiving test site's WordPress environment. Both remain physically on the workstation. Use distinct Site IDs, one Project ID, matching plugin releases and HTTPS URLs.

Explicitly opt in on the Local initiator's private wp-config.php, before WordPress loads:

```php
define( 'WES_LOCAL_HTTPS_CERTIFICATES', array(
    'client-site.local' => 'C:/absolute/Local/router/certs/client-site.local.crt',
) );
```

Provide the actual trusted Local certificate file. The PHP cURL extension is required. Only listed `.local` hosts are eligible; transport pins the connection to `127.0.0.1:443`, disables proxies/redirects and verifies the peer certificate and hostname. Response size/time limits, HMAC verification, scopes and replay checks still apply. The opt-in does nothing when the initiating environment is Staging or Production. The receiver's inbound HTTPS requirements do not change. See [libcurl certificate verification](https://curl.se/libcurl/c/CURLOPT_SSL_VERIFYHOST.html).

Pair using the existing private credential workflow. Read scope permits Pull; write scope permits Push into the staged receiver. No content is copied during pairing. Choose direction and tables explicitly before approving a transfer.

For this workspace the setup helper creates a private folder under the current user's LocalAppData/WES, backs up both wp-config files and the receiving plugin, exchanges the credential privately, and removes the exchange file after successful verification. It then registers `WES-Local-Sync-e249546c`, running every minute while this Windows user is logged in. Its private worker processes only WES database jobs for these two fixed site paths. Both sites must be running in Local. The latest worker result is stored beside the private worker; stop the task in Task Scheduler when finished using these sites.

On cPanel, install the same plugin ZIP but do not copy Local's wp-config, certificate allowlist, private credentials or Windows worker. Configure the cPanel staging installation with its own HTTPS URL, `staging` environment, unique Site ID, shared Project ID, newly issued credential and a host-supported cron invoking wp-cron.php. Check the actual PHP executable, database version, DDL privileges and quota before transferring. Public HTTPS pairing uses the normal WordPress HTTP transport. Production database writes and file synchronization remain unavailable in this milestone.
