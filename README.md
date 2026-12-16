# HudumaDesk

A multi-tenant service desk built for Kenyan businesses: public request intake,
staff queues, ticket work loop, requester tracking and a platform console.
Plain PHP 8.2 + MariaDB, no framework.

## Setup

Requirements: PHP 8.2+ (`pdo_mysql`, `mbstring`, `fileinfo`, `json`), MariaDB
10.4+/MySQL 8 and Composer 2.

```bash
composer install
cp .env.example .env
```

Set `DB_NAME`, `DB_USER` and `DB_PASS` in `.env`, then create the database once:

```bash
mysql -u root -e "CREATE DATABASE hudumadesk_dev CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```

Apply the schema and start the app:

```bash
composer migrate     # php hd migrate
composer serve       # http://127.0.0.1:8099
```

`composer serve` uses the `APP_URL` port (`127.0.0.1:8099`) and serves `public/`.

## Pages to try

| URL | What it is |
| --- | --- |
| `/` | Marketing page, no sign-in needed |
| `/register` | Create a customer workspace and its owner account (the owner confirms their email before the workspace can send mail or invite staff) |
| `/demo` | Shared demo workspace; off in production unless `DEMO_ENABLED=true` |
| `/login` | Staff sign-in |
| `/app` | Workspace dashboard (staff) |
| `/request/{slug}` | Public request form for a workspace |
| `/track/{token}` | Requester tracking and replies |
| `/platform` | Platform console, platform admins only |

## Platform admin

There is no pre-seeded admin. Register normally at `/register`, then grant the
platform flag to that account:

```bash
php hd platform:grant you@example.com
```

Sign in at `/login` and open `/platform`. Remove access by setting
`users.is_platform_admin = 0` for that account.

## Migrations

```bash
composer migrate        # apply pending migrations
php hd migrate:status   # applied / pending / modified files
```

Applied migrations are immutable. Add a new `.sql` file in `db/` instead of
editing one that has already run.

## User guide

Plain-English guides for requesters, staff, workspace admins and platform
operators, with screenshots, are in [docs/user-guide](docs/user-guide/README.md).
The staff menu links there (set `HELP_URL` to point it elsewhere, or leave
it empty to hide the link).

## Status page

`/status` is a public status page and `/health` returns the same checks as
JSON (503 when down). Uptime history needs migration 0021 and one cron line:

```cron
*/5 * * * * cd /path/to/ticket254 && php hd status:check >> storage/logs/status.log 2>&1
```

Details: [operators guide](docs/user-guide/operators.md#the-public-status-page).

## Demo workspace

```bash
php hd demo:seed-glee
```

This prints the Glee Hotel owner email, password, five staff accounts and the
public request URL. It refuses to run twice for the same slug or email. The
credentials are for demos only.

For a fuller demo with two Kenyan businesses, every role and 380 tickets over
90 days (used for the screenshots in the user guide), run this on a fresh
database. It refuses to run when `APP_ENV=production`.

```bash
APP_ENV=local php hd demo:seed-kenya --password='Choose-A-Demo-Password' --with-uptime
```

## Tests

```bash
composer test
```

The suite runs against the `DB_NAME` database with `_test` appended, so it does
not touch development data.

Deployment, backup/restore and pilot onboarding: [docs/PILOT.md](docs/PILOT.md).
