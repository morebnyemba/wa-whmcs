# Runbook: read-only WHMCS API role for the gateway

The central app reads WHMCS through the External API for two things only: the customer information panel
(T-19, FR-12) and the client search fallback when linking a conversation (T-16). It never writes to WHMCS
and never reads the WHMCS database (ADR-008). Give it a credential that can do nothing else.

Do this once per WHMCS installation (WHMCS-1 and WHMCS-2). Command names and menu paths are `[VERIFY]`
against the WHMCS version you run.

## 1. Create the API role

WHMCS admin area: Configuration > System Settings > Manage API Credentials > API Roles > Create API Role.

- Name: `wagw-readonly`
- Allowed API actions: tick only these five, nothing else:

| Command | Used for |
|---|---|
| `GetClients` | Client search when linking a conversation |
| `GetClientsDetails` | Fetching one client when linking by WHMCS client id |
| `GetClientsProducts` | Panel: services |
| `GetClientsDomains` | Panel: domains |
| `GetInvoices` | Panel: unpaid invoices |

The list is also in code: `App\Domain\Integrations\WhmcsApiClient::READ_COMMANDS`. If that constant changes,
update this runbook and the role.

Do not tick any Add*, Update*, Delete*, Accept*, Module*, Send* or Create* action, nor `GetAdminDetails`,
`DecryptPassword`, `GetPaymentMethods` or anything under Authentication.

## 2. Create the credential

Manage API Credentials > Generate New API Credential:

- Admin user: a dedicated admin account (for example `wagw-api`) whose own admin role is as limited as
  WHMCS allows. The API role, not the admin role, decides what the credential may call.
- API role: `wagw-readonly`.
- Copy the identifier and secret. WHMCS shows the secret once.

## 3. Restrict by IP

Configuration > System Settings > General Settings > Security > API IP Access Restriction: add only the
central host's outbound IP. On the shared cPanel account this is the server's own IP for WHMCS-1; for
WHMCS-2 it is the public IP the central host connects from.

## 4. Store it in the gateway

Central dashboard: Settings > Installations > (installation) > WHMCS API identifier and secret. They are
saved in encrypted columns (`installations.whmcs_api_identifier_enc`, `whmcs_api_secret_enc`), never in
files, and are never shown again or logged.

Optional settings in `.env`:

| Key | Default | Meaning |
|---|---|---|
| `WAGW_WHMCS_CONNECT_TIMEOUT` | 5 | Connect timeout, seconds |
| `WAGW_WHMCS_TIMEOUT` | 10 | Total timeout per API call, seconds |
| `WAGW_WHMCS_ADMIN_PATH` | `admin` | WHMCS admin folder name, for the "Open profile in WHMCS" link |

## 5. Check it

Open any matched conversation. The customer panel should list services, domains and unpaid invoices.
If it says "WHMCS unreachable", check the IP restriction and the WHMCS URL; if it says "not configured",
the credential is missing on the installation. Panel data is cached for 5 minutes; use Refresh to reload.

## Rotation

Generate a new credential under the same role, save it in Settings > Installations, confirm the panel
loads, then delete the old credential in WHMCS.
