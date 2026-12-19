# Installing the central dashboard

The central dashboard is the Laravel app that sends WhatsApp notifications, receives replies and hosts the inbox.
It runs on **one cPanel account** (the WHMCS-1 account in the architecture) on a subdomain such as
`wagw-central.credible.host`. No VPS, Redis, queue worker or Node is needed: a one-minute cron does the background work.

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
| Subdomain | e.g. `wagw-central.credible.host`, with AutoSSL (https is required) |
| Package | `wagw-central-<version>.tar.gz` (build it with `deploy/package.sh`, see the end of this guide) |

---

## Step 1: Create the database

cPanel > **MySQL Databases**:

1. Create a database, e.g. `wagw` (cPanel names it `cpuser_wagw`).
2. Create a user, e.g. `wagw`, with a strong password. Note the full names cPanel shows.
3. **Add User To Database** and tick **ALL PRIVILEGES**.

## Step 2: Run the installer

### Easiest: the browser installer (no Terminal needed)

1. Download `wagw-setup.php` from the latest [release](https://github.com/morebnyemba/wa-whmcs/releases/latest).
2. cPanel > **Domains**: create `wagw-central.credible.host` (its document root can stay as cPanel suggests),
   then **SSL/TLS Status** > **Run AutoSSL** so the setup page is served over https.
3. cPanel > **File Manager**: upload `wagw-setup.php` into that subdomain's document root.
4. Open `https://wagw-central.credible.host/wagw-setup.php`. It writes a setup key next to itself, as
   `wagw-setup.key.php` (a new one whenever the file is missing). Open that file in File Manager (View or Edit) and
   paste the 32-character key into the page. Opened in a browser it shows nothing, so only someone with access to
   the hosting account can unlock the installer. If that folder isn't writable, the key goes to your home folder
   instead, and if neither works the page says why.
5. Follow the steps: server checks, settings (URL, database from step 1, first admin), download (checked against
   the release's SHA-256), unpack, database and admin, go live.

The app goes to `~/wagw` (outside the web root, as `releases/`, `shared/`, `current`). The document root gets a small
`index.php` that runs the app, Laravel's `.htaccess` rules in a marked block (cPanel's own lines are kept), and
copies of the app's `assets/`, `favicon.ico` and `robots.txt` (copies, not links: many shared hosts won't serve
files through links; `.wagw-public` lists what the installer owns), so step 3 below is optional with this method.
If styles ever go missing, open the installer and click **Refresh web folder**. An
existing `index.php` is renamed, not deleted. When it finishes, the installer deletes itself and the setup key,
and shows the cron line to add in cPanel > **Cron Jobs**.

To upgrade, upload `wagw-setup.php` again and open it: it finds the install and offers **Upgrade** (backup,
maintenance mode, migrations, switch, previous release kept). If a step fails, the page says why and the site is
taken out of maintenance mode again. Each step is its own page load, so it fits shared-hosting time limits; the
unpack step is the longest.

### Or: the bootstrapper (cPanel Terminal, one command)

In cPanel > **Terminal** (or SSH), from your home folder:

```bash
curl -fsSL https://raw.githubusercontent.com/morebnyemba/wa-whmcs/main/deploy/bootstrap.sh | bash -s -- \
  --url=https://wagw-central.credible.host --install-cron
```

The bootstrapper downloads `wagw-central-<version>.tar.gz` and `SHA256SUMS` from the latest
[GitHub Release](https://github.com/morebnyemba/wa-whmcs/releases), refuses the package if its SHA-256 doesn't
match, unpacks it to `~/wagw-installer/`, then runs `install.sh`, which asks the questions below. Every
`install.sh` option works on it too. Later:

```bash
curl -fsSL https://raw.githubusercontent.com/morebnyemba/wa-whmcs/main/deploy/bootstrap.sh | bash -s -- --upgrade
```

Other options: `--version=0.1.0` to pin a release, `--package=URL --sha256=HEX` for a package you host yourself,
`--download-only` to unpack without installing. Prefer to read a script before running it? Download it with
`curl -fsSLO …/bootstrap.sh`, read it, then `bash bootstrap.sh --url=https://wagw-central.credible.host`.
(If the repository is ever made private again, `export GITHUB_TOKEN` with a read-only token first.)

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

- the dashboard URL, e.g. `https://wagw-central.credible.host`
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
WAGW_DB_PASSWORD='…' bash install.sh --non-interactive --yes --url=https://wagw-central.credible.host \
  --db-name=cpuser_wagw --db-user=cpuser_wagw --admin-email=you@example.com --install-cron
# then create the admin:  cd ~/wagw/current && php artisan wagw:admin:create you@example.com
```

## Step 3: Point the subdomain at the app

cPanel > **Domains** > Create A New Domain (or edit the existing subdomain):

- Domain: `wagw-central.credible.host`
- **Document Root**: `wagw/current/public` (untick "Share document root" if shown)

Then cPanel > **SSL/TLS Status** > **Run AutoSSL**. Open `https://wagw-central.credible.host/up` (it should load) and
`https://wagw-central.credible.host/login`, and sign in with the admin from step 2.

> If your host does not allow a document root outside `public_html`, ask them to allow it or to symlink the
> subdomain folder to `~/wagw/current/public`. Never put the whole app inside `public_html`: only `public/` may be
> served.

## Step 4: Add the cron job

The browser installer (`wagw-setup.php`) adds the cron job itself when the server lets PHP run `crontab`, and
always shows the exact line on its last page with a **Copy** button. It works out the command-line PHP of the
same version as the site and the real app folder, and replaces an older wagw line instead of adding a second one.
If you used `install.sh` without `--install-cron`, or the installer says to add it yourself, go to cPanel >
**Cron Jobs** > Add New Cron Job, **Once Per Minute**, and paste the line it gave you, for example:

```
* * * * * /opt/alt/php84/usr/bin/php /home/CPUSER/wagw/current/artisan schedule:run >/dev/null 2>&1 # wagw-central
```

**CloudLinux website isolation.** If the site uses CloudLinux Isolates, PHP running for the website writes your
home folder into a private copy (`~/.cagefs/websites/<id>/home`) that cron and Terminal don't see, so `~/wagw`
seems to be missing. The installer detects this and runs the job inside the site's isolation instead:

```
* * * * * cagefs_enter_site wagw-central.example.com /opt/alt/php84/usr/bin/php /home/CPUSER/wagw/current/artisan schedule:run >/dev/null 2>&1 # wagw-central
```

Use the exact line the installer printed (it has your paths). The scheduler runs the message runner every minute,
alerts every 5 minutes, template sync, pruning and backups. Do not add `queue:work` or any long-running process.

## Step 5: Connect WhatsApp (Meta Cloud API)

In Meta Business Suite / developers.facebook.com:

1. A Meta app with the **WhatsApp** product, your WhatsApp Business Account (WABA) and the phone number registered
   for the Cloud API (the number must not be active in the WhatsApp phone app).
2. A **System User** with a permanent access token that has `whatsapp_business_messaging` and
   `whatsapp_business_management` on the WABA.
3. In the dashboard, open **Settings > WhatsApp** (super admins) and paste the **access token**, the **app secret**
   (App settings > Basic) and the **WhatsApp Business Account ID**, then **Save credentials**. They are stored
   encrypted and never shown again (ADR-013); values saved there take priority over `.env`, so no `config:cache`
   is needed.
4. On the same page click **Generate a new verify token** and copy it (shown once). In Meta > your app >
   WhatsApp > Configuration set the callback URL to `https://wagw-central.credible.host/webhooks/meta`, paste the
   token, **Verify and save**, and subscribe to **messages** and **message_template_status_update**.
5. Click **Test and list numbers**, then **Add** next to your number (shared by all installations, or only one).
   This replaces `php artisan wagw:number:add`.
6. Under **Register and connect**: **Subscribe this app** (step 3; without it Meta sends no message webhooks),
   enter the number's 6-digit PIN and click **Register** (registers it with the Cloud API; if the number already
   has two-step verification, use that PIN), then **Run webhook self-test** (step 2).

If the self-test says your hosting is blocking Meta (a "One moment, please…" or "verifying your browser" page, or a
403 that isn't from the app), ask your host to exclude `/webhooks/meta` **and `/api/v1/`** on this subdomain from bot
protection, CAPTCHA and browser-verification challenges for GET and POST, and to allow the `facebookexternalua` user
agent. Until they do, Meta's webhooks don't arrive and the WHMCS addon's events and heartbeat are intercepted (events
are retried, not lost; the installation's heartbeat shows "never").

You can still put the same values in `~/wagw/shared/.env` instead (`WAGW_META_ACCESS_TOKEN`, `WAGW_META_APP_SECRET`,
`WAGW_META_VERIFY_TOKEN`, `WAGW_META_WABA_ID`, then `php artisan config:cache`); the page shows where each value
comes from. Set `WAGW_META_MESSAGING_LIMIT` (your current tier) and `WAGW_ALERT_EMAIL` in `.env`.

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
3. **Settings > Templates > Submit recommended to Meta** sends the 14 recommended templates for Meta's review
   (wording in [WHATSAPP_TEMPLATES.md](../templates/WHATSAPP_TEMPLATES.md)). They show as PENDING until Meta approves them, usually
   within minutes; **Sync from Meta now** refreshes their status. Templates of your own are created in WhatsApp Manager.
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
| Forgot an admin password | Upload `wagw-setup.php` again, unlock it and use **Reset an admin's password** (also clears the sign-in lockout and signs that admin out). With Terminal: `cd ~/wagw/current && php artisan wagw:admin:password you@example.com` (add `--activate` for a disabled account). There is no emailed reset link by design. |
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
