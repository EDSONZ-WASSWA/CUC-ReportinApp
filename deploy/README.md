# deploy/ — packaging & shared-hosting helpers

| File | Purpose |
|---|---|
| `build-package.sh` | Builds `deploy/dist/cuc-reporting-<date>.zip` — production API tree (composer `--no-dev` vendor included) + Expo web export + docs, laid out for cPanel public_html. |
| `post-deploy.sh` | Server-side finish: `.env` from template, `key:generate`, `migrate --force`, `db:seed`, storage symlink, prints the cron line. |
| `.env.production.example` | Production `.env` template (copied into the package as `api/.env.production.example`). |

## Quick start

```bash
# From the repo root, in Git Bash (Windows) or bash (Linux):
./deploy/build-package.sh               # always a fresh `expo export` of the commit being packaged
./deploy/build-package.sh --reuse-dist  # reuse app/dist, only if this script built it from the same commit
./deploy/build-package.sh --api-url https://app.example.com/api/v1
```

Then follow **docs/deployment.md** step by step.

## Layout decisions (why the zip looks like this)

- **SPA at the site root, API under `/api`.** The Expo web export references
  assets with absolute paths (`/_expo/...`), so it must own the domain root.
  The Laravel front controller is placed in `public_html/api/` with its
  `index.php` pre-patched to reach the sibling `api/` code tree; Laravel's own
  routes are already prefixed `/api/v1`, so the public URL stays
  `https://your-domain/api/v1/...`.
- **API code outside public_html.** `api/` (with `.env`, `storage/`, `vendor/`)
  sits next to `public_html`, never inside it — nothing sensitive is
  web-reachable. On the server, extract the zip into the cPanel **home**
  directory so `api/` and `public_html/` end up as siblings.
- **`composer install --no-dev` runs at package time.** Shared hosting often has
  no composer; `vendor/` ships inside the zip. Dev dependencies (Pest, Pint,
  Pail, Sail) are excluded.
- **`config:cache` is deliberately NOT run.** It bakes `.env` values into
  `bootstrap/cache/config.php`; if the owner edits `.env` later the app would
  keep serving stale config. Run it manually as a post-launch optimisation —
  see docs/deployment.md.
- **storage/ ships as a skeleton** — directories + `.gitignore` placeholders
  only. No logs, sessions, cached exports, uploaded files or backup dumps from
  the build machine.
- **The web build needs no baked API URL.** `app/src/lib/api.ts` resolves
  `<same-origin>/api/v1` for production web builds, so one zip works on any
  domain. `localStorage.cuc_api_base` overrides it at runtime if ever needed.
- **Security headers and a content security policy (phase 9, L240.3).** The
  web root's `.htaccess` sends `X-Content-Type-Options: nosniff`,
  `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, HSTS over HTTPS
  only, and this policy, fitted to the Expo web export:
  `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline';
  img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self';
  worker-src 'self'; manifest-src 'self'; media-src 'self' blob:;
  object-src 'none'; frame-src 'none'; frame-ancestors 'none';
  base-uri 'self'; form-action 'self'`. The export has no inline script, but
  React Native Web writes its styles inline at run time (hence
  `'unsafe-inline'` for styles only). With `--api-url` on another origin, that
  origin is added to `connect-src` and `img-src`. Answers under `/api` keep
  Laravel's own headers (`SecurityHeaders` middleware) and get no CSP.
