# Installation and connection setup

Database release 0.2.4: complete this pairing setup, then follow [database setup, server workers and restoration](database-sync.md). Discovery credentials must be explicitly replaced with database-scoped credentials for Push/Pull.

## Prerequisites

WordPress 6.0 or later, PHP 8.1 or later, a supported MySQL/MariaDB server, and PHP OpenSSL supporting AES-256-GCM. Use a single-site installation. The plugin needs normal WordPress table creation/alter privileges during activation and upgrades. No Git, shell, Composer, page builder, or JavaScript build is needed for the admin UI.

The receiving installation needs publicly reachable IPv4 HTTPS on port 443. Private IP, localhost, IPv6-only, alternate-port, HTTP-only and untrusted-certificate receivers are unsupported. An initiating local installation can use an HTTP local URL, because its outbound connection to the remote receiver is HTTPS. It cannot receive remote discovery requests until its own site URL is HTTPS and reachable.

## Install

Copy `wordpress-environment-sync/` to `wp-content/plugins/` or upload the supplied ZIP through Plugins → Add New → Upload Plugin. Activate it. Activation creates five prefixed tables, a Site ID, a Project ID, two optional team roles, explicit administrator capabilities, and an hourly cleanup schedule. It does not change posts, themes, other plugins, users' role assignments, or production data.

Configure the environment explicitly in `wp-config.php` before WordPress's final bootstrap:

```php
define( 'WP_ENVIRONMENT_TYPE', 'local' ); // On your workstation.
```

Use `staging` and `production` on the corresponding servers. Do not overwrite `wp-config.php` when moving content. The plugin reads WordPress's native environment function; `development` maps to Local. WordPress defaults to Production when no recognized environment is configured.

## Pair Local with Staging

1. Open both dashboards and note their Site IDs. Copy one Project ID to the other installation's Settings page. The same project should have one shared Project ID.
2. On Staging, open **Environments → Create a connection credential**. Enter the local Site ID, Local peer environment, a meaningful developer label, and the receiving WordPress user's ID. That user must have `wes_view`.
3. Provide a new absolute private filename, such as `/srv/project-private/wes-wasif-local.json` or `C:\private\wes-wasif-local.json`. Create and permission the directory beforehand. It must be outside every publicly served directory, WordPress, and wp-content. Do not use a shared world-writable directory on a shared host.
4. Click **Create private credential file**. The secret is not printed or sent to the browser. Retrieve that file through SFTP or a private hosting file manager and place it in a private directory on Local.
5. On Local, open **Add an environment**, choose a connection name, and enter the local path to the transferred file. The receiving URL and identities come from the credential; they are not freely editable after pairing.
6. Click **Test connection**. It verifies a fresh signed response, not only an HTTP status code.
7. Remove both exchange copies using your private file manager after successful import. The plugin retains only encrypted credentials in its database.

Repeat for each developer. Outbound credentials are owned by the signed-in WordPress user who imports them; another user cannot reuse them. Grant `wes_manage_connections` to developers who need to manage their own discovery connections, or use the Lead Developer role. The default Developer role cannot administer credentials or settings.

On the receiving site, **Regenerate token** writes a new private file and revokes the old key. Reimport the new file on the initiator; the existing connection for that peer and user is updated. **Disconnect** removes an outbound credential locally. To revoke access itself, also use **Revoke access** on the receiver.

## WP-CLI alternative

All commands require `--user=<authorized-local-user>`; CLI shell access does not silently bypass application capabilities. Secrets are not accepted as command-line arguments or printed.

```sh
wp wes status --user=admin
wp wes project set wes_0123456789abcdef0123456789abcdef --user=admin

# On Staging, with the actual Local Site ID:
wp wes credentials issue --label="Wasif Local" --peer=site_0123456789abcdef0123456789abcdef --environment=local --output=/srv/private/wes-local.json --days=30 --user=admin

# Move the private file securely; then on Local:
wp wes connection import /private/wes-local.json --name="Project Staging" --user=admin
wp wes environments --user=admin
wp wes connection test 1 --user=admin

wp wes credentials list --user=admin
wp wes credentials rotate key_0123456789abcdef0123456789abcdef --output=/srv/private/wes-local-new.json --user=admin
wp wes credentials revoke key_0123456789abcdef0123456789abcdef --user=admin
wp wes connection disconnect 1 --user=admin
wp wes logs --page=1 --user=admin
```

IDs in these commands illustrate the format; replace them with your actual generated IDs. Top-level deployment commands are not implemented. Database commands are under `wp wes database`; see [database CLI examples](database-sync.md).

## Clones and URL moves

Do not clone active credentials into another environment. A changed installation URL causes authentication to stop. Use **Settings → Reset a cloned or moved installation**, type `RESET IDENTITY`, and reconnect all peers. The reset creates a new Site ID, revokes issued keys and removes connections while preserving the Project ID. Revoke credentials for the old peer on other receivers too. Identical-URL clones behind changed DNS cannot be detected from WordPress options alone; reset them explicitly.

CLI equivalent:

```sh
wp wes identity reset --confirm="RESET IDENTITY" --user=admin
```

## Full workflow roadmap

Local → Staging and Staging → Production will use explicit component selection, dry-run plans, destination backups, verified chunks, guarded application, and post-deployment validation. Production → Local refresh will be initiated locally, dynamically rewrite URLs, protect destination settings, and exclude users unless explicitly authorized. None of these transfer steps is enabled by this foundation release. See the architecture and phase checklists before progressing.
