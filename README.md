# Lapis Agency Dashboard

Multi-site monitoring dashboard for agencies managing multiple **Lapis CMS** client sites. Polls each client site's built-in `/up` health endpoint, tracks rolling uptime and latency, surfaces Lapis/PHP versions, backup freshness, and doctor warnings, and alerts only on state transitions (`ok`/`warn` → `down` and recovery).

## Installation

Install the package into your agency's hub Lapis site:

```bash
composer require lapis/agency-dashboard
./lapis migrate
```

Lapis discovers the plugin automatically (no configuration needed).

## Connecting Client Lapis Sites

Every Lapis CMS site ships with a `/up` health endpoint:

- **Anonymous (`GET /up`)**: returns `{"status":"ok"}` (`200`) or `{"status":"error"}` / `{"status":"maintenance"}` (`503`).
- **Authenticated (`Authorization: Bearer <LAPIS_API_KEY>`)**: returns full `Doctor` check results (PHP version, updates/advisories, backup freshness, storage checks, security configuration).

On each client site, set a strong key (at least 16 characters) in `.env`:

```dotenv
LAPIS_API_KEY=your-long-random-client-api-key
```

Then register the client site on your agency dashboard (keys are stored encrypted with `SIGNING_KEY` and are never returned by any read API):

```bash
./lapis agency:add "Acme Corp" https://acme.example.com --key=your-long-random-client-api-key
```

## CLI Commands

```bash
# Add a client site (API key optional)
./lapis agency:add "Acme Corp" https://acme.example.com --key=...

# Check one site or all sites immediately (scheduled every 5 minutes via schedule:run)
./lapis agency:check
./lapis agency:check acme-corp

# Print current overview across all monitored sites
./lapis agency:status

# Remove a site and its check history
./lapis agency:remove acme-corp
```

### Scheduled Monitoring

`agency:check` is registered with Tempest's scheduler to run every 5 minutes. Make sure your server runs Lapis's cron entry:

```cron
* * * * * cd /path/to/agency-hub && php ./lapis schedule:run >> /dev/null 2>&1
```

Old check history rows (> 30 days) are pruned automatically on every check.

## State-Change Alerting

When a site transitions from `ok`/`warn` to `down` or recovers from `down` to `ok`/`warn` (never flooding on repeated `down → down` checks):

1. Lapis dispatches the `Lapis\AgencyDashboard\SiteStatusChanged` event.
2. If `AGENCY_ALERT_WEBHOOK` is set in `.env`, a JSON webhook payload is posted automatically:

```dotenv
AGENCY_ALERT_WEBHOOK=https://hooks.example.com/agency-alerts
```

## Editor Panel & Component

- **Editor panel**: Signed-in admins can open **More → Agency Dashboard** to view all sites, trigger checks, add sites, or remove sites. All `/_lapis/api/agency/*` endpoints require admin (`settings`) permissions and `X-Lapis-Token` CSRF headers on writes.
- **View component**: Render the status overview on any internal page with `<x-agency-dashboard />`.

## MCP Tools (Lapis CMS 1.3+)

When Lapis CMS's Model Context Protocol server (`./lapis mcp` or `POST /_lapis/mcp`) is enabled, this plugin registers two admin-only (`settings` ability) tools:

- **`agency_sites_list`** *(read-only, idempotent)*: lists all monitored sites with status, uptime %, latency, Lapis/PHP versions, backup freshness, doctor issue counts, and summary totals (`total`, `healthy`, `degraded`, `down`, `unknown`). Stored `api_key` values are never exposed.
- **`agency_site_check`** *(write, idempotent)*: triggers an immediate `/up` health check for one site (optional `slug` argument) or all monitored sites when `slug` is omitted.
