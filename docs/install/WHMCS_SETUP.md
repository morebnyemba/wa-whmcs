# Configuring WHMCS for the WhatsApp Gateway

Do these steps **on each WHMCS installation** (WHMCS-1 and WHMCS-2). The central dashboard must already be
installed ([INSTALL.md](INSTALL.md)) and you need, from its **Settings > Installations > Add installation**:

- the **Installation ID** (26 characters)
- the **Signing secret** (64 hex characters, shown once)
- the **SSO secret** (64 hex characters, shown once; optional)

The addon never contacts WhatsApp itself and never slows WHMCS down: hooks only write a row to a local table, and a
cron script sends those rows to the central dashboard.

*Developed by Slyker Tech Web Services, https://slykertech.net*

> Menu names below are for WHMCS 8 and 9 (Configuration = the wrench icon). Where your version differs, the
> setting has the same name. Items marked **[VERIFY]** depend on your WHMCS setup.

**Requirements:** WHMCS 8.x or 9.x, PHP 8.2+ with curl, the WHMCS system cron running, outbound https to the dashboard.

---

## 1. Add two client custom fields

Configuration > System Settings > **Custom Client Fields** > Add:

| Field name | Type | Settings |
|---|---|---|
| WhatsApp number | Text Box | Description: "Number on WhatsApp, with country code (e.g. +263 77 123 4567)". Tick **Show on Order Form**. Leave **Admin Only** unticked so clients can edit it. Validation (optional): `/^\+?[0-9 ()-]{7,20}$/` |
| WhatsApp updates | Tick Box | Description: "Send me account updates (invoices, payments, services, tickets) on WhatsApp. Reply STOP to opt out." Tick **Show on Order Form**. |

Save, then note each field's **ID**. In the Custom Client Fields list, hover over or inspect the field: the ID is the
number in its form name (`fieldname[12]` means ID 12). **[VERIFY]** your version shows the ID the same way; your
developer can also read it from the `tblcustomfields` table.

Why: the gateway sends only to clients who ticked *WhatsApp updates* (consent is required by default). If the
WhatsApp number is blank, the client's phone number is used.

## 2. Install the addon

**Easiest, from the browser:**

1. Download `wagw-addon-setup.php` from the latest [release](https://github.com/morebnyemba/wa-whmcs/releases/latest).
2. cPanel > **File Manager**: upload it to the WHMCS root folder (the one with `init.php` and `configuration.php`).
3. Open `https://<your WHMCS address>/wagw-addon-setup.php`. It writes a setup key next to itself, as
   `wagw-addon-setup.key.php`. Open that file in File Manager and paste the 32-character key into the page.
4. Click **Install**. It downloads `wagw-whmcs-addon-<version>.zip` from the release, checks its SHA-256, puts
   `modules/addons/wagw/` in place, then deletes itself and the key. The finish page links straight to
   Addon Modules (it follows a renamed admin folder) and shows the dispatcher cron line for step 5.

To **upgrade** later, upload it again and click **Upgrade**. The old folder is moved aside before the new one goes
in, so WHMCS never sees a half-copied module. Settings live in the WHMCS database and are kept; open the addon
once afterwards so WHMCS runs its upgrade step.

**Or by hand:**

1. Unzip `wagw-whmcs-addon-<version>.zip` on your computer. It contains `modules/addons/wagw/`.
2. Upload the `wagw` folder to `<WHMCS root>/modules/addons/` (cPanel File Manager or FTP), so you have
   `<WHMCS root>/modules/addons/wagw/wagw.php`.

## 3. Activate and configure

Configuration > System Settings > **Addon Modules** > *WhatsApp Gateway* > **Activate**, then **Configure**:

| Setting | Value |
|---|---|
| Central URL | the dashboard URL, e.g. `https://wagw-central.credible.host` (https, no path) |
| Installation ID | from the dashboard |
| Signing secret | from the dashboard |
| SSO secret | from the dashboard (optional: enables one-click sign-in to the inbox) |
| Capture events | ticked (untick to pause all capture instantly) |
| WhatsApp number custom field ID | the ID of *WhatsApp number* from step 1 |
| WhatsApp consent custom field ID | the ID of *WhatsApp updates* from step 1 |
| Payment failed email templates | names of your email templates that mean a payment failed, one per line, e.g. `Credit Card Payment Failed` **[VERIFY]** in Configuration > Email Templates |
| Domain reminder email templates | names of your domain renewal reminder templates, one per line, e.g. `Upcoming Domain Renewal Notice` **[VERIFY]** |
| Dispatch batch size | `50` |
| Access Control | tick the admin roles allowed to open the addon page (e.g. Full Administrator) |

Save Changes. Activation creates the addon's tables (`mod_wagw_outbox`, `mod_wagw_log`, `mod_wagw_state`).
Deactivating later keeps them, so no events are lost.

## 4. Test the connection

Addons > **WhatsApp Gateway**. The page shows the configuration status, the central dashboard's status and the
integration log. Click **Test Connection**: a green result names this installation as the dashboard knows it and shows the clock skew between the servers (orange means the clocks drift; fix NTP). If it fails:

| Message | Fix |
|---|---|
| invalid signature / unknown installation | re-copy the Installation ID and Signing secret (rotate the secret in the dashboard if it was lost) |
| stale timestamp | the server clocks differ by more than 5 minutes: ask the host to enable NTP |
| connection failed / timeout | the Central URL is wrong, or this server cannot reach it over https |
| installation disabled | enable the installation in the dashboard (Settings > Installations) |

## 5. Add the dispatcher cron

The addon installer (`wagw-addon-setup.php`) adds this cron job itself when the server lets PHP run `crontab`
("Add the cron job for me" is ticked by default), and its last page shows the exact line with a **Copy** button.
The line ends in `# wagw-addon <WHMCS folder>`, so each WHMCS install on the account keeps its own line, and
running the installer again replaces it instead of adding another.

Otherwise, on the cPanel account that hosts **this WHMCS**: cPanel > **Cron Jobs** > Once Per Minute:

```
* * * * * /opt/cpanel/ea-php83/root/usr/bin/php -q /home/CPUSER/public_html/modules/addons/wagw/cron/dispatch.php >/dev/null 2>&1
```

- Replace the PHP path with your PHP 8.2+ binary and the path with your WHMCS root (use the real folder if WHMCS
  is in a subfolder, e.g. `public_html/billing`).
- If the `modules` folder is a symlink, prefix the command with `WAGW_WHMCS_ROOT=/home/CPUSER/public_html `.
- The script prints a one-line JSON summary and exits 0 when all is well (run it once by hand to check).
- WHMCS's own system cron also triggers a dispatch as a fallback, so keep it running too.

On its first runs the dispatcher also **backfills your existing clients** to the dashboard (200 per run), so
incoming WhatsApp messages can be matched to clients. It finishes on its own; the dashboard's Monitoring page shows the installation's last event and backlog.

## 5a. Invoice PDFs (on by default)

Invoice notifications can attach the invoice PDF and a View invoice button. The addon makes the PDF with WHMCS's own invoice generator during its cron run and sends it to the dashboard, which keeps it for 35 days. To stop sending PDFs from this WHMCS site, tick **Do not send invoice PDFs** in the addon settings: invoice notifications then go as text.

If the addon log says `pdfInvoice() is not available`, this WHMCS version doesn't offer the generator to modules; notifications fall back to text.

## 5b. WhatsApp panel on the client page

The client summary page in WHMCS shows a **WhatsApp notifications** panel with the client's recent events. **Send on WhatsApp** asks the dashboard to send that notification now, or again if it already went. Consent and opt-outs still apply; when nothing can be sent, the page says why.

## 6. Customer panel: read-only API credential (recommended)

The dashboard shows each client's services, domains and unpaid invoices next to a conversation. It reads them
through the WHMCS API with a **read-only** credential:

1. Configuration > System Settings > **Manage API Credentials** > **API Roles** > Create: name `wagw-readonly`,
   allow only `GetClients`, `GetClientsDetails`, `GetClientsProducts`, `GetClientsDomains`, `GetInvoices`.
2. **API Credentials** > Generate New: pick a dedicated admin user (e.g. `wagw-api`) and the `wagw-readonly`
   role. Copy the identifier and secret (the secret is shown once).
3. Configuration > System Settings > General Settings > Security > **API IP Access Restriction**: add the IP of the
   server hosting the dashboard.
4. In the dashboard: Settings > Installations > *Edit this installation* > paste the **WHMCS API identifier** and
   **secret**, Save.

Full details: `docs/runbooks/whmcs-api-role.md`.

## 7. One-click sign-in from WHMCS (optional)

With the SSO secret set (step 3), staff can open the inbox from WHMCS without a second password:

1. In the dashboard: Settings > **Admins** > edit the staff member > enter their **WHMCS admin id** for this
   installation (Configuration > System Settings > Administrator Users: the ID in the edit link).
2. In WHMCS: Addons > WhatsApp Gateway > **Open Inbox**. A sign-in link valid for about a minute opens the dashboard.

Staff without a mapping get a "not linked" page and can still sign in with their dashboard password.

## 8. Check it works

1. In the dashboard, **Monitoring** shows this installation with a recent **Last heartbeat** within a minute or two.
2. Create a test client (or edit yours) with a WhatsApp number and **WhatsApp updates** ticked.
3. Make sure the matching rule is enabled in the dashboard (Settings > Rules), e.g. *Invoice created*, with an
   approved template.
4. Create an invoice for the test client. Within a minute or two the message appears in **Notifications**
   (Accepted, then Delivered and Read) and on the phone.
5. Reply from the phone: the reply appears in the dashboard **Inbox**.

## Events the addon captures

| WHMCS action | Event | Default rule |
|---|---|---|
| Client registers | `client.created` | Account created |
| Invoice created | `invoice.created` | Invoice created |
| Invoice payment reminder | `invoice.reminder` | Payment reminder |
| First/second/third overdue notice | `invoice.overdue` | Invoice overdue |
| Invoice paid | `invoice.paid` | Payment received |
| Payment failed (email template) | `payment.failed` | Payment failed |
| Service created / suspended / unsuspended / terminated | `service.*` | Service activated, suspended, reactivated, terminated |
| Domain registered / renewed | `domain.registered`, `domain.renewed` | Domain registered, renewed |
| Domain renewal reminder (email template) | `domain.expiry_reminder` | Domain expiry notice |
| Staff reply on a ticket | `ticket.replied` | Ticket reply (the reply text is never sent) |

Only allowlisted fields leave WHMCS: names, contact numbers, invoice/service/domain/ticket identifiers, amounts,
dates and ticket subjects. Never passwords, card data, API keys or ticket message bodies.

## Pausing or removing

- **Pause:** untick *Capture events* (step 3). Nothing new is recorded; queued events still send.
- **Stop sending one kind of message:** disable its rule in the dashboard.
- **Remove:** remove the cron line, then Deactivate the addon. Its tables stay; drop `mod_wagw_*` by hand only if
  you are sure.

## Heartbeat says "never" or Test Connection says "Blocked by the dashboard's hosting"

The addon sends a heartbeat at the end of each dispatcher run (step 5), so first check that the dispatcher cron runs.
If it does, the dashboard's hosting is probably intercepting the addon's calls with a bot check ("One moment, please…"):
Test Connection then says **Blocked by the dashboard's hosting**, and Settings > WhatsApp > **Run connection self-test**
in the dashboard shows it too. Ask the dashboard's host to exclude `/api/v1/` and `/webhooks/meta` on the dashboard
subdomain from bot protection and browser-verification challenges. Events are retried meanwhile, not lost.
