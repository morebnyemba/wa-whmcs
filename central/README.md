# WhatsApp Gateway — central dashboard

The Laravel app that sends WHMCS notifications on WhatsApp (Meta Cloud API), receives replies and hosts the team
inbox. It runs on a cPanel account with a one-minute cron: no VPS, Redis, queue worker or Node.

- Install: [../docs/install/INSTALL.md](../docs/install/INSTALL.md) (or `INSTALL.md` in the release package)
- WHMCS setup: [../docs/install/WHMCS_SETUP.md](../docs/install/WHMCS_SETUP.md)
- Architecture: [../docs/architecture/whmcs-whatsapp-gateway/ARCHITECTURE.md](../docs/architecture/whmcs-whatsapp-gateway/ARCHITECTURE.md)

Development: `composer install`, `php artisan test`, `php vendor/bin/pint`.

Developed by [Slyker Tech Web Services](https://slykertech.net).
