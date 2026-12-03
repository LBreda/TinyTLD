# TinyTLD
TinyTLD is a lightweight and basic Registry management system for small-scale TLDs.

It lets you manage the registered SLDs, and the associated registrar and registrant information. The registrars
can also manage their own SLDs and their associated registrant information.

The TLD zone can be exported programmatically.

SLDs can also be imported automatically from one or more [catalog zones](https://www.rfc-editor.org/rfc/rfc9432)
via periodic zone transfers (AXFR, optionally TSIG-authenticated), keeping their NS, glue and DNSSEC (DS) data in sync.

The system also provides a RDAP endpoint for querying the information about the registered SLDs.

## Requirements
The application is PHP-based. It requires php 8.4 or higher and composer. It also requires a database server, such as
MariaDB, MySQL or PostgreSQL. It can use SQLite, but it is not recommended for production use. The application also requires a
web server, such as Apache or Nginx.

## Authentication

Local login is available by default. To enable automatic OpenID Connect login, set
`OIDC_ENABLED=true`, `OIDC_ISSUER`, `OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET`, and
`OIDC_REDIRECT_URI` in `.env`. Register the exact HTTPS callback URL
`https://your-host/oidc/callback` with the provider. The issuer and callback must use HTTPS.
The provider must supply a verified email in the signed ID token; only an existing local
account with that email can sign in. Use a trusted provider that verifies ownership of emails.
Local password login remains available via its POST endpoint. Existing local second-factor
challenges still apply to OIDC logins. Set `TWO_FACTOR_ENABLED=false` to disable 2FA;
the default is `TWO_FACTOR_ENABLED=true`.

## Installation with Docker

The easiest way to run TinyTLD is using Docker and Docker Compose with MariaDB:

1. Clone the repository and copy the example environment file:
   ```bash
   cp .env.example .env
   ```
   (Optionally customize variables such as `APP_PORT`, `DB_PASSWORD`, etc.)

2. Start the containers:
   ```bash
   docker compose up -d
   ```

3. Run the initial application setup:
   ```bash
   docker compose exec app php artisan app:install
   ```

The application will be available at `http://localhost:8000` (or the configured `APP_PORT`).

## Manual Installation

To install and run TinyTLD directly on your server or local environment:

1. Clone the repository (or download the latest release) and enter the directory:
   ```bash
   git clone https://github.com/lbreda/tinytld.git
   cd tinytld
   ```

2. Install PHP dependencies:
   ```bash
   composer install --optimize-autoloader --no-dev
   ```

3. Install frontend dependencies and build assets:
   ```bash
   npm install && npm run build
   ```

4. Set up the environment configuration:
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   (Edit `.env` to configure your database connection `DB_*` and application URL `APP_URL`)

5. Run the initial application setup (migrations, seeds, and admin account):
   ```bash
   php artisan app:install
   ```

6. Set file permissions and configure the web server:
   Ensure `storage` and `bootstrap/cache` are writable by the web server user (e.g. `www-data`):
   ```bash
   chmod -R 775 storage bootstrap/cache
   chown -R www-data:www-data storage bootstrap/cache
   ```
   Point your web server (Apache/Nginx) `DocumentRoot` to the `public/` directory with URL rewriting enabled.

7. Enable the scheduler (needed by the catalog zone import), e.g. with a cron entry:
   ```
   * * * * * cd /path/to/tinytld && php artisan schedule:run >> /dev/null 2>&1
   ```

## Importing zones from a catalog zone

TinyTLD can act as a catalog consumer (RFC 9432, schema version 2). For every configured catalog zone it periodically:

- transfers the catalog via AXFR (only when its SOA serial changed) and reads the member zones;
- registers new members that are second-level domains of the configured TLD (existing domains not owned by another
  catalog are adopted);
- puts members removed from the catalog on `serverHold` (they leave the published zone) and lifts the hold if they
  come back;
- transfers each member zone whose SOA serial changed and updates its delegation: apex NS records, glue for in-zone
  nameservers and DS records. DS records come from CDS, otherwise from CDNSKEY (RFC 7344/8078, including the
  "delete" records), otherwise they are computed (SHA-256) from the zone's SEP DNSKEYs; an unsigned zone has no DS.

Configure a catalog (the registrant contact and the optional registrar are used for the domains it creates):
```bash
php artisan tinytld:catalog:add catalog.invalid --tld=example --primary=192.0.2.53 --registrant=C-IMPORT \
    [--registrar=REG-1] [--tsig-name=xfr-key --tsig-algorithm=hmac-sha256 --tsig-secret=BASE64] [--interval=3600]
php artisan tinytld:catalog:list
php artisan tinytld:catalog:sync [catalog.invalid] [--force]   # runs every minute via the scheduler
php artisan tinytld:catalog:remove catalog.invalid             # keeps the domains, now manually managed
```
The primary must allow zone transfers of the catalog and of the member zones to TinyTLD. After a sync, regenerate the
zone with `php artisan tinytld:zone`.
