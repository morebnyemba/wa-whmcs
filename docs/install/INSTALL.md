# Installing the central dashboard

The central dashboard is the Laravel app that sends WhatsApp notifications, receives replies and hosts the inbox.
It runs on **one cPanel account** (the WHMCS-1 account in the architecture) on a subdomain such as
`messages.example.com`. No VPS, Redis, queue worker or Node is needed: a one-minute cron does the background work.

*Developed by Slyker Tech Web Services, https://slykertech.net*

After this guide, configure each WHMCS site with [WHMCS_SETUP.md](WHMCS_SETUP.md).

---

## What you need

| | |
|---|---|
| cPanel account | SSH access or cPanel **Terminal** (the installer is a shell script) |
| PHP | 8.3 or 8.4 CLI with: ctype, curl, dom, fileinfo, mbstring, openssl, pdo_mysql, sodium (argon2), tokenizer, xml |
| Database | MySQL 8 or MariaDB 10.6+ |
| Cron | every minute (every 5 minutes works, with slower delivery) |
| Subdomain | e.g. `messages.example.com`, with AutoSSL (https is required) |
| Package | `wagw-central-<version>.tar.gz` (build it with `deploy/package.sh`, see the end of this guide) |

---

## Step 1: Create the database

cPanel > **MySQL Databases**:

1. Create a database, e.g. `wagw` (cPanel names it `cpuser_wagw`).
2. Create a user, e.g. `wagw`, with a strong password. Note the full names cPanel shows.
3. **Add User To Database** and tick **ALL PRIVILEGES**.

## Step 2: Run the installer

### Quickest: the bootstrapper (one command)

In cPanel > **Terminal** (or SSH). The repository is private, so first give the session a GitHub token that
can read it (a fine-grained token with **Contents: read-only** on this repository only). Type it at the hidden
prompt, so it never lands in your shell history (and `curl -K -` keeps it out of the process list, which other
users on a shared server can see):

```bash
read -rs GITHUB_TOKEN && export GITHUB_TOKEN
printf 'header = "Authorization: Bearer %s"\n' "$GITHUB_TOKEN" | curl -fsSL -K - \
  https://raw.githubusercontent.com/morebnyemba/wa-whmcs/main/deploy/bootstrap.sh -o bootstrap.sh
bash bootstrap.sh                      # latest release; asks the questions below
```

The bootstrapper downloads `wagw-central-<version>.tar.gz` and `SHA256SUMS` from the repository's latest GitHub
Release, refuses the package if its SHA-256 doesn't match, unpacks it to `~/wagw-installer/`, then runs
`install.sh`. Every `install.sh` option works on it too, for example
`bash bootstrap.sh --version=0.1.0 --url=https://messages.example.com --install-cron`, and
`bash bootstrap.sh --upgrade` installs the latest release over an existing install. Other options:
`--package=URL --sha256=HEX` for a package you host yourself, `--download-only` to unpack without installing.
If the repository is ever made public, the token lines can be dropped and it becomes
`curl -fsSL https://raw.githubusercontent.com/morebnyemba/wa-whmcs/main/deploy/bootstrap.sh | bash`.

### Or: upload the package yourself

1. cPanel > **File Manager**: upload `wagw-central-<version>.tar.gz` to your home folder (not `public_html`) and
   **Extract** it. You get a folder `wagw-central-<version>`.
2. cPanel > **Terminal** (or SSH), then:

```bash
cd ~/wagw-central-<version>
bash install.sh --check      # optional: preflight only (PHP version, extensions, host limits)
bash install.sh
```

The installer asks for:

- the dashboard URL, e.g. `https://messages.example.com`
- the database name, user and password from step 1
- the email of the first super admin, then that admin's password (twice)

It then:

- checks PHP, extensions and the database connection, and runs the host check (report: `hostcheck-report.txt`)
- installs to `~/wagw` (outside `public_html`): `releases/<timestamp>`, `shared/.env`, `shared/storage`, and a `current` link
- writes `shared/.env` with permissions 600 and generates the app key, the webhook verify token and the backup passphrase
- creates the database tables, caches the configuration and switches `current` to the new release
- creates the first super admin and checks the install with `wagw:doctor`
- prints the cron line (or adds it with `--install-cron`)

Useful options: `--dir=~/wagw`, `--php=/opt/cpanel/ea-php83/root/usr/bin/php`, `--install-cron`, `--help`.
Non-interactive example:

```bash
WAGW_DB_PASSWORD='…' bash install.sh --non-interactive --yes --url=https://messages.example.com \
  --db-name=cpuser_wagw --db-user=cpuser_wagw --admin-email=you@example.com --install-cron
# then create the admin:  cd ~/wagw/current && php artisan wagw:admin:create you@example.com
```

## Step 3: Point the subdomain at the app

cPanel > **Domains** > Create A New Domain (or edit the existing subdomain):

- Domain: `messages.example.com`
- **Document Root**: `wagw/current/public` (untick "Share document root" if shown)

Then cPanel > **SSL/TLS Status** > **Run AutoSSL**. Open `https://messages.example.com/up` (it should load) and
`https://messages.example.com/login`, and sign in with the admin from step 2.

> If your host does not allow a document root outside `public_html`, ask them to allow it or to symlink the
> subdomain folder to `~/wagw/current/public`. Never put the whole app inside `public_html`: only `public/` may be
> served.

## Step 4: Add the cron job

If you did not use `--install-cron`, cPanel > **Cron Jobs** > Add New Cron Job, **Once Per Minute**:

```
* * * * * cd /home/CPUSER/wagw/current && /opt/cpanel/ea-php83/root/usr/bin/php artisan schedule:run >/dev/null 2>&1
```

Use the exact line the installer printed (it has your paths). The scheduler runs the message runner every minute,
alerts every 5 minutes, template sync, pruning and backups. Do not add `queue:work` or any long-running process.

## Step 5: Connect WhatsApp (Meta Cloud API)

In Meta Business Suite / developers.facebook.com:

1. A Meta app with the **WhatsApp** product, your WhatsApp Business Account (WABA) and the phone number registered
   for the Cloud API (the number must not be active in the WhatsApp phone app).
2. A **System User** with a permanent access token that has `whatsapp_business_messaging` and
   `whatsapp_business_management` on the WABA.
3. **Webhook**: callback URL `https://messages.example.com/webhooks/meta`, verify token = the
   `WAGW_META_VERIFY_TOKEN` value in `~/wagw/shared/.env`. Subscribe to the **messages** and
   **message_template_status_update** fields.

Then edit `~/wagw/shared/.env` (File Manager or `nano`) and fill in:

```
WAGW_META_ACCESS_TOKEN=…     # the System User token
WAGW_META_APP_SECRET=…       # App settings > Basic > App secret (verifies webhook signatures)
WAGW_META_WABA_ID=…          # WhatsApp Business Account ID
WAGW_META_MESSAGING_LIMIT=250  # your current tier
WAGW_ALERT_EMAIL=ops@example.com
```

Apply the change and check it:

```bash
cd ~/wagw/current && php artisan config:cache && php artisan wagw:doctor
```

`wagw:doctor` warns "no active number registered" until you do step 6.2.

## Step 6: Set up the dashboard

1. **Settings > Installations > Add installation**, once per WHMCS site (name and https URL). Copy the
   **Installation ID**, **Signing secret** and **SSO secret**: they are shown only once.
2. Register the WhatsApp number (once Meta values are in `.env`):

   ```bash
   cd ~/wagw/current
   php artisan wagw:number:add                       # lists the numbers on your WABA with their IDs
   php artisan wagw:number:add 1234567890 --label="Shared support number"
   ```

   Without `--installation` the number is shared by every WHMCS site (the decided setup, ADR-007). It then shows under
   *Settings > Installations > WhatsApp numbers*.
3. Create the message templates in WhatsApp Manager using [WHATSAPP_TEMPLATES.md](WHATSAPP_TEMPLATES.md), then
   **Settings > Templates > Sync from Meta now**.
4. **Settings > Rules**: pick an installation, edit each event, choose its template (the field mapping fills in),
   save, then tick **Enabled**. Rules require WhatsApp consent by default.
5. **Settings > Admins**: add agents and tick the installations each may see.

Now configure each WHMCS site: [WHMCS_SETUP.md](WHMCS_SETUP.md).

---

## Upgrading

Upload and extract the newer package, then:

```bash
cd ~/wagw-central-<new version>
bash install.sh --upgrade
```

It takes a database backup, puts the dashboard in maintenance mode (webhooks keep working), installs the new
release, migrates, switches `current` and keeps the last 3 releases. Roll back with `bash install.sh --rollback`.

## Where things are

| | |
|---|---|
| App (current release) | `~/wagw/current` |
| Settings | `~/wagw/shared/.env` (600) |
| Logs | `~/wagw/shared/storage/logs/laravel-YYYY-MM-DD.log` |
| Backups | `~/wagw/shared/storage/backups` (copy them off the server: off-site target is open question Q-5) |
| Health | Dashboard > Monitoring, or `php artisan wagw:doctor` |

## Troubleshooting

| Symptom | Fix |
|---|---|
| `no PHP 8.3+ CLI found` | cPanel > MultiPHP Manager: set PHP 8.3+; re-run with `--php=/opt/cpanel/ea-php83/root/usr/bin/php` |
| `missing PHP extensions` | cPanel > Select PHP Version > Extensions (tick them), or ask the host |
| `cannot connect to the database` | the user must be added to the database with ALL PRIVILEGES; use the full prefixed names |
| `/up` does not load | check the subdomain document root is `wagw/current/public` and AutoSSL has run |
| Sign-in does nothing | the site must be on https (secure session cookies) |
| Messages stay queued | the cron job is missing or failing: Monitoring shows "Runner stalled" |
| Webhook verification fails | the verify token in Meta must equal `WAGW_META_VERIFY_TOKEN`; run `php artisan config:cache` after editing `.env` |

## Publishing a release (developers)

Bump `Config::ADDON_VERSION`, then tag: `git tag v0.1.1 && git push origin v0.1.1`. CI builds the packages and
creates the GitHub Release with `wagw-central-*.tar.gz`, `wagw-whmcs-addon-*.zip`, `SHA256SUMS` and `bootstrap.sh`;
the bootstrapper picks up the latest release. Without CI, build locally and run
`gh release create v0.1.1 dist/*.tar.gz dist/*.zip dist/SHA256SUMS dist/bootstrap.sh --generate-notes`.

## Building the packages (developers)

On a build machine with PHP 8.3+, Composer and the PHP zip extension:

```bash
deploy/package.sh
# dist/wagw-central-<version>.tar.gz, dist/wagw-whmcs-addon-<version>.zip, dist/SHA256SUMS
```

`deploy/deploy.sh` remains available for pushing releases from a developer machine over SSH.
