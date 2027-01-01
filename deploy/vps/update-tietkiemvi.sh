#!/usr/bin/env bash
# Deploy tietkiemvi.com trên VPS chạy chung với dealngon (103.69.97.154, app ở /var/www/tietkiemvi.com).
#
# Nằm ở /root/update-tietkiemvi.sh (setup-tietkiemvi.sh chép sang). Khoá GitHub Actions của repo này
# (secret VPS_SSH_KEY) bị ép chạy đúng file đó trong /root/.ssh/authorized_keys:
#   command="bash /root/update-tietkiemvi.sh < /dev/null",no-pty,no-port-forwarding,... ssh-ed25519 ...
# Lộ secret thì kẻ có khoá cũng chỉ deploy lại được main — không có shell trên máy chạy cả dealngon.
# Sửa file này trong repo thì chép lại tay (root):
#   install -m 700 /var/www/tietkiemvi.com/deploy/vps/update-tietkiemvi.sh /root/update-tietkiemvi.sh
set -euo pipefail

exec 9>/var/lock/update-tietkiemvi.lock
flock -w 600 9

APP=/var/www/tietkiemvi.com
PHP=php8.4
# -F /dev/null: /root/.ssh/config của máy trỏ github.com sang khoá deploy của dealngon — trang này chỉ dùng khoá riêng.
export GIT_SSH_COMMAND="ssh -F /dev/null -i /root/.ssh/tietkiemvi_repo -o IdentitiesOnly=yes -o UserKnownHostsFile=/root/.ssh/known_hosts_github -o StrictHostKeyChecking=yes"
export COMPOSER_ALLOW_SUPERUSER=1
git() { command git -c safe.directory="$APP" "$@"; }

cd "$APP"
git fetch -q origin main
git reset -q --hard origin/main

composer install --no-dev --optimize-autoloader --no-interaction --quiet
npm ci --no-audit --no-fund --silent
npm run build

# SHARED_DB bật: migrate/db:* tự chạy vào DB riêng (AppServiceProvider); tài khoản DB chung
# cũng không có quyền đổi cấu trúc.
$PHP artisan migrate --force
$PHP artisan db:seed --class=ApiConfigSeeder --force
$PHP artisan optimize:clear
$PHP artisan optimize
$PHP artisan geoip:update || echo "geoip:update lỗi, GeoBlock tạm dùng bản cũ/ip-api"

chown -R www-data:www-data "$APP"
chmod -R ug+rwX storage bootstrap/cache

# PHP-FPM dùng chung với dealngon: reload (êm), không restart.
systemctl reload php8.4-fpm
$PHP artisan queue:restart

echo "Deploy complete: $(git rev-parse --short HEAD)"
