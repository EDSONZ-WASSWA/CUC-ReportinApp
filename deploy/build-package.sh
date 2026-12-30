#!/usr/bin/env bash
#
# build-package.sh — produce deploy/dist/cuc-reporting-<date>.zip for iFastNet
# shared hosting (cPanel, Apache + PHP 8.3 + MariaDB, no composer/Node on server).
#
# Works in Git Bash on Windows and in Linux/macOS bash.
#
# Usage:
#   ./deploy/build-package.sh [--reuse-dist] [--api-url https://app.example.com/api/v1] [--keep] [-h]
#
#   (default)        Always runs `npx expo export --platform web`, with APP_COMMIT set to the
#                    commit written into release.json, so the web app's release always matches
#                    GET /config's app.release (phase 10, L274.4: a mismatch reloads every
#                    browser once for nothing).
#   --reuse-dist     Reuse an existing app/dist instead, only when it was built by this script
#                    from the commit being packaged (app/dist/.release-commit); else it stops.
#   --rebuild        Accepted for older notes; rebuilding is the default now.
#   --api-url URL    Bake an explicit API base URL into the web build (sets
#                    E2E_API_BASE_URL for expo export). Only needed for native
#                    builds or non-standard layouts — the web build defaults to
#                    <same-origin>/api/v1, so it normally can be omitted.
#   --keep           Keep the staging tree after zipping (default: deleted).
#
# Zip layout (extract into the cPanel home directory, a sibling of public_html):
#
#   cuc-reporting-<date>/
#     api/             Laravel application + production vendor/ (composer
#                      install --no-dev --optimize-autoloader already run),
#                      and release.json (version, commit, build time).
#                      Includes app/, bootstrap/, config/, database/ (migrations,
#                      seeders, forms JSON), lang/, resources/, routes/, artisan,
#                      composer.json/lock, a clean storage/ skeleton.
#     public_html/     Contents go into the domain's public_html:
#                        index.html, _expo/, assets/, favicon.ico, push-sw.js
#                        -> the Expo web SPA, served at the site root
#                        api/  -> Laravel public/ (index.php pre-patched to
#                                 reach ../../api). The API answers under /api/*.
#                        .htaccess -> SPA fallback + /api passthrough
#     docs/            All documentation (deployment.md, user-guide.md, ...).
#     deploy/          README.md, post-deploy.sh, .env.production.example,
#                      this script.
#
# The Laravel code deliberately sits OUTSIDE public_html (home/api) so .env,
# storage/ and vendor/ are never web-reachable. config:cache is intentionally
# NOT run — it bakes env values; see docs/deployment.md "Optional optimisations".
#
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

REUSE_DIST=0
KEEP=0
API_URL=""

usage() { sed -n '2,45p' "$0"; exit "${1:-0}"; }

while [[ $# -gt 0 ]]; do
  case "$1" in
    --rebuild) REUSE_DIST=0 ;;
    --reuse-dist) REUSE_DIST=1 ;;
    --keep) KEEP=1 ;;
    --api-url=*) API_URL="${1#--api-url=}" ;;
    --api-url) shift; API_URL="${1:-}" ;;
    -h|--help) usage 0 ;;
    *) echo "Unknown option: $1" >&2; usage 1 ;;
  esac
  shift
done

STAMP="$(date +%Y%m%d)"
PKG_NAME="cuc-reporting-${STAMP}"
OUT_DIR="$REPO_ROOT/deploy/dist"
OUT_ZIP="$OUT_DIR/${PKG_NAME}.zip"
STAGE_PARENT="$(mktemp -d)"
STAGE="$STAGE_PARENT/$PKG_NAME"
PKG_API="$STAGE/api"
WEB="$STAGE/public_html"

cleanup() {
  if [[ "$KEEP" -eq 0 ]]; then rm -rf "$STAGE_PARENT"; fi
}
trap cleanup EXIT

echo "==> Staging $PKG_NAME in $STAGE"
mkdir -p "$PKG_API" "$WEB/api" "$OUT_DIR" "$STAGE/docs" "$STAGE/deploy"

# ---------------------------------------------------------------- api code --
echo "==> Copying api/ application tree"
for d in app bootstrap config database lang public resources routes storage; do
  cp -r "api/$d" "$PKG_API/$d"
done
cp api/artisan api/composer.json api/composer.lock api/.env.example api/.gitignore "$PKG_API/"

# Never ship local env files, dev databases, tests or dev-only scripts.
rm -f "$PKG_API"/.env "$PKG_API"/.env.local "$PKG_API"/.env.backup "$PKG_API"/.env.production
rm -f "$PKG_API"/database/*.sqlite "$PKG_API"/database/*.sqlite-journal
rm -rf "$PKG_API"/tests

# Release file (L252.3): version (app/package.json), commit (short hash of HEAD) and build time
# (UTC). post-deploy.sh appends it to storage/app/releases.json (php artisan release:record), and
# the system status page shows it. A build outside git records no commit.
echo "==> Writing api/release.json"
RELEASE_VERSION="$(php -r '$p = json_decode((string) @file_get_contents($argv[1]), true); echo is_array($p) ? (string) ($p["version"] ?? "") : "";' app/package.json)"
RELEASE_COMMIT="$(git rev-parse --short HEAD 2>/dev/null || true)"
RELEASE_BUILT_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
# Phase 10 (L272.1): the Expo SDK the web build was made with, for the owner portal's Platform
# page: the installed expo package's version, else the range app/package.json asks for.
RELEASE_EXPO_SDK="$(php -r '$i = json_decode((string) @file_get_contents($argv[1]), true); $p = json_decode((string) @file_get_contents($argv[2]), true); echo is_array($i) && isset($i["version"]) ? (string) $i["version"] : (is_array($p) ? (string) ($p["dependencies"]["expo"] ?? "") : "");' app/node_modules/expo/package.json app/package.json)"
php -r 'echo json_encode(["version" => $argv[1] !== "" ? $argv[1] : null, "commit" => $argv[2] !== "" ? $argv[2] : null, "built_at" => $argv[3], "expo_sdk" => $argv[4] !== "" ? $argv[4] : null], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";' \
  "$RELEASE_VERSION" "$RELEASE_COMMIT" "$RELEASE_BUILT_AT" "$RELEASE_EXPO_SDK" > "$PKG_API/release.json"
echo "    version ${RELEASE_VERSION:-?}, commit ${RELEASE_COMMIT:-none}, built ${RELEASE_BUILT_AT}, Expo ${RELEASE_EXPO_SDK:-?}"

# storage/ skeleton: directories + .gitignore placeholders only — no logs,
# sessions, cached exports, uploaded files or backup dumps.
find "$PKG_API/storage" -type f ! -name '.gitignore' -delete
# bootstrap/cache may hold generated manifests; composer install regenerates them.
rm -f "$PKG_API"/bootstrap/cache/*.php

# ------------------------------------------------------------- web export --
# The web app carries the release it was built from (app/app.config.ts) and compares it with
# GET /config's app.release (L274.4). Both come from the same commit: the export gets APP_COMMIT
# set to release.json's commit, and a reused app/dist must have been built from that commit.
DIST_STAMP="app/dist/.release-commit"
if [[ "$REUSE_DIST" -eq 1 ]]; then
  [[ -f app/dist/index.html ]] || { echo "ERROR: --reuse-dist, but app/dist/index.html does not exist" >&2; exit 1; }
  DIST_COMMIT="$(cat "$DIST_STAMP" 2>/dev/null || true)"
  if [[ -z "$RELEASE_COMMIT" || "$DIST_COMMIT" != "$RELEASE_COMMIT" ]]; then
    echo "ERROR: app/dist was built from commit '${DIST_COMMIT:-unknown}', not '${RELEASE_COMMIT:-unknown}'." >&2
    echo "       Run without --reuse-dist to rebuild it." >&2
    exit 1
  fi
  echo "==> Reusing app/dist, built from ${DIST_COMMIT}"
else
  echo "==> Building web export (npx expo export --platform web)"
  if [[ ! -d app/node_modules ]]; then
    echo "    node_modules missing — running npm ci"
    (cd app && npm ci --no-audit --no-fund)
  fi
  if [[ -n "$API_URL" ]]; then
    echo "    Baking API base URL: $API_URL"
    (cd app && APP_COMMIT="$RELEASE_COMMIT" E2E_API_BASE_URL="$API_URL" npx expo export --platform web --clear)
  else
    (cd app && APP_COMMIT="$RELEASE_COMMIT" npx expo export --platform web --clear)
  fi
  [[ -f app/dist/index.html ]] || { echo "ERROR: app/dist/index.html missing after export" >&2; exit 1; }
  printf '%s' "$RELEASE_COMMIT" > "$DIST_STAMP"
fi

cp -r app/dist/. "$WEB/"
rm -f "$WEB/.release-commit"

# ------------------------------------------- Laravel public -> public_html/api
echo "==> Staging Laravel public/ into public_html/api/"
cp api/public/.htaccess api/public/favicon.ico api/public/index.php api/public/robots.txt "$WEB/api/"
# index.php lives two levels deeper than api/public did: rewrite every
# __DIR__.'/../' prefix so it resolves into the sibling ../api code tree.
sed -i "s|__DIR__.'/\.\./|__DIR__.'/../../api/|g" "$WEB/api/index.php"
grep -q "__DIR__.'/../../api/bootstrap/app.php'" "$WEB/api/index.php" \
  || { echo "ERROR: failed to patch public_html/api/index.php paths" >&2; exit 1; }

# SPA fallback: unknown non-/api paths serve index.html; real files pass through.
cat > "$WEB/.htaccess" <<'HTACCESS'
<IfModule mod_rewrite.c>
    RewriteEngine On

    # API requests are handled by the Laravel front controller in /api/
    # (its own .htaccess routes them to index.php). Never rewrite those.
    RewriteCond %{REQUEST_URI} !^/api(/|$) [NC]

    # Real files and directories (/_expo assets, /assets, /push-sw.js,
    # /favicon.ico, ...) are served as-is; everything else is an SPA route.
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^ index.html [L]
</IfModule>

# Sensible defaults for the static SPA.
<IfModule mod_headers.c>
    <FilesMatch "\.(js|css|png|jpg|jpeg|svg|ico|woff2?|ttf)$">
        Header set Cache-Control "public, max-age=31536000, immutable"
    </FilesMatch>
    <FilesMatch "\.(html|json)$">
        Header set Cache-Control "no-cache"
    </FilesMatch>
</IfModule>

# L240.3 (phase 9): the web app's security headers and its content security policy, fitted to
# the Expo web export: no inline scripts (every script is a file under /_expo), but React Native
# Web writes its styles inline at run time, hence style-src 'unsafe-inline'; downloads use blob:
# URLs; images may be data: URLs; the push service worker is /push-sw.js. Answers under /api
# carry Laravel's own headers (App\Http\Middleware\SecurityHeaders), so they are left alone here.
<IfModule mod_headers.c>
    <If "%{REQUEST_URI} !~ m#^/api(/|$)#">
        Header always set Content-Security-Policy "__CSP__"
        Header always set X-Content-Type-Options "nosniff"
        Header always set X-Frame-Options "DENY"
        Header always set Referrer-Policy "no-referrer"
        Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains" "expr=%{HTTPS} == 'on'"
    </If>
</IfModule>
HTACCESS

# The policy: same origin only, plus the API's origin when --api-url names another one.
API_ORIGIN=""
if [[ -n "$API_URL" ]]; then
  API_ORIGIN=" $(printf '%s' "$API_URL" | sed -E 's#^(https?://[^/]+).*#\1#')"
fi
CSP="default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:${API_ORIGIN}; font-src 'self' data:; connect-src 'self'${API_ORIGIN}; worker-src 'self'; manifest-src 'self'; media-src 'self' blob:; object-src 'none'; frame-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'"
sed -i "s|__CSP__|${CSP}|" "$WEB/.htaccess"
grep -q "Content-Security-Policy \"default-src 'self';" "$WEB/.htaccess" \
  || { echo "ERROR: failed to write the content security policy into public_html/.htaccess" >&2; exit 1; }

# ------------------------------------------------------- env template + docs
echo "==> Adding env template, deploy helpers and docs"
cp deploy/.env.production.example "$PKG_API/.env.production.example"
cp deploy/README.md deploy/post-deploy.sh deploy/build-package.sh "$STAGE/deploy/"
cp docs/*.md "$STAGE/docs/"
# Keep the deploy helpers executable inside the zip too (informational).
chmod +x "$STAGE/deploy/post-deploy.sh" "$STAGE/deploy/build-package.sh" 2>/dev/null || true

# ------------------------------------------------------- composer install ----
echo "==> composer install --no-dev --optimize-autoloader (this can take a while)"
(
  cd "$PKG_API"
  composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress
)
[[ -f "$PKG_API/vendor/autoload.php" ]] || { echo "ERROR: vendor/autoload.php missing" >&2; exit 1; }

# ------------------------------------------------------------- sanity checks
echo "==> Sanity checks"
php -l "$PKG_API/artisan" >/dev/null
php -l "$PKG_API/bootstrap/app.php" >/dev/null
php -l "$WEB/api/index.php" >/dev/null
( cd "$PKG_API" && php artisan --version )

# -------------------------------------------------------------------- zip ---
echo "==> Creating $OUT_ZIP"
rm -f "$OUT_ZIP"
php -r '
    [$src, $zipPath, $base] = [$argv[1], $argv[2], $argv[3]];
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fwrite(STDERR, "cannot create $zipPath\n"); exit(1);
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)
    );
    $count = 0;
    foreach ($it as $file) {
        if ($file->isDir()) continue;
        $local = $base . "/" . str_replace("\\", "/", substr($file->getPathname(), strlen($src) + 1));
        $zip->addFile($file->getPathname(), $local);
        $count++;
    }
    $zip->close();
    echo "    added $count files\n";
' "$STAGE" "$OUT_ZIP" "$PKG_NAME"

SIZE="$(du -h "$OUT_ZIP" | cut -f1)"
echo ""
echo "==> Done: $OUT_ZIP ($SIZE)"
if [[ "$KEEP" -eq 1 ]]; then
  echo "    Staging preserved at: $STAGE"
else
  echo "    Staging cleaned up."
fi
