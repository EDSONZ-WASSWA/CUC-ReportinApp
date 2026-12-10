# Backup & restore

## What runs

- `backup:run` — dumps the whole database to `storage/app/backups/cuc-backup-<timestamp>.sql.gz`
  (uses `mysqldump` when it is on PATH, otherwise the built-in PHP dumper:
  `SHOW CREATE TABLE` + chunked 500-row SELECTs streamed straight into gzip).
- Scheduled weekly Sunday 02:00 Africa/Kampala via `routes/console.php`.
- `backup:remind` daily 08:00 — notifies users with `backups.manage` when the newest
  backup is older than 7 days (deduped to once per day).
- Retention: keeps the last 10 (`settings` key `backups.retention`).

## API

- `GET /api/v1/backups` — list (paginated 25).
- `POST /api/v1/backups` — run a backup now (synchronous; the database is small).
- `GET /api/v1/backups/{id}/download` — stream the `.sql.gz`; sets `downloaded_at`, audit-logged.

All require `backups.manage` (conference admin).

## Manual restore

There is no restore endpoint — restore is a deliberate, manual operation:

```bash
# 1. Copy the .sql.gz from storage/app/backups/ (or a downloaded copy) to the server.
# 2. Create an empty database:
mysql -u root -p -e "CREATE DATABASE cuc_v3_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
# 3. Import:
zcat cuc-backup-YYYYMMDD-HHMMSS.sql.gz | mysql -u root -p cuc_v3_restore
#   (on Windows/PowerShell: gunzip -c file.sql.gz | mysql -u root -p cuc_v3_restore)
# 4. Point .env DB_DATABASE at the restored database, or swap it into place:
mysql -u root -p -e "DROP DATABASE cuc_v3; CREATE DATABASE cuc_v3 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
zcat cuc-backup-YYYYMMDD-HHMMSS.sql.gz | mysql -u root -p cuc_v3
```

The dump begins with `SET FOREIGN_KEY_CHECKS=0`, drops and recreates every table,
and ends with `SET FOREIGN_KEY_CHECKS=1`, so it can be loaded into an empty schema
in one pass. The restore is verified in CI: `tests/Feature/BackupTest.php` imports a
real dump into a scratch database and compares row counts.

## iFastNet note

On shared hosting there is no mysqldump and no shell — the PHP dumper is the normal
path and `backup:run` is triggered by the single every-minute cron that also runs
`schedule:run`/`queue:work --stop-when-empty`.
