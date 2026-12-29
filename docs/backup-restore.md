# Backup and restore

This is the runbook for the system owners and the IT admin (L242, L260, L262). Since phase 9, every backup is encrypted, and only the system owners can open one.

## Who does what

| Task | Who | Where |
|---|---|---|
| Make the key pair, once | System owners | Their own computer |
| Put the public key in `.env` | Whoever deploys | The server |
| Keep the secret key | System owners | Offline, in two places, never on the server |
| See backups, run one now | IT admin (`backups.manage`) | Console → Backups |
| Download a backup | IT admin or system owners | Console → Backups |
| Decrypt and test a restore | System owners | Their own computer |
| Record the restore test | System owners (`system.portal`) | Console → Backups → the backup → Record a restore test |

The IT admin can download a backup but cannot read it: the file is sealed to the owners' key.

## 1. Make the key pair, once

On a computer with PHP 8.3 (with sodium) and a copy of the `api/` folder, never on the server:

```bash
php artisan backup:keypair
```

It prints two lines and writes nothing to disk:
- **The public key:** put it in the server's `.env` as `BACKUP_PUBLIC_KEY=...`.
- **The secret key:** the owners keep it offline, in two places (for example two USB keys in two safes). Anyone who has it can read every backup. If it is lost, no backup can ever be read again.

In production, a backup is refused without `BACKUP_PUBLIC_KEY` (`backup_key_missing`) or without PHP's sodium extension (`encryption_unavailable`). The run is recorded as failed, and the alerts below go out.

Also set `OWNER_ALERT_EMAILS` in `.env`: the owners' addresses, separated by commas. These addresses are told when a backup fails or a support issue is escalated.

## 2. What runs

- **`backup:run`, daily at 02:00 conference time.** It writes `storage/app/backups/<prefix><YYYYMMDD-HHMMSS UTC>.sql.gz.enc`:
  - It uses `mysqldump` when it is on the path, and otherwise the built-in PHP dumper (`SHOW CREATE TABLE`, then 500-row chunks).
  - The dump is gzipped, then encrypted with libsodium secretstream (XChaCha20-Poly1305) under a new random key. That key is sealed to `BACKUP_PUBLIC_KEY`.
  - No plaintext copy is ever written.
- **Each run records:**
  - its status (`running`, `succeeded` or `failed`);
  - how long it took;
  - the size;
  - the sha256 of the file;
  - the sha256 of the gzip inside it;
  - a manifest of the row count in each table.
- **`backup:remind`, daily at 08:00.** It reminds the IT admins when no backup has succeeded in 26 hours.
- **Retention.** After each successful run, the system keeps the newest 14 backups, plus the newest of each of the last 12 months (settings `backups.keep_daily` and `backups.keep_monthly`).
  - Failed rows are kept for 90 days.
  - Plaintext backups from before phase 9 are never deleted by code (L260.2). Removing them is the owners' choice.
- **Alerts.** A failed run notifies the IT admins in the app and by email, and emails `OWNER_ALERT_EMAILS`.
- **Warnings.** The console shows a warning when:
  - no backup has succeeded in 26 hours;
  - no restore test has passed in 90 days.

## 3. Decrypt a backup (system owners, on their own computer)

1. Download the backup from Console → Backups, and note its "plain sha256" from the backup's page.
2. Put the secret key in a file, for example `owner.key`, holding the base64 line that `backup:keypair` printed.
3. Decrypt:

```bash
php artisan backup:decrypt cuc-backup-20261229-230000.sql.gz.enc --secret-key-file=owner.key --sha256=<plain sha256>
```

It writes `cuc-backup-20261229-230000.sql.gz`. It exits with code 1 and leaves no output file when:
- the key is wrong;
- the file is cut short, changed, or has data added after its end;
- the hash does not match.

Delete `owner.key` and the decrypted file when you have finished.

## 4. Test a restore (at least every 90 days)

On the owners' computer, with a local MariaDB:

```bash
mysql -u root -p -e "CREATE DATABASE cuc_restore_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c cuc-backup-20261229-230000.sql.gz | mysql -u root -p cuc_restore_test
```

Check the row counts of a few tables against the manifest on the backup's page, for example `users`, `submissions` and `audit_logs`. Then drop the test database.

Record the result in Console → Backups → the backup → **Record a restore test**: the date, passed or failed, and a note. That clears the 90-day warning.

## 5. Restore for real

There is no restore button. A restore replaces the live data, so it is a deliberate step.
1. Put the site in maintenance: `php artisan down`.
2. Decrypt the chosen backup as in section 3, on the owners' computer.
3. Upload the `.sql.gz` to the server, outside `public_html`.
4. In phpMyAdmin or cPanel Terminal, import it into an empty database. Then point `.env`'s `DB_DATABASE` at that database, or swap the database into place:

   ```bash
   gunzip -c cuc-backup-YYYYMMDD-HHMMSS.sql.gz | mysql -u <user> -p <empty database>
   ```

5. Run `php artisan migrate --force`, in case the backup is older than the code, then `php artisan up`.
6. Delete the uploaded `.sql.gz` from the server.

The dump begins with `SET FOREIGN_KEY_CHECKS=0`, drops and recreates every table, and ends with `SET FOREIGN_KEY_CHECKS=1`. It therefore loads into an empty schema in one pass. `api/tests/Feature/BackupTest.php` checks that a sealed backup decrypts with the private key and that its plaintext holds no readable sentinel.

## The API

- `GET /backups`, `GET /backups/{id}` and `GET /backups/{id}/download` need `backups.manage` or `system.portal`.
- `POST /backups` (run now) needs `backups.manage`.
- `POST /backups/{id}/restore-tests` needs `system.portal`.

Every download and every restore test is audited. The shapes are in `API_CONTRACT.md`, under Phase 9, "Backups".

## Shared hosting note

On iFastNet there is normally no `mysqldump`, so the PHP dumper is used. `backup:run` is started by the single every-minute cron line (`schedule:run`). The hosting's own cPanel backups are a second copy, and they too hold only encrypted files.
