#!/bin/bash
set -euo pipefail

APP_DIR="/var/www/ntglobalposbackend"
export GIT_SSH_COMMAND="ssh -i /root/.ssh/github_deploy_v3 -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new"

cd "$APP_DIR"

echo "==> Pulling latest code"
git fetch --all --quiet
git reset --hard origin/main --quiet

echo "==> Installing dependencies"
composer install --no-dev --optimize-autoloader --quiet

echo "==> Running migrations"
php artisan migrate --force

echo "==> Clearing caches"
php artisan config:clear
php artisan route:clear
php artisan view:clear

echo "==> Restarting queue workers"
php artisan queue:restart

echo "==> Fixing permissions"
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache

echo "==> Reloading PHP-FPM"
systemctl reload php8.5-fpm || true

echo "==> Done"
