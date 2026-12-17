# WHMCS WhatsApp Notification & Messaging Gateway

Sends WHMCS events (invoices, payments, services, domains, tickets) to customers on WhatsApp and gives staff a shared
inbox for replies, across one or more WHMCS installations, on existing cPanel hosting.

| Part | Folder |
|---|---|
| Central dashboard (Laravel) | `central/` |
| WHMCS addon module | `whmcs-addon/modules/addons/wagw/` |
| Installer and packaging | `deploy/install.sh`, `deploy/package.sh` |
| Host check | `tools/hostcheck/hostcheck.php` |

**Get started:** build the packages with `deploy/package.sh`, then follow
[docs/install/INSTALL.md](docs/install/INSTALL.md) (central dashboard) and
[docs/install/WHMCS_SETUP.md](docs/install/WHMCS_SETUP.md) (each WHMCS site).
Recommended WhatsApp templates: [docs/templates/WHATSAPP_TEMPLATES.md](docs/templates/WHATSAPP_TEMPLATES.md).

Developed by [Slyker Tech Web Services](https://slykertech.net).
