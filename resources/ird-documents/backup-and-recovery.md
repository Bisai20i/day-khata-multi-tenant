# Backup and Recovery Procedure

**Applicant:** {{APPLICANT_NAME}} (PAN {{APPLICANT_PAN}})
**Software:** {{SOFTWARE_NAME}}, version {{SOFTWARE_VERSION}}
**Server location:** {{HOSTING_SERVER_LOCATION}}, {{HOSTING_COUNTRY}}

## 1. What is backed up

Each business (tenant) has its own database. A backup is a complete dump of that one
database: every invoice, credit/debit note, purchase, ledger entry, stock movement, the
activity log and the print log. Because the activity log and print log live in the same
database, they are backed up together with the accounting records.

- **MySQL / MariaDB (production):** `mysqldump --single-transaction --routines --triggers`,
  producing a plain `.sql` file. The database password is passed through the `MYSQL_PWD`
  environment variable, never on the command line.
- **SQLite (local development only):** a copy of the database file.

## 2. Where backups are stored

| Item | Value |
| --- | --- |
| Storage disk | Laravel `local` disk (private, never under the public web root) |
| Directory | `storage/app/private/backups/<tenant id>/` inside the application directory {{HOSTING_APP_PATH}} |
| File name | `backup_YYYY_MM_DD_HHMMSS_<random>.sql` |
| Record | One row per attempt in the business's `backups` table (file name, size, status `completed` or `failed`, user) |
| Off-site copy | {{HOSTING_OFFSITE_BACKUP}} |

Only the business owner can create, download or delete a backup from the application
(permission `backups.manage`).

## 3. Schedule

The Laravel scheduler runs these jobs (time zone Asia/Kathmandu). The scheduler itself is
started every minute by the server's cron (see the deployment runbook).

| Time | Command | Effect |
| --- | --- | --- |
| 20:00 daily | `php artisan backups:run-daily` | Backs up every active business. Suspended or still-provisioning businesses are skipped. A failed attempt is kept as a `failed` row, the platform administrators are emailed, and the command exits with an error code. |
| 20:30 daily | `php artisan backups:prune` | Deletes backups older than the retention period (see below). |

The owner can also take a backup at any time from the **Backups** page (System section of the menu).

## 4. Retention

- The retention period is `BACKUP_RETENTION_DAYS`, default **2555 days (about 7 years)**, so
  backups are kept at least as long as accounting records must be kept.
- The application never uses a period shorter than **365 days**, even if a smaller value is
  configured.
- The **3 newest completed backups** of each business are always kept, however old they are.
- Each pruned backup is recorded in the business's activity log. `php artisan backups:prune --dry-run`
  lists what would be deleted without deleting anything.

## 5. Restore procedure

Restores are carried out by the hosting operator on the server. Restoring over a live
database replaces all data entered since the backup was taken, so always test-restore into a
scratch database first.

### 5.1 Identify the backup

1. Find the business's tenant id (shown on the platform administrator's tenant page).
2. List its backups: `ls -l storage/app/private/backups/<tenant id>/`. The newest file is the
   most recent backup. The owner's **Backups** page shows the same list with status
   and size.
3. The business's live database is named `tenant<tenant id>`.

### 5.2 Test-restore into a scratch database (restore drill)

```
mysql -u <admin user> -p -e "CREATE DATABASE tenant<tenant id>_restore_<yyyymmdd>"
mysql -u <admin user> -p tenant<tenant id>_restore_<yyyymmdd> < storage/app/private/backups/<tenant id>/<file>.sql
```

Check the restored data, for example the latest invoices:

```
mysql -u <admin user> -p tenant<tenant id>_restore_<yyyymmdd> -e "SELECT id, date, status FROM sales ORDER BY id DESC LIMIT 5"
```

Drop the scratch database when the check is done. Record the date and result of each drill.

If the release includes the `backups:restore` command, the same drill is:
`php artisan backups:restore <tenant id> --backup=latest` (it creates the scratch database
itself and records the restore in the platform audit log).

### 5.3 Restore over the live database

1. Put the application in maintenance mode: `php artisan down`.
2. Take a fresh backup of the current state first, so the restore can be undone:
   `mysqldump --single-transaction tenant<tenant id> > before-restore.sql`.
3. Load the backup:
   `mysql -u <admin user> -p tenant<tenant id> < storage/app/private/backups/<tenant id>/<file>.sql`
   (or `php artisan backups:restore <tenant id> --backup=<backup id> --into=tenant<tenant id> --force`
   where that command is available).
4. Run `php artisan tenants:migrate --tenants=<tenant id>` so the schema matches the running code.
5. Bring the application back: `php artisan up`.
6. Tell the business which period was lost, so documents issued after the backup time can be
   re-entered. Invoices already reported to the IRD (CBMS) keep their numbers; re-enter them
   with the same details.

## 6. Responsibilities

| Task | Responsible |
| --- | --- |
| Server, disk space and cron | Hosting operator ({{HOSTING_PROVIDER}}) |
| Watching backup-failure emails | Platform administrator ({{APPLICANT_CONTACT_PERSON}}) |
| Restore drill at least once per quarter | Platform administrator with the hosting operator |
| Off-site copy | {{HOSTING_OFFSITE_BACKUP}} |
