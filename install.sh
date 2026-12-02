#!/usr/bin/env bash
# One-time setup. Run on a machine with PHP >= 8.2 (with intl, mbstring, pdo_mysql, zip), Composer and internet access.
# It downloads a fresh Laravel 12 skeleton, merges it UNDER the code in this repo (repo files always win),
# then installs Filament. Afterwards commit the generated composer.json / composer.lock.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")" && pwd)"
cd "$ROOT"

if [ ! -f artisan ]; then
  TMP="$(mktemp -d)"
  echo "==> Downloading Laravel 12 skeleton"
  composer create-project laravel/laravel "$TMP/app" "^12.0" --no-interaction --no-scripts --prefer-dist
  # copy skeleton files that do not exist in the repo yet (never overwrite ours)
  cp -Rn "$TMP/app/." "$ROOT/"
  rm -rf "$TMP"
fi

echo "==> Installing Filament admin panel"
composer require filament/filament:"^3.3" -W --no-interaction

[ -f .env ] || cp .env.example .env
php artisan key:generate --force
mkdir -p storage/app/private/imports
php artisan filament:upgrade || true
php artisan storage:link || true

cat <<'MSG'

Done. Next steps:
  1. Edit .env  (APP_URL, DB_DATABASE / DB_USERNAME / DB_PASSWORD, optionally CRON_TOKEN)
  2. php artisan migrate --force
  3. php artisan wa:make-admin you@example.com --name="Your Name"
  4. Add the cron job (see README.md) and open /admin
MSG
