# Infravo

**English** · [Deutsch](README.de.md)

![Infravo dashboard](.github/screenshot.png)

IT operations application for IT departments, built with Laravel 13 and Filament 5, with an English and German interface. There are two panels: `/app` for IT and `/support` as a portal for employees.

**Language:** the interface is available in English (default) and German. Administrators set the default language under **Settings → General → Language**, and every user can choose their own language in their profile. E-mails are sent in the recipient's language; the e-mail template texts can be adjusted per language. For new installations, `APP_LOCALE` in `.env` sets the default language until it is changed in the settings.

## Features

| Area | Content |
| --- | --- |
| Inventory | Devices with device types, owners, attachments, imports (CSV/XLSX) and CSV export; handover protocols as print-ready PDF with upload of the signed scan; sync with Microsoft Intune including compliance evaluation and PowerShell remediation |
| Software and vulnerabilities | Software from Intune (with a filter for patches, drivers and language packs) or entered manually; licenses with quantity, pack size, unit price, term and encrypted key are matched against the installed devices (under- and over-licensing); BSI security advisories (CERT-Bund WID) every 15 minutes and a CVE catalog from NVD and CIRCL (daily) are matched against the software and enriched with exploitation data (CISA KEV, FIRST EPSS); urgent matches create a task with a deadline and an e-mail to the IT role |
| Calendar | All open deadlines (tasks, contracts, warranty and support, licenses, documents, procurement, expenses, KEV, AD accounts) and your own events in month and list views; personal ICS subscription for Outlook |
| Contracts and finance | Contracts with payment schedules and notice periods, annual budgets, budget lines, actual expenses, suppliers |
| Procurement | Requests with manager approval, SAP integration, automatic device creation |
| Invoice inbox | Mailbox (Microsoft 365) and upload, local text recognition (OCR), review, routing and document approvals |
| Support | Employee portal with tickets, attachments, hardware approval and article suggestions from Outline (knowledge base); ticket handling for IT |
| Tasks | Kanban board with checklists, links and recurrence (daily to yearly); onboarding and offboarding from customizable templates (offboarding includes the person's devices and licensed software) |
| Network | Subnets with VLAN, port, interface and IP assignment; IP addresses with allocation ranges, hostname and function; import of subnet and IP lists (XLSX/CSV) with column mapping |
| Automation | Workflow builder (Packstub Flow) with triggers for dates, schedules and webhooks; PowerShell via Intune |
| Administration | Roles and permissions (Shield), change log, Entra SSO, authenticator app with recovery codes, settings in the panel, English and German interface |
| API and MCP | REST API (`/api/v1`) and MCP server (`/mcp`) with personal tokens, see "API and MCP server" |
| E-mail | All notifications use your branding (logo, accent color) and work in Outlook (table layout, VML buttons, embedded logo); texts, signature (HTML) and footer under Settings → E-mail and E-mail templates, with preview and test e-mail |
| Web app | The IT app and the support portal can be installed as apps (Chrome, Edge, Safari: "Install app" or "Add to Home Screen"); name, short name, description, colours and icon under Settings → Web app |

### Roles

`super_admin` and `panel_user` are the base roles. The role `it` (created with `php artisan db:seed --class=SoftwarePermissionsSeeder`) may manage software and read devices and contracts, and receives the notifications about vulnerabilities and deadlines. Further roles exist for support, procurement and document approvals.

Own roles from **Settings → Roles** work exactly as configured: any permission of the IT app opens the IT app, a support portal permission (own tickets, own procurement requests, approving hardware requests) opens the support portal. The role editor only offers permissions that take effect. Users, job titles, settings, workflows, secrets, Intune scripts, custom fields, files and the application logs are for super admins only, and so are creating and changing roles (roles can be granted read access). Approvers for hardware requests and procurement come from the permissions "Approve hardware requests" and "Managing director approval", not from a role name. Users marked as **service account** (for the API, MCP or a scanner) do not appear in people dropdowns such as assigned employee, responsible person or approver.

### Scheduled tasks

| Command | When | Purpose |
| --- | --- | --- |
| `advisories:sync` | every 15 minutes | Load BSI advisories and match them against the software |
| `vulnerabilities:sync` | daily at 06:15 | Load CVEs from NVD and CIRCL and match them against the software |
| `SyncIntuneDevices` / `SyncIntuneSoftware` | per interval / every 5 minutes | Devices and installed software from Intune (each device's apps every 6 hours; status and "Sync software now" under Settings → Software & vulnerabilities) |
| `deadlines:remind` | weekdays at 07:30 | Send warranty, support and notice deadlines to the IT role |
| `documents:remind`, `procurement:remind` | weekdays | Reminders about open approvals |
| `contracts:sync-charges` | hourly | Payment schedules and expected expenses |
| `invoices:sync-mailbox` | every 5 minutes | Fetch the invoice mailbox |

The settings for Intune, software sync, vulnerability checks and deadline reminders are under **Settings** in the panel.

## Installing on your own server (self-hosting)

Infravo runs as a Docker Compose stack (application, queue worker, scheduler, MySQL, Redis, OCR). Requirements: a Linux server with Docker 24 or newer and Compose v2, at least 4 GB of RAM and 10 GB of free disk space, and `sudo` access.

```sh
curl -fsSL https://get.infravo.de | sudo sh
```

The installer downloads the command-line tool `infravo`, checks its checksum and starts the setup. The setup asks for the domain and whether to install a Caddy server or use your own reverse proxy. It generates all secrets (`/opt/infravo/.env`, permissions 600), sets up the database and the tamper-proof audit log and creates the first administrator. Without questions:

```sh
curl -fsSL https://get.infravo.de | sudo sh -s -- --domain infravo.example.com --proxy caddy --tls acme --yes
```

During setup you choose who handles HTTPS:

| `--proxy` | Use |
|---|---|
| `caddy` | A Caddy server is installed as well and uses ports 80 and 443. Depending on `--tls`, the certificate comes from your own CA (`files`, PEM files with `--cert` and `--key`), Caddy's internal CA (`internal`), Let's Encrypt (`acme`) or your own ACME server such as step-ca (`acme-custom` with `--acme-url`, optionally `--acme-root`). |
| `external` | No Caddy. Infravo serves plain HTTP only (default `127.0.0.1:8080`, change with `--bind` and `--http-port`); your own reverse proxy (nginx, Traefik, HAProxy, …) terminates TLS, forwards to this address and sets `Host`, `X-Forwarded-Proto` and `X-Forwarded-For`. Set the public address with `--public-url`. |

Example for an internal network with your own CA (PEM including intermediate certificates, unencrypted key):

```sh
sudo infravo install --proxy caddy --tls files --cert fullchain.pem --key key.pem --domain infravo.example.internal
```

The certificate is checked during installation (matching pair, expiry, name). Install a new certificate from your CA without downtime with `infravo tls install --cert … --key …`; `infravo doctor` warns 14 days before it expires.

More options: `--http-port`, `--https-port`, `--bind`, `--version X.Y.Z`, `--with-llm` (local language model for invoice recognition, needs about 6 GB of RAM) and `--no-admin`.

### Operating with the CLI

| Command | Purpose |
|---|---|
| `infravo status` | Version, address and state of all services |
| `infravo doctor` | Checks Docker, file permissions, disk space, services, audit log and reachability |
| `infravo logs [service]` | Service logs |
| `infravo start`, `stop`, `restart [service]` | Control the services |
| `infravo admin create` | Create another administrator |
| `infravo demo [--yes]` | Demo mode: creates demo data and the user `admin@infravo.demo` (password `Admin`). For test and demo systems only, never in production |
| `infravo tls status`, `tls install --cert … --key …` | Show or renew the certificate (Caddy only) |
| `infravo backup`, `backup list`, `backup verify`, `backup schedule`, `restore` | Backup and restore (see below) |
| `infravo update check`, `update`, `rollback`, `self-update` | Updates, rollback and CLI self-update (see below) |
| `infravo artisan <command>` | Artisan commands in the application, e.g. `audit:verify` |
| `infravo shell [service]`, `exec <service> <command>` | Shell or command in a container |
| `infravo uninstall [--purge]` | Remove the containers; with `--purge` also all data |

Everything lives in `/opt/infravo` (change with `INFRAVO_HOME`): `compose.yaml` (replaced on updates), `compose.override.yaml` (published ports), `.env` (secrets and settings) and optionally `compose.custom.yaml` for your own changes. Data is stored in Docker volumes (`mysql`, `redis`, `storage`, certificates).

The application runs as a PHP-FPM image (`docker/Dockerfile`, target `app`: roles `fpm`, `queue`, `scheduler`) behind an nginx image (target `web`, HTTP only) and without root privileges (user `www-data`, dropped Linux capabilities, no new privileges). Releases are created by a Git tag `vX.Y.Z`: the pipeline (`.github/workflows/release.yml`) builds multi-arch images (amd64, arm64), scans them with Trivy, generates SBOM and provenance, signs them with cosign and publishes the CLI, `compose.yaml`, `install.sh` and signed checksums. Updates can also be started from the interface (next section).

### Backup and restore

```sh
infravo backup --passphrase-file /root/.infravo-backup-key   # encrypted backup to /opt/infravo/backups
infravo backup schedule --daily 02:30 --keep 14 --passphrase-file /root/.infravo-backup-key
infravo backup verify latest --deep --passphrase-file /root/.infravo-backup-key
infravo restore latest --passphrase-file /root/.infravo-backup-key
```

A backup is a single file `infravo-<version>-<timestamp>.tar.gz[.enc]` with a checksum file. It contains the database, the **audit log** (separate schema), all files (attachments, branding, profile pictures), the configuration (`.env`, Compose files, Caddyfile, certificates, and with Caddy and ACME also the certificate data) and a manifest. Redis (sessions, cache, queued jobs) is not backed up.

- **Encryption:** as soon as a passphrase is configured, every backup is encrypted with AES-256 and PBKDF2: scheduled ones, those started in the interface, the backup before an update and the safety copy before a restore. Set it once in `.env`, either as `INFRAVO_BACKUP_PASSPHRASE=…` or, stricter, as `INFRAVO_BACKUP_PASSPHRASE_FILE=/opt/infravo/backup.pass` (a file below the installation folder with mode 600; unlike `.env`, the application containers never see it). `--passphrase-file` and the environment variable of the same name still work for single commands. Because `.env` holds all secrets (including `APP_KEY`, without which encrypted settings cannot be read), always encrypt backups and keep a copy of the passphrase **away from the server**: without it, a backup cannot be restored on a new server. Without a passphrase the CLI warns; `--no-env` leaves `.env` out (then the backup cannot be restored on a new server either).
- **Consistency:** the database dump is a consistent snapshot (`--single-transaction`). With `--maintenance` the application is in maintenance mode during the backup, so the files match the dump exactly.
- **Schedule:** `backup schedule` sets up a systemd timer (or `/etc/cron.d/infravo-backup`), keeps the last N backups with `--keep` and can copy each new backup elsewhere with `--post-hook 'rsync -a "$INFRAVO_BACKUP_FILE" backup@nas:/srv/infravo/'`. A backup on the same server does not protect against losing that server; copy it off the server. `infravo doctor` warns when the last backup is older than two days.
- **Verify:** `backup verify` checks checksums, decryption and the archive; with `--deep` the backup is restored into a throwaway database as a test and the audit log hash chain is checked. That is the proof that a backup can be restored (ISO 27001 A.8.13).
- **Restore:** `restore` first makes a safety copy of the current state and imports the backup into a temporary schema as a test; only when that succeeds are the database, audit log and files replaced, otherwise the current data stays untouched. A backup from a newer version than the installed one is refused; for an older one the migrations run automatically. On a **new, empty server**, `infravo restore <file>` is enough (download the CLI with `install.sh` first, without `infravo install`): configuration, certificates, data and files are taken from the backup.
- **Audit log:** backups, restores and failures are recorded as `backup.*` and `restore.*` in the audit log (and therefore in the SIEM). After a restore, the audit entries since the backup time are missing from the database; the SIEM copy still has them.

### Updates

```sh
infravo update check          # Is a newer version available? (exit code 10 = yes)
infravo update                # Update to the latest version
infravo update --version 1.4.2 --passphrase-file /root/.infravo-backup-key
infravo rollback              # Roll back to the version before the last update
```

An update replaces the container images, so new PHP versions and security updates of the base images are part of a normal release. What `infravo update` does:

1. **Check:** the release (`release.json`, `compose.yaml`) is downloaded and checked against the checksums. If `cosign` is installed, the checksum signature is verified as well (`INFRAVO_REQUIRE_SIGNATURE=1` makes it mandatory). A release can require a minimum version for a direct update and a newer CLI; the CLI then updates itself.
2. **Pre-checks:** all services must be healthy and at least 5 GB of disk space free. If a release changes the MySQL version, the CLI requires explicit confirmation with `--allow-db-upgrade`.
3. **Pull while running:** the new images are pulled while Infravo keeps running. Their digest must match the one in the release.
4. **Maintenance mode and backup:** Infravo goes into maintenance mode, then a backup is created (`…-pre-update-<old>-to-<new>`) as the basis for a rollback.
5. **Switch:** migrations run with the new image, then the services restart. A health check tests `/up`, the sign-in page, the audit log hash chain, the queue worker and the scheduler.
6. **Automatic rollback:** if a migration, the start or the health check fails, the CLI restores the old version and the backup, because migrations cannot be reversed. The outcome is recorded as `update.completed` or `update.rolled_back` in the audit log.

`infravo rollback` rolls back manually after a successful update; all changes since the update are lost. The state of the last update is in `update.state`, the result of the last check in `update-status.json` (for the interface). With `--no-backup` no backup is made, and an automatic rollback is then impossible.

**For maintainers:** `docker/release.meta` controls `min_upgrade_from`, `requires_cli` and `breaking` in the manifest. When the format of `.env` or the Compose file changes, increase `CLI_TEMPLATE` in `infravo`; new `.env` keys are added by a function `env_step_<n>` in the CLI. Database migrations must be written so that a failed run can safely be repeated (the rollback restores the backup).

### System updates in the interface

Under **Settings → System updates**, authorized users see the installed version (with PHP version), the latest available version with its change list, the last backup and the progress of the running job. From there they can check for updates, create a backup, update, and roll back to the previous version after an update. The page reloads as soon as Infravo is reachable again after the restart.

- **Permissions:** `View:SystemUpdates` (see the page) and `Update:SystemUpdates` (start jobs); super admins have both. Updating asks for your own password; rolling back also requires typing the confirmation word. Users who only sign in via SSO have no password and just confirm.
- **Updater container:** the application itself has no access to Docker. It drops jobs as small files in a shared folder (`run/requests`), and the `updater` container runs them with the same CLI (check, update [optionally to a version], back up, roll back). It validates every job strictly (fixed list of actions, version format, no older than 15 minutes), has no network port, runs read-only and, like the CLI, checks checksums, optionally the signature, and image digests. The application can only read the status folder.
- **Security trade-off:** the updater gets the Docker socket, which equals root access to the server. If you do not want that, install with `--no-updater` or remove it with `infravo updater disable` and keep updating with `infravo update`. A compromised application can only trigger actions from the fixed list, and only for releases that match the checksums and digests of the release manifest.
- **Setting it up later:** `infravo updater enable` | `status` | `disable`.
- **Check interval:** the updater checks for new versions every six hours. On servers without internet access, turn this off with `INFRAVO_UPDATE_CHECK=0` in `.env`.
- **Encrypted backups:** if the passphrase file (`backup schedule --passphrase-file`) is outside `/opt/infravo`, the updater cannot read it; keep it below the installation folder.
- **Newer CLI required:** if a release requires a newer CLI than the running updater, the updater briefly starts a container with the target version's updater image (digest checked) and runs the update there.

### Update channels and offline operation

- **Channels:** `stable` (default) only gets finished releases, `beta` also pre-releases. Show and switch with `infravo channel [stable|beta]`, or during installation with `--channel beta`. The channel is also shown on the System updates page. Switching back to `stable` never downgrades.
- **Offline bundles:** on a machine with internet and Docker, `infravo bundle create --version X.Y.Z` (optionally `--only-infravo` without MySQL, Redis and Caddy, and `--with-llm`) creates a file `infravo-bundle-X.Y.Z.tar` with the CLI, release files and all images. The images are checked against the digests of the release manifest and their IDs are recorded in the bundle. On the target server without internet: extract the CLI from the bundle (`tar -xOf infravo-bundle-X.Y.Z.tar ./infravo > infravo`), then run `infravo install --bundle infravo-bundle-X.Y.Z.tar` or `infravo update --bundle infravo-bundle-X.Y.Z.tar`. Transfer the `.sha256` file separately from the bundle and check it before importing. Bundle updates run on the server with the CLI, not from the interface.

## Local development

Requirements: Docker with Compose, and PHP 8.4 or newer plus Composer for the initial bootstrap. Node is included in the Sail container.

```sh
cd infravo
composer run setup
```

The command installs the locked package versions, creates a missing `.env`, generates missing local keys, starts the containers, migrates MySQL, initializes roles and permissions and builds the frontend assets. Existing keys and data are kept. No user is created.

The panel uses the path `/app`.

Start the environment afterwards with `composer run dev` or `docker compose up -d`. Sign in at [http://localhost:8000/app/login](http://localhost:8000/app/login).

| Service | Role |
| --- | --- |
| `laravel.test` | PHP 8.5 / Laravel, web access only via `127.0.0.1:8000` |
| `mysql` | MySQL 9.7, application database `infravo`, separate test database `testing` |
| `redis` | Redis 8.12 with authentication and a persistent volume; cache, sessions and queue |
| `queue` | Redis worker with three attempts and a 90-second timeout |
| `scheduler` | Laravel scheduler; removes failed jobs older than 30 days every day |

MySQL and Redis publish no host ports. Data lives in the Compose volumes. `composer run stop` stops the services and keeps the data. The Compose file is `compose.yaml`; Laravel Sail provides the PHP runtime and the CLI helpers.

## Migrations and first administrator

```sh
./vendor/bin/sail artisan migrate --seed
./vendor/bin/sail artisan infravo:create-admin
```

The admin command asks for a name, an e-mail address and a password of at least twelve characters. Password and confirmation are entered hidden. Passwords are hashed; an existing account is never turned into an administrator automatically. The seeder only creates the roles `super_admin` and `panel_user` and the panel permissions.

New users get no role automatically. Only explicitly assigned roles `super_admin` or `panel_user` grant access to the panel. `panel_user` can only use the dashboard at first; role management and change logs need further permissions, which the super admin manages in the Shield panel. Public registration is disabled.

Missing local MySQL/Redis keys can be generated with `php artisan infravo:configure-local`. Existing keys are kept; `.env` is not versioned and gets permissions `0600`.

## Translations

Interface texts are written in English in the code and wrapped in `__()`. The German translations live in `lang/de.json` (`"English text": "Deutscher Text"`); the test `TranslationsTest` fails if a text has no German translation or the file contains unused entries. Filament, Laravel validation and the plugins bring their own translations. Log messages, console output, API and MCP texts and audit log entries are English only.

## Integrated plugins

- [Filament Shield](https://filamentphp.com/plugins/bezhansalleh-shield): roles and permissions based on Spatie Permission, with registered policies and strict Filament authorization.
- [ActivityLog](https://filamentphp.com/plugins/rmsramos-activitylog): readable change logs. Changes to user profiles, roles, permission assignments and SSO links are logged. Passwords and tokens are excluded; restore actions are hidden.
- [Filament Socialite](https://filamentphp.com/plugins/dododedodonl-socialite): extensible OAuth sign-in, prepared for Microsoft Entra ID via [SocialiteProviders Microsoft](https://socialiteproviders.com/Microsoft/).

## Preparing Microsoft Entra ID

Register an app in Entra as a **web application for a single tenant**. The web redirect URI must be exactly:

```text
http://localhost:8000/app/oauth/callback/microsoft
```

The app uses OpenID Connect and the delegated Microsoft Graph permission `User.Read`. Enter the real values in your local `.env`; the template deliberately contains no credentials:

```dotenv
ENTRA_ENABLED=true
ENTRA_TENANT_ID=
ENTRA_CLIENT_ID=
ENTRA_CLIENT_SECRET=
ENTRA_REDIRECT_URI="${APP_URL}/app/oauth/callback/microsoft"
```

Then run `./vendor/bin/sail artisan config:clear` and `docker compose restart laravel.test queue scheduler`. The tenant must be a concrete tenant UUID; `common` and `organizations` are not accepted. Always open the browser via the configured `APP_URL` so the session survives the callback.

Link an existing local account explicitly to the **immutable Entra user object ID**:

```sh
./vendor/bin/sail artisan infravo:link-sso --user=USER_ID --provider=microsoft --subject=ENTRA_USER_OBJECT_ID
```

Replace the user ID and object ID with the real IDs. The link stores provider, tenant issuer and external ID uniquely. An existing link is never overwritten. SSO checks the same explicit panel roles as the local sign-in. OAuth state checking stays enabled. Access tokens are not stored.

**Login page:** with Entra enabled, both login pages show the Microsoft button first; the e-mail and password form opens via "Login with Username & Password" below it. The button text can be changed under **Settings → SSO → Entra ID → Sign-in button text** (default "Sign in with Microsoft").

**Creating users at the first sign-in** (off by default): with **Settings → SSO → Entra ID → Create users at their first sign-in**, someone from the configured tenant who has no Infravo user yet gets one at their first sign-in, with the name and e-mail address from Entra and the role chosen under "Role for new users". Without a role, the user is created but cannot sign in until an administrator grants one. Super admin cannot be chosen. If a user with the same e-mail address already exists, the account is linked to that user instead, and the user keeps their roles. Super admins and users already linked to another Entra account are never linked by e-mail address; link them with the command above. With the setting off, a matching e-mail address does not create a link and SSO creates no accounts or roles. Refused sign-ins are written to the application log with the account's object ID.

**Profile pictures:** when Entra is enabled, the user's own picture is taken over at SSO sign-in (permission `User.Read`, which sign-in needs anyway). For the daily sync of all users (`php artisan entra:sync-photos`, 02:45, or "Sync profile pictures now" in the Entra settings), the app registration also needs the application permission `ProfilePhoto.Read.All` (or `User.Read.All`) with admin consent. Users without a picture get locally generated initials avatars; pictures are stored privately by the application and only available to signed-in users.

Without an enabled, complete provider configuration there is no SSO button, and the OAuth endpoints return 404. More providers can be added later via Socialite, `config/services.php`, the provider list in the panel and a fixed issuer.

The real end-to-end Entra sign-in has not been tested without a real tenant/client configuration. Callback, state, linking and authorization logic are tested with mocked provider responses.

## Employee sync with Active Directory

Under **Settings → SSO → Active Directory**, an on-premises Active Directory is connected via LDAP/LDAPS (host, base DN, service account with read access; the directory is never changed). With "Sync employees", a scheduled job (configurable interval, checked every five minutes) reads the user accounts page by page and stores them as the list **Management → Employees (AD)**. The list is read-only and needs the permissions `ViewAny:DirectoryUser` / `View:DirectoryUser` (the IT role gets them via `infravo:sync-it-role`).

- The first run only records the starting point and creates no tasks.
- After that, a new account (at most 14 days old) creates an onboarding task, and a disabled account an offboarding task with the assigned devices and a return protocol, each from the first template of the kind "Onboarding" or "Offboarding". The automatic tasks can be turned off; you can start them manually from the list.
- Devices are found via the assigned user account or via "Assigned to" (name, UPN, e-mail); the Infravo user account is linked via the e-mail address.
- Safeguard: if the directory returns no accounts or more than half of the known ones are missing, the sync aborts.

Manually: `./vendor/bin/sail artisan directory:sync`. The sync has not been tested against a real Active Directory yet; the parser and the flow are tested with a test source.

## Audit log (ISO 27001 / NIS2)

Under **Settings → Logs → Audit log** (permissions `ViewAny`, `View`, `Export`, `Verify` on `AuditLog`; super admins only by default) there is a tamper-proof log, separate from the editable "change log". It records sign-ins, failed attempts and lockouts, role and permission changes, every data change (taken over from the change log, with credentials masked), changes to the settings (field names only), CSV exports, directory syncs and viewing, exporting and verifying the audit log itself. Audit entries are always written in English.

Protection in four layers:

1. **Separate schema and user.** In production the application writes through the connection `mysql_audit` into the schema `infravo_audit` with a user that only has `INSERT` and `SELECT`. The application's normal database user has no access there. Without `AUDIT_DB_CONNECTION` (tests, simple installations) the table lives in the main database and only layers 2 to 4 protect it.
2. **Triggers** `BEFORE UPDATE` and `BEFORE DELETE` reject every change. In the main database they are only created if the database user may create triggers (MySQL with binary logging requires `SUPER` or `log_bin_trust_function_creators`). Otherwise the migration still runs and writes a warning to the log.
3. **Hash chain.** Every entry carries a sequence number and an HMAC-SHA256 over its content and the previous entry's hash. The key `AUDIT_HMAC_KEY` is in `.env`, not in the database. `audit:verify` (daily at 03:30 and in the interface under "Verify integrity") finds changed, missing and reordered entries.
4. **SIEM copy** (see below) as independent evidence.

Database setup (once, after `migrate`; `infravo:configure-local` generates the password and the key):

```sh
docker compose exec -T laravel.test php artisan audit:provision | docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"'
```

Limits: whoever owns the MySQL root account can change triggers and permissions. The hash chain makes that detectable but does not prevent it; deleting the most recent entries is only detected by comparing with the SIEM copy. In production, manage root access separately and enable the SIEM. Entries are never deleted; the retention period (usually 1 to 3 years, per your ISMS policy) determines when older periods are archived.

### Forwarding to Wazuh

**Settings → Integrations → SIEM**: server, port, protocol (UDP, TCP or TLS) and format. Every entry is sent as a syslog line with JSON (application `infravo`, facility `local0`). Progress is only stored after a successful send; after an outage, sending resumes from the last confirmed entry (at least once; duplicates can be recognized by `seq` and `hash`). The scheduler checks every minute; manually: `php artisan audit:forward`.

On the Wazuh manager, enable syslog reception in `ossec.conf` (UDP or TCP only; for TLS put an rsyslog in front):

```xml
<remote>
  <connection>syslog</connection>
  <port>514</port>
  <protocol>tcp</protocol>
  <allowed-ips>IP-OF-THE-INFRAVO-SERVER</allowed-ips>
</remote>
```

Example rules for `/var/ossec/etc/rules/infravo_rules.xml` (the JSON decoder provides the fields `event`, `severity`, `actor.email` and `srcip`):

```xml
<group name="infravo,">
  <rule id="100100" level="3">
    <decoded_as>json</decoded_as>
    <field name="app">infravo</field>
    <description>Infravo audit: $(description)</description>
  </rule>
  <rule id="100101" level="8">
    <if_sid>100100</if_sid>
    <field name="severity">warning</field>
    <description>Infravo audit warning: $(event)</description>
  </rule>
  <rule id="100102" level="12">
    <if_sid>100100</if_sid>
    <field name="event">audit.integrity_failed</field>
    <description>Infravo audit log: integrity violation detected</description>
  </rule>
</group>
```

The rules and the real transfer to a Wazuh manager have not been tested without access to your instance; format, delivery and resuming after an outage are tested with a local test receiver.

## API and MCP server

Scripts and AI clients (Claude Code, Cursor, …) access Infravo with the **permissions of the token owner**. The API is off by default.

1. An administrator enables it under **Settings → API & MCP**.
2. Every user with access to the Infravo panel creates a token in the user menu under **API tokens** (name, validity, abilities `Read`, `Create and update`, `Delete`). The token is shown only once; each user can have at most 10 tokens.
3. Requests send the header `Authorization: Bearer <token>`. The limit is 60 requests per minute per token.

```bash
curl -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" "https://infravo.example/api/v1/assets?filter[status]=in_use&sort=-updated_at"
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"name":"Example Ltd"}' https://infravo.example/api/v1/suppliers
```

- **Resources:** `GET /api/v1/resources` lists what your token may read and change, with fields and filters; the OpenAPI description is at `/api/v1/openapi.json`.
- **Lists:** `filter[field]=value`, `q=` (search), `sort=-field`, `per_page` (up to 100), `page`. Amounts come as `*_cents` and `*_eur`; write cents.
- **Writing:** devices, suppliers, contracts, software and licenses, subnets and IP addresses (with device), tickets and their messages, tasks, budgets and other master data can be created, changed and deleted. Validation and delete protection match the interface (errors as `422`); validation messages follow the token owner's language. Approval and booking flows (procurement, document approvals, invoice inbox, handovers), the audit log and users are read-only.
- **Not included:** settings, secrets, roles, workflows, and Windows product and license keys.
- **Audit:** changes appear in the change log with the channel `api` or `mcp` and the token name; creating and revoking tokens is recorded in the audit log.

**MCP server:** `list_resources`, `search_records`, `get_record`, `create_record`, `update_record`, `delete_record` plus `license_balance` (under/over-licensing) and `next_free_ip`. Writing tools only appear with a matching token.

```bash
# Remote (HTTP)
claude mcp add --transport http infravo https://infravo.example/mcp --header "Authorization: Bearer $TOKEN"
# Local (stdio), in the project folder or container
INFRAVO_API_TOKEN=... php artisan mcp:start infravo
```

## Development and checks

```sh
composer test
composer run test:mysql
# Also checks Redis and the actually running queue worker:
docker compose exec -T -e INFRAVO_INFRASTRUCTURE_TESTS=1 laravel.test php artisan test --filter=InfrastructureTest
./vendor/bin/sail artisan schedule:list
docker compose ps
```

The standard tests use only in-memory SQLite; the required memory limit (2 GB) is set in `phpunit.xml`. The MySQL test run only uses the database `testing`. The infrastructure test creates a temporary cache entry and queue job and cleans up its cache entry.

For frontend changes: `./vendor/bin/sail npm run build`. Optionally `./vendor/bin/sail npm run dev -- --host 0.0.0.0` for Vite; port 5173 is only bound locally. After changes to worker code, run `./vendor/bin/sail artisan queue:restart`.

Installed package versions are in `composer.lock` and `package-lock.json`. The current state uses PHP 8.5, Laravel 13.44.1, Filament 5.12.0, Livewire 4.4.10, PHPUnit 13.4.8, Shield 4.3.1, ActivityLog 4.1.1, Filament Socialite 3.3.0 and the Microsoft provider 4.10.0; in the containers MySQL 9.7, Redis 8.12 and Node 26.
