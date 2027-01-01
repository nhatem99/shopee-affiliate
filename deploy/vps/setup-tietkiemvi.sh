#!/usr/bin/env bash
# Cài tietkiemvi.com lên VPS dealngon (103.69.97.154), cạnh /var/www/zalobot. Chạy MỘT lần bằng root:
#   nano /root/setup-tietkiemvi.sh   (dán nội dung file này)   →   bash /root/setup-tietkiemvi.sh
# hoặc không hỏi gì (chạy từ xa):   ssh root@… 'CONFIRM=CHUYEN bash -s' < setup-tietkiemvi.sh
# Chạy lại được: phần đã có thì bỏ qua. Xem CLAUDE.md, mục "Chạy chung VPS với dealngon".
#
# Không có terminal (bash -s): thiếu deploy key thì in khoá rồi thoát mã 3; bước chuyển chỉ chạy khi
# CONFIRM=CHUYEN; khoá riêng cho GitHub Actions để lại ở /root/.ssh/tietkiemvi_actions (đặt vào secret
# rồi shred -u).
#
# Làm: khoá đọc repo → clone → DB MySQL riêng "tietkiemvi" + 2 tài khoản MySQL (một cho DB riêng,
# một chỉ SELECT/INSERT/UPDATE/DELETE trên DB dealngon) → .env (SHARED_DB=true) → composer/npm/migrate
# → shared-db:cutover (trang mới: lấy lại đơn Shopee của tài khoản này từ DB chung) → nginx + SSL
# → queue (supervisor) + cron → khoá deploy cho GitHub Actions (bị ép chạy update-tietkiemvi.sh).
# Không đụng mã nguồn, .env hay cấu hình nginx của dealngon.
set -euo pipefail

DOMAIN=tietkiemvi.com
VPS_IP=103.69.97.154
APP=/var/www/tietkiemvi.com
DEALNGON_APP=/var/www/zalobot
PHP=php8.4
REPO=git@github.com:nhatem99/shopee-affiliate.git
DB_NAME=tietkiemvi
DB_USER=tietkiemvi
SHARED_USER=tietkiemvi_chung
BACKUPS=/root/backups

say() { printf '\n\033[1;36m== %s\033[0m\n' "$*"; }
die() { printf '\n\033[1;31mDỪNG: %s\033[0m\n' "$*" >&2; exit 1; }
# Giá trị một biến trong file .env: bỏ nháy, bỏ chú thích cuối dòng ("APP_KEY=   # ..." là rỗng).
env_of() {
  { grep -E "^$2=" "$1" || true; } | tail -n 1 | cut -d= -f2- \
    | sed -E -e 's/^"([^"]*)".*/\1/' -e "s/^'([^']*)'.*/\1/" -e 's/[[:space:]]+#.*$//' -e 's/[[:space:]]+$//'
}
env_set() { if grep -qE "^$1=" .env; then sed -i "s|^$1=.*|$1=$2|" .env; else printf '%s=%s\n' "$1" "$2" >> .env; fi; }
git() { command git -c safe.directory="$APP" "$@"; }

# ── 0. Đúng máy, đủ công cụ ────────────────────────────────────────────────────────────────
case " $(hostname -I) " in
  *" $VPS_IP "*) ;;
  *) die "Không phải VPS dealngon ($(hostname -I))." ;;
esac
[ "$(id -u)" = 0 ] || die "Chạy bằng root."
INTERACTIVE=no
[ -t 0 ] && INTERACTIVE=yes
for cmd in git "$PHP" composer npm nginx mysql mysqldump supervisorctl openssl flock; do
  command -v "$cmd" >/dev/null || die "Thiếu $cmd."
done
[ -f "$DEALNGON_APP/.env" ] || die "Không thấy $DEALNGON_APP/.env."
command -v php-fpm8.4 >/dev/null || die "Thiếu php-fpm8.4."
DEALNGON_DB=$(env_of "$DEALNGON_APP/.env" DB_DATABASE)
[ -n "$DEALNGON_DB" ] || die "Không đọc được DB_DATABASE trong $DEALNGON_APP/.env."
[ "$DEALNGON_DB" != "$DB_NAME" ] || die "DB của dealngon trùng tên $DB_NAME."
mkdir -p "$BACKUPS" && chmod 700 "$BACKUPS"

MYSQL_ROOT=(mysql -uroot)
MYSQLDUMP_ROOT=(mysqldump -uroot)
if ! mysql -uroot -e 'SELECT 1' >/dev/null 2>&1; then
  MYSQL_ROOT=(mysql -uroot -p)
  MYSQLDUMP_ROOT=(mysqldump -uroot -p)
fi

# ── 1. Khoá đọc repo ───────────────────────────────────────────────────────────────────────
say "1/9 Khoá đọc mã nguồn trên GitHub"
install -d -m 700 /root/.ssh
[ -f /root/.ssh/tietkiemvi_repo ] || ssh-keygen -q -t ed25519 -N '' -C tietkiemvi-deploy-readonly -f /root/.ssh/tietkiemvi_repo
# Khoá máy chủ GitHub (api.github.com/meta), ghim sẵn.
echo 'github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl' > /root/.ssh/known_hosts_github
# -F /dev/null: /root/.ssh/config của máy trỏ github.com sang khoá deploy của dealngon — trang này chỉ dùng khoá riêng.
export GIT_SSH_COMMAND="ssh -F /dev/null -i /root/.ssh/tietkiemvi_repo -o IdentitiesOnly=yes -o UserKnownHostsFile=/root/.ssh/known_hosts_github -o StrictHostKeyChecking=yes"
until git ls-remote "$REPO" HEAD >/dev/null 2>&1; do
  echo "Thêm khoá dưới đây ở GitHub → nhatem99/shopee-affiliate → Settings → Deploy keys → Add deploy key"
  echo "(tên tuỳ ý, KHÔNG tích \"Allow write access\"):"
  echo
  cat /root/.ssh/tietkiemvi_repo.pub
  echo
  [ "$INTERACTIVE" = yes ] || exit 3
  read -r -p "Thêm xong thì bấm Enter... " _
done

# ── 2. Mã nguồn ────────────────────────────────────────────────────────────────────────────
say "2/9 Mã nguồn ở $APP"
if [ ! -d "$APP/.git" ]; then
  [ ! -e "$APP" ] || die "$APP đã có nhưng không phải repo git."
  git clone -q "$REPO" "$APP"
fi
cd "$APP"
git fetch -q origin main
git checkout -q main
git merge -q --ff-only origin/main

# ── 3. MySQL ───────────────────────────────────────────────────────────────────────────────
say "3/9 MySQL: DB $DB_NAME, tài khoản $DB_USER (DB riêng) và $SHARED_USER (DB $DEALNGON_DB)"
[ -f .env ] || cp .env.example .env
P_LOCAL=$(env_of .env DB_PASSWORD)
if [ -z "$P_LOCAL" ] || [ "$(env_of .env DB_USERNAME)" != "$DB_USER" ]; then P_LOCAL=$(openssl rand -hex 24); fi
P_SHARED=$(env_of .env SHARED_DB_PASSWORD)
[ -n "$P_SHARED" ] || P_SHARED=$(openssl rand -hex 24)
"${MYSQL_ROOT[@]}" <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$P_LOCAL';
ALTER USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$P_LOCAL';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'127.0.0.1';
CREATE USER IF NOT EXISTS '$SHARED_USER'@'127.0.0.1' IDENTIFIED BY '$P_SHARED';
ALTER USER '$SHARED_USER'@'127.0.0.1' IDENTIFIED BY '$P_SHARED';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`$DEALNGON_DB\`.* TO '$SHARED_USER'@'127.0.0.1';
SQL
MYSQL_PWD="$P_LOCAL" mysql -h127.0.0.1 -u"$DB_USER" -e 'SELECT 1' "$DB_NAME" >/dev/null || die "Không vào được DB $DB_NAME bằng $DB_USER."
echo "DB dealngon: $DEALNGON_DB — $(MYSQL_PWD="$P_SHARED" mysql -h127.0.0.1 -u"$SHARED_USER" -N -e 'SELECT COUNT(*) FROM users' "$DEALNGON_DB") tài khoản"

# ── 4. .env ────────────────────────────────────────────────────────────────────────────────
say "4/9 .env"
cp -p .env "$BACKUPS/tietkiemvi.env.$(date +%Y%m%d-%H%M%S)"
env_set APP_ENV production
env_set APP_DEBUG false
env_set LOG_LEVEL info
env_set APP_URL "https://$DOMAIN"
env_set DB_CONNECTION mysql
env_set DB_HOST 127.0.0.1
env_set DB_PORT 3306
env_set DB_DATABASE "$DB_NAME"
env_set DB_USERNAME "$DB_USER"
env_set DB_PASSWORD "$P_LOCAL"
env_set SHARED_DB true
env_set SHARED_DB_HOST 127.0.0.1
env_set SHARED_DB_PORT 3306
env_set SHARED_DB_DATABASE "$DEALNGON_DB"
env_set SHARED_DB_USERNAME "$SHARED_USER"
env_set SHARED_DB_PASSWORD "$P_SHARED"
chown www-data:www-data .env
chmod 640 .env

# ── 5. Cài ─────────────────────────────────────────────────────────────────────────────────
say "5/9 composer, npm, migrate (DB riêng)"
export COMPOSER_ALLOW_SUPERUSER=1
composer install --no-dev --optimize-autoloader --no-interaction
npm ci --no-audit --no-fund
npm run build
[ -n "$(env_of .env APP_KEY)" ] || $PHP artisan key:generate --force
$PHP artisan config:clear
$PHP artisan migrate --force
$PHP artisan db:seed --class=ApiConfigSeeder --force
[ -e public/storage ] || $PHP artisan storage:link
$PHP artisan geoip:update || echo "geoip:update lỗi — GeoBlock tạm dùng ip-api"
if ! command -v ffmpeg >/dev/null || [ ! -f /usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf ]; then
  (apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq ffmpeg fonts-dejavu-core) \
    || echo "Cài ffmpeg lỗi — /admin/fb-videos chưa dựng được video"
fi
chown -R www-data:www-data "$APP"
chmod -R ug+rwX storage bootstrap/cache

# ── 6. DB chung ────────────────────────────────────────────────────────────────────────────
say "6/9 Kiểm tra DB chung, rồi chuyển (trang mới)"
$PHP artisan shared-db:check
PREVIEW=$($PHP artisan shared-db:cutover 2>&1) || { echo "$PREVIEW"; die "shared-db:cutover báo lỗi."; }
echo "$PREVIEW"
if ! grep -q 'Đã chuyển sang DB chung lúc' <<<"$PREVIEW"; then
  grep -q 'trang mới' <<<"$PREVIEW" || die "DB riêng đã có khách — đây không phải lần cài mới."
  ok=${CONFIRM:-}
  [ "$INTERACTIVE" = no ] || [ -n "$ok" ] || read -r -p "Gõ CHUYEN để chạy thật (DB dealngon được backup trước): " ok
  [ "$ok" = CHUYEN ] || { echo "Chưa chuyển (cần CHUYEN). Chạy lại script khi sẵn sàng."; exit 4; }
  "${MYSQLDUMP_ROOT[@]}" --single-transaction --no-tablespaces "$DEALNGON_DB" | gzip > "$BACKUPS/dealngon-$(date +%Y%m%d-%H%M%S).sql.gz"
  ls -la "$BACKUPS" | tail -n 3
  $PHP artisan shared-db:cutover --apply
  chown -R www-data:www-data storage
fi

# ── 7. PHP-FPM riêng + Nginx ───────────────────────────────────────────────────────────────
say "7/9 PHP-FPM riêng và nginx cho $DOMAIN"
# Pool riêng: cả máy chỉ có vài tiến trình PHP, trang này có request chờ nguồn lấy mã tới ~90 giây —
# dùng chung pool thì vài khách ở đây đủ làm dealngon treo.
POOL=/etc/php/8.4/fpm/pool.d/tietkiemvi.conf
FPM_SOCK=/run/php/php8.4-fpm-tietkiemvi.sock
if [ ! -f "$POOL" ]; then
  cat > "$POOL" <<FPM
[tietkiemvi]
user = www-data
group = www-data
listen = $FPM_SOCK
listen.owner = www-data
listen.group = www-data
pm = ondemand
pm.max_children = 3
pm.process_idle_timeout = 30s
pm.max_requests = 500
FPM
  if ! php-fpm8.4 -t; then
    rm -f "$POOL"
    die "Cấu hình PHP-FPM lỗi — đã gỡ pool tietkiemvi, dealngon không bị ảnh hưởng."
  fi
  systemctl reload php8.4-fpm
  sleep 2
fi
[ -S "$FPM_SOCK" ] || die "Không thấy socket PHP-FPM $FPM_SOCK."

# Chứng chỉ tự ký dùng tạm tới khi certbot cấp bản thật: không có block 443 riêng thì https://$DOMAIN
# rơi vào block 443 của dealngon và lộ chứng chỉ dealngon.top.
SELF_CERT=/etc/ssl/certs/$DOMAIN-selfsigned.pem
SELF_KEY=/etc/ssl/private/$DOMAIN-selfsigned.key
[ -f "$SELF_CERT" ] || openssl req -x509 -nodes -newkey rsa:2048 -days 90 -subj "/CN=$DOMAIN" \
  -keyout "$SELF_KEY" -out "$SELF_CERT" 2>/dev/null
chmod 600 "$SELF_KEY"

CONF=/etc/nginx/sites-available/$DOMAIN
if [ ! -f "$CONF" ]; then
  cat > "$CONF" <<NGINX
server {
    listen 80;
    listen 443 ssl;
    ssl_certificate $SELF_CERT;
    ssl_certificate_key $SELF_KEY;
    server_name $DOMAIN www.$DOMAIN;
    root $APP/public;
    index index.php;
    charset utf-8;
    client_max_body_size 100M;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    location ~ \.php\$ {
        fastcgi_pass unix:$FPM_SOCK;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 120;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
NGINX
  ln -sf "$CONF" "/etc/nginx/sites-enabled/$DOMAIN"
fi
if ! nginx -t; then
  rm -f "/etc/nginx/sites-enabled/$DOMAIN"
  die "Cấu hình nginx lỗi — đã gỡ $DOMAIN khỏi sites-enabled, dealngon không bị ảnh hưởng."
fi
systemctl reload nginx

# ── 8. SSL ─────────────────────────────────────────────────────────────────────────────────
say "8/9 SSL"
points_here() { getent ahostsv4 "$1" | awk '{print $1}' | grep -qx "$VPS_IP"; }
if ! command -v certbot >/dev/null; then
  echo "Không có certbot — cài rồi chạy: certbot --nginx -d $DOMAIN -d www.$DOMAIN --redirect"
elif points_here "$DOMAIN"; then
  DOMAINS=(-d "$DOMAIN")
  points_here "www.$DOMAIN" && DOMAINS+=(-d "www.$DOMAIN")
  certbot --nginx "${DOMAINS[@]}" --non-interactive --agree-tos --redirect --register-unsafely-without-email \
    || echo "certbot lỗi — chạy lại tay: certbot --nginx ${DOMAINS[*]} --redirect"
else
  echo "Tên miền $DOMAIN chưa trỏ về $VPS_IP. Đổi bản ghi A (cả @ và www) ở PA Việt Nam, đợi vài phút rồi chạy:"
  echo "  certbot --nginx -d $DOMAIN -d www.$DOMAIN --redirect"
fi

# ── 9. Hàng đợi, lịch chạy, deploy tự động ────────────────────────────────────────────────
say "9/9 Queue, cron, khoá deploy cho GitHub Actions"
cat > /etc/supervisor/conf.d/tietkiemvi-queue.conf <<SUP
[program:tietkiemvi-queue]
command=$PHP $APP/artisan queue:work --sleep=3 --tries=3 --max-time=3600
directory=$APP
user=www-data
numprocs=1
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=$APP/storage/logs/queue-worker.log
SUP
supervisorctl reread >/dev/null
supervisorctl update
echo "* * * * * www-data cd $APP && $PHP artisan schedule:run >> /dev/null 2>&1" > /etc/cron.d/tietkiemvi
chmod 644 /etc/cron.d/tietkiemvi

install -m 700 "$APP/deploy/vps/update-tietkiemvi.sh" /root/update-tietkiemvi.sh
[ -f /root/.ssh/tietkiemvi_actions.pub ] || ssh-keygen -q -t ed25519 -N '' -C tietkiemvi-github-actions -f /root/.ssh/tietkiemvi_actions
PUB=$(cat /root/.ssh/tietkiemvi_actions.pub)
touch /root/.ssh/authorized_keys
chmod 600 /root/.ssh/authorized_keys
grep -qF "$PUB" /root/.ssh/authorized_keys \
  || echo "command=\"bash /root/update-tietkiemvi.sh < /dev/null\",no-pty,no-port-forwarding,no-agent-forwarding,no-X11-forwarding $PUB" >> /root/.ssh/authorized_keys
if [ -f /root/.ssh/tietkiemvi_actions ] && [ "$INTERACTIVE" = no ]; then
  echo "Khoá riêng cho GitHub Actions ở /root/.ssh/tietkiemvi_actions — đặt vào secret VPS_SSH_KEY"
  echo "(VPS_HOST=$VPS_IP, VPS_USER=root) rồi: shred -u /root/.ssh/tietkiemvi_actions"
elif [ -f /root/.ssh/tietkiemvi_actions ]; then
  echo "Ở GitHub → nhatem99/shopee-affiliate → Settings → Secrets and variables → Actions, sửa 3 secret:"
  echo "  VPS_HOST    = $VPS_IP"
  echo "  VPS_USER    = root"
  echo "  VPS_SSH_KEY = toàn bộ khoá dưới đây (cả dòng BEGIN và END):"
  echo
  cat /root/.ssh/tietkiemvi_actions
  echo
  read -r -p "Đặt xong thì bấm Enter — khoá riêng sẽ bị xoá khỏi VPS (chỉ cần nằm ở GitHub). " _
  shred -u /root/.ssh/tietkiemvi_actions
fi

say "Xong"
cat <<DONE
- Web: http://$DOMAIN (https sau khi có SSL). Admin: /admin/login bằng tài khoản admin của dealngon.
- Nhập lại ở Admin: Cấu hình API (tài khoản affiliate của trang này, AccessTrade...), Cài đặt (tỉ lệ hoàn
  tiền, bot Zalo...). Khoá ngoài (Google đăng nhập, mail, Zalo bot...) thêm vào $APP/.env rồi
  php8.4 artisan config:cache.
- Nhập báo cáo Shopee mới nhất của tài khoản này ở /admin/shopee-orders, rồi: cd $APP && php8.4 artisan cashback:sync
- Backup: $BACKUPS
DONE
