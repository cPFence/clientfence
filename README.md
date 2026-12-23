<h1>
  <img src="branding/clientfence-banner.png" alt="ClientFence by cPFence is open source: free billing and client portal for hosting businesses">
</h1>

The open-source billing platform built for hosting providers.
100% free. Open source. Your infrastructure, your rules.

ClientFence is a free, open-source billing and client management system for hosting businesses.
Clients manage invoices, payments, orders, domains, hosting accounts and support tickets in one place.

- **Download:** the latest release from [GitHub Releases](https://github.com/cPFence/clientfence/releases/latest)
  (the zip and its SHA-256).
- **Documentation:** [clientfence.com/docs](https://clientfence.com/docs/), from installing to
  moving from [WHMCS](https://clientfence.com/docs/getting-started/import-from-whmcs/),
  [Upmind](https://clientfence.com/docs/getting-started/import-from-upmind/),
  [Blesta](https://clientfence.com/docs/getting-started/import-from-blesta/),
  [ClientExec](https://clientfence.com/docs/getting-started/import-from-clientexec/),
  [FOSSBilling](https://clientfence.com/docs/getting-started/import-from-fossbilling/),
  [Paymenter](https://clientfence.com/docs/getting-started/import-from-paymenter/) or
  [HostFact](https://clientfence.com/docs/getting-started/import-from-hostfact/).
- **Demo:** [demo.clientfence.com](https://demo.clientfence.com/login) (changes are not saved).
- **Community:** [ClientFence forum](https://community.cpfence.app/t/clientfence), for setup help
  and usage questions.

## Features

- **Client and admin areas** with light and dark modes and 51 language options, including
  regional variants. Arabic, Hebrew, Persian and Urdu use right-to-left layouts. Palisade is the
  default client theme. The admin area has a sidebar, a dashboard and Ctrl+K search. Set the portal's
  time zone and date format.
- **Accounts and security** include authorized users with permissions and account switching,
  staff groups, passkeys, two-factor sign-in, Google sign-in for clients, sign-in rules and
  history, and staff review of client ID documents. Optional privacy tools let clients export their data and request deletion.
- **Billing** includes quotes, part payments, credit, part refunds, payment receipts, payment
  method fees, tax-inclusive pricing and EU VAT reverse charge. Pay several invoices at once.
  View PDF account statements, 10 reports and monthly recurring revenue. Sync approved invoices,
  clients, payments and refunds to [Xero, FreeAgent or QuickBooks Online](https://clientfence.com/docs/clients-and-billing/accounting-sync/).
- **Payments** use 11 built-in gateways. These include Stripe (cards and Direct Debit),
  PayPal, PayPal Auto-Pay, PayTabs, eWAY, Mollie, GoCardless, PayU (India), CCAvenue and
  two manual gateways (Custom and CustomConvert). Supported saved methods pay invoices
  automatically, on the due date by default or earlier if staff choose.
- **Store and orders** include configurable options, custom forms and client fields, fixed prices
  per currency, categories with their own links and payment methods, and new-client promotions.
  Manage product changes, prorated upgrades, one-time add-ons, bulk price updates,
  cancellation requests and failed actions.
  An affiliate program and an EU contract withdrawal form can be enabled.
- **Hosting** supports 10 control panels. They are Enhance, WHM (cPanel), Plesk, DirectAdmin,
  CWP, Hestia Control Panel, Dashmox, NovaPanel, CyberPanel and OpenPanel (OpenPanel Enterprise,
  through OpenAdmin). Use server groups
  to place new accounts. Enhance adds client hosting pages with backups, daily status checks
  and optional server group selection at checkout.
- **Domains** have a client page, TLD price sync, and optional daily registrar sync and transfer
  tracking where the registrar supports it.
  Staff can set renewal prices per domain and align billing dates with expiry. The 22 registrar
  integrations are CentralNic Reseller, ConnectReseller, Dynadot, Enom, Internet.bs, INWX,
  Namecheap, NameSilo, NetEarthOne, Nominet, Openprovider, OpenSRS, OVHcloud, Porkbun,
  Realtime Register, Resell.biz, ResellerClub, ResellerID, Spaceship, Subreg, Synergy Wholesale
  and WebHosting|4U. Email opens support tickets for manual registrar work; Custom records
  domain actions locally.
- **DNS hosting** is a separate product with client record editing, including SRV and CAA,
  at Cloudflare, PowerDNS, Hetzner DNS, ClouDNS, DigitalOcean and deSEC.
- **Software licences and API keys** support client IP limits that add-ons can raise.
  Software licences also support per-unit billing and can answer WHMCS Licensing Addon checks
  when that is turned on for the product.
- **Support** includes ticket attachments, CC recipients, email-to-ticket, per-help-desk email,
  merge and escalation rules. Staff and signed-in clients keep reply drafts in their browser, and
  the reply form warns when a new reply arrived while they were writing. Encrypted
  ticket secrets require separate staff permission. A knowledge base and a network status page
  are included.
- **Communications and extensions** include scheduled mass mail, announcements, custom pages,
  cookie consent, embeds and SEO tools. Staff alerts can go to Slack, Discord, Google Chat or Telegram.
- **Migration** has seven importers that bring over records such as clients, products, services,
  domains, invoices, payments and tickets, depending on the source. They use database or API access
  and give CSV plans and audit files.
- **Maintenance** includes System Health, scheduled database backups and optional file backups
  to cloud storage. The daily release check only reads the ClientFence release feed (the request names just
  the ClientFence version), and can be turned off in System → Update ClientFence. Staff who can install
  updates receive new release notices in the bell, on the dashboard and by email. Cron also downloads
  free IP location databases from GitHub. Nothing else calls home: no telemetry, extension directory
  or error reports.

## Requirements

- PHP 8.3, 8.4 or 8.5 (64-bit), with the curl, dom, gd, iconv, intl, json, openssl,
  pdo_mysql, xml and zlib extensions. mbstring and OPcache are recommended.
- MySQL or MariaDB.
- Apache, LiteSpeed or OpenLiteSpeed with `.htaccess` rewrites enabled, or Nginx with
  [its server block](https://clientfence.com/docs/getting-started/nginx/).
- Cron, to run the scheduled tasks every five minutes.

## Building a release

Build the release with Docker from the repository root:

```bash
docker buildx build --target release-artifact --output type=local,dest=build/release .
```

`build/release` then holds the files to upload.

## Installing

1. Create an empty MySQL or MariaDB database and a user for it.
2. Upload the release files to the document root of a domain or subdomain (not a
   subfolder). Include `.htaccess`: some upload tools skip files whose name starts with a dot.
3. Open `https://your-domain/install/` and follow the installer.
4. Follow the installer's final steps. Remove the `install` folder if it is still there and set
   `config.php` to mode `600`, owned by the user that runs PHP for the site. Add the cron line
   to that user's crontab.

   ```text
   */5 * * * * php /path/to/clientfence/cron.php
   ```

5. In the admin area, use [Quick setup](https://clientfence.com/docs/getting-started/quick-setup/)
   to set up branding, payments and a first product. The store starts closed.

## Upgrading

In **System → Update ClientFence**, read the release notes. If the page lists files changed on
this site, download them first. Tick the acknowledgements, then **Update ClientFence** verifies the download and backs up the database and the
files it replaces. It installs the release, applies database updates and signs you out. If
unpacking or the database update fails, the updater tries to restore the previous version. Its backup is kept by default in
`.clientfence-backups/<site folder name>` next to the site folder. If the admin area asks you to
finalize after signing in again, follow **Finalize update**.

On the server, run the same update from the ClientFence directory as the site's user
(`system:update` refuses to run as root).

```bash
php console.php system:update --check
php console.php system:update
```

`--check` shows the installed and latest versions. It exits with `1` when an update is available
or `2` if the check fails. The update command shows the release notes and asks before installing.
Use `--yes` for scripts or `--beta` to use the beta channel for one run.

By hand:

1. Back up the database and the files (`config.php` and the `data` folder above all).
2. Upload the new release files over the old ones. Keep `config.php` and `data`.
3. Sign in to the admin area at once as a **Super Administrator**: it opens **Finalize update**,
   which applies the database updates. Visitors can see a maintenance page from the first request
   after the upload until you finish. Or run the updates from the command line as the site's user:

   ```bash
   php console.php system:run-patcher
   ```

System → Settings → System, System Health tab, shows "Database updates" pending until they are
applied.

## Support ClientFence

❤️ Donate to keep ClientFence free and thriving.

ClientFence is free and open source, and it stays that way: every feature, security fix and
release is for everyone. Donations pay for its development, security work, new integrations
and maintenance. See [clientfence.com/sponsor](https://clientfence.com/sponsor).

## Development

[CONTRIBUTING.md](CONTRIBUTING.md) describes how to send changes. Report security issues
as described in [SECURITY.md](.github/SECURITY.md).

## License

ClientFence is released under the Apache 2.0 license. It is based on FOSSBilling; see
[LICENSE](LICENSE) and [NOTICE](NOTICE).
