# CUC Reporting — agent notes

## Repo layout

```
api/          Laravel 12 API (PHP 8.3, MariaDB). Sanctum bearer auth, Spatie
              permissions, per-conference tenancy. Routes: api/routes/api.php.
              Tests: api/tests (Pest, RefreshDatabase, DB cuc_v3_testing).
app/          Expo SDK ~58 app (expo-router in src/app, RN Web, TS strict).
              src/ui design system, src/features api/logic, src/i18n locales,
              src/offline stores+queue. Tests: vitest in app/tests, Playwright
              e2e in app/e2e.
deploy/       build-package.sh, .env.example, .htaccess templates.
docs/         api.md, DECISIONS, luganda-review.md.
source-docs/  original spec + extracted dumps.
```

## Test commands

```bash
# API (from api/) — first run rebuilds the test DB (~5 min). Always wrap in timeout.
./vendor/bin/pest

# App (from app/)
npx tsc --noEmit
npx expo lint
npx vitest run

# E2E (from app/): needs an API on :8001 and an Expo web dev server on :8082
# (`npm run e2e:server`). Ports 8000/8081 are reserved.
npm run e2e          # ~15–25 min

# E2E test API — IMPORTANT: `php artisan serve` strips env vars not in its
# passthrough list, so `DB_DATABASE=x php artisan serve` silently uses .env.
# Either run the built-in server directly:
DB_DATABASE=cuc_v3_testing php -S 127.0.0.1:8001 -t api/public
# or create api/.env.testing (copy of .env with DB_DATABASE=cuc_v3_testing and
# APP_ENV=testing) and run `php artisan serve --port=8001 --env=testing`.
# Smoke users are provisioned with `api/provision-e2e.php`
# (DB_DATABASE=<db> php artisan tinker --execute="include 'provision-e2e.php';").
```

## Stale Metro bundle / API base URL gotcha

The app resolves its API base URL at bundle time (`src/lib/api.ts`). A stale
Metro-cached bundle once shipped a **baked test API port to real users**. Two
defenses:

1. **Runtime override (web, dev mode).** `localStorage.getItem('cuc_api_base')`
   wins over every baked-in value. Recovery is a console one-liner:
   `localStorage.setItem('cuc_api_base', 'https://api.example.com/api/v1')`,
   not a rebuild. Cleared with `localStorage.removeItem('cuc_api_base')`.
2. **Playwright e2e injects the override** via `context.addInitScript`
   (`app/e2e/fixtures.ts`), so even a stale served bundle is redirected to
   `E2E_API_BASE_URL`. The env var also remains as a fallback for bundles
   built before the override existed.

When starting or exporting for e2e, always pass `--clear`
(`npm run e2e:server` / `npm run e2e:export` already do) so Metro does not
serve a bundle baked against the wrong API.

## Conventions

- Money: DECIMAL(20,4) + currency code; never floats.
- Every tenant table has `conference_id` + a global scope; soft deletes
  everywhere except `audit_logs`.
- Commit prefixes per phase ("R5:" etc.); never force-push, never reset
  existing files/DBs.
