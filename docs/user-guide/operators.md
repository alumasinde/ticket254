# Platform operators

This guide is for whoever runs the HudumaDesk server. Installing the app is
covered in the main [README](../../README.md) and
[docs/PILOT.md](../PILOT.md).

## Get into the operations console

Platform access is separate from workspace roles. Grant it from the
server:

```bash
php hd platform:grant you@example.com
```

Then sign in as usual and select **Operations console** in the menu, or
open `/platform`.

## Overview

The overview counts workspaces, users and tickets across the platform and
shows the email queue. You see metadata only: platform admins don't read
tickets or member activity from here.

![Operations overview](images/30-platform-overview-desktop.jpg)

## Workspaces

**Workspaces** lists every workspace. Search by name or slug, or filter by
status. Open one to see its details and usage.

![A workspace in the console](images/32-platform-workspace-desktop.jpg)

On a workspace's page you can:

- **Save subscription**: set its plan, status, period end and notes.
- **Suspend workspace**: blocks every member at once. Nothing is deleted.
  Give a reason. **Reactivate workspace** lets them back in.

## Health

**Health** shows whether the database answers, the email queue, recent
failures and the last backup status.

![Platform health](images/33-platform-health-desktop.jpg)

## The public status page

`/status` is a public page anyone can open. It shows:

- whether the website, database, email notifications, file storage and
  disk space are working;
- how long the server has been up;
- the uptime over the last 90 days, one bar per day.

![Status page](images/08-status-desktop.jpg)

`/health` returns the same checks as JSON for uptime monitors. It answers
`200` when the service is up or working with problems, and `503` when it
is down. It never shows passwords, versions, server paths or database
names.

### Turn on uptime history

The 90-day history comes from a check that cron runs every five minutes.

1. Apply the new table (migration `0021_create_uptime_checks.sql`):

   ```bash
   php hd migrate
   ```

2. Make sure `APP_URL` in `.env` is the public address of the site, such
   as `https://desk.example.co.ke`. The check loads `APP_URL/health` the
   way a visitor would.

3. Add this line to the web server user's crontab (`crontab -e`), with
   your own install path:

   ```cron
   */5 * * * * cd /srv/hudumadesk && php hd status:check >> storage/logs/status.log 2>&1
   ```

   On Windows, use Task Scheduler to run `php.exe hd status:check` every
   five minutes with the project folder as the working folder.

4. Run it once by hand to check it works:

   ```bash
   php hd status:check
   ```

   It prints a line such as `status=up database=ok web=ok`. Add `--no-web`
   to skip the HTTP check, for example on a machine that can't reach its
   own public address.

Each check is one small row. Rows older than 120 days are removed
automatically. If the database is down when a check runs, the result is
kept in `storage/private/uptime-unrecorded.jsonl` and written to the table
on the next successful run.

To remove the feature, delete the cron line and run
`DROP TABLE IF EXISTS uptime_checks;`.

## Sign-up protection

Anyone can create a workspace at `/register`. Three things keep that from
being used to send spam:

- **Email check.** A new workspace's emails are held, and it can't invite
  staff, until its owner opens the link we email them. Held mail sits in
  `notification_outbox` with status `held` and is released when they confirm.
  Workspaces made by the seeders, or that existed before this change, are not
  affected.
- **A cap per IP address.** One address can create `REGISTER_MAX_PER_IP`
  workspaces (default 3) per `REGISTER_WINDOW_HOURS` (default 24). Set it to
  `0` to turn the cap off. The app reads the visitor's address from the
  connection itself, so behind a reverse proxy or Cloudflare every visitor
  may look like the proxy and share one allowance. Check that before going
  live.
- **No public demo.** `/demo` is off when `APP_ENV=production` unless you set
  `DEMO_ENABLED=true`.

Held mail of sign-ups that never confirm is cleaned up by a nightly job. It
deletes a workspace's held emails once its last confirmation link has been
expired for `HELD_MAIL_DAYS` days (default 7), never touches confirmed
workspaces, and logs how many it removed. Add it to the same crontab:

```cron
30 3 * * * cd /srv/hudumadesk && php hd mail:purge-held >> storage/logs/maintenance.log 2>&1
```

Run `php hd mail:purge-held --days=0` to clear them as soon as the link
expires. The workspace itself stays; if the owner confirms later, only new
emails go out.

Mail must be set up (`MAIL_DRIVER=smtp` and the `MAIL_*` settings, plus the
worker cron) or new owners never get their link. To confirm someone by hand,
run in MariaDB:

```sql
UPDATE tenants SET awaiting_verification = 0 WHERE slug = 'their-slug';
UPDATE notification_outbox o JOIN tenants t ON t.id = o.tenant_id
   SET o.status = 'pending' WHERE t.slug = 'their-slug' AND o.status = 'held';
```

## Demo data

To show HudumaDesk to someone, load the Kenyan demo into a **fresh, empty
database**. It refuses to run when `APP_ENV=production`.

```bash
APP_ENV=local php hd demo:seed-kenya --password='Choose-A-Demo-Password' --with-uptime
php hd platform:grant peter.kamau@jamii-fresh.example
```

This adds two workspaces, Jamii Fresh Supermarkets and Pwani Beach Resort,
with staff in every role and 380 tickets over the last 90 days.
`--with-uptime` fills 90 days of status history. All email addresses end
in `.example`, so no mail can reach anyone. The command prints every
sign-in email.

The public `/demo` page (a shared workspace anyone can open without signing
up) is off in production. Set `DEMO_ENABLED=true` to show it there.
