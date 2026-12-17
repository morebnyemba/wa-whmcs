# WHMCS WhatsApp Notification & Messaging Gateway

Sends WHMCS events (invoices, payments, services, domains, tickets) to customers on WhatsApp and gives staff a shared
inbox for replies, across one or more WHMCS installations, on existing cPanel hosting.

| Part | Folder |
|---|---|
| Central dashboard (Laravel) | `central/` |
| WHMCS addon module | `whmcs-addon/modules/addons/wagw/` |
| Installer, bootstrapper and packaging | `deploy/wagw-setup.php` and `deploy/wagw-addon-setup.php` (browser), `deploy/install.sh`, `deploy/bootstrap.sh`, `deploy/package.sh` |
| Host check | `tools/hostcheck/hostcheck.php` |

**Install the central dashboard** on a cPanel account: upload `wagw-setup.php` from the latest
[release](https://github.com/morebnyemba/wa-whmcs/releases/latest) to the subdomain and open it in your browser, or
from cPanel > Terminal:

```bash
curl -fsSL https://raw.githubusercontent.com/morebnyemba/wa-whmcs/main/deploy/bootstrap.sh | bash -s -- \
  --url=https://wagw-central.credible.host --install-cron
```

It downloads the latest [release](https://github.com/morebnyemba/wa-whmcs/releases), checks its SHA-256 and runs
the installer. For each WHMCS site, upload `wagw-addon-setup.php` from the same release to the WHMCS root and open it in your browser. Full steps:
[docs/install/INSTALL.md](docs/install/INSTALL.md) (central dashboard) and
[docs/install/WHMCS_SETUP.md](docs/install/WHMCS_SETUP.md) (each WHMCS site).
Recommended WhatsApp templates: [docs/templates/WHATSAPP_TEMPLATES.md](docs/templates/WHATSAPP_TEMPLATES.md).

Developed by [Slyker Tech Web Services](https://slykertech.net).
