#!/usr/bin/env bash
# Brings the whole bot up on a clean Ubuntu 24.04, or updates an existing install. Safe to run again.
#
# First run on a fresh server (as root):
#   git clone git@github.com:maksakoviliya/lifts-bot.git /var/www/lifts-bot   # needs a deploy key on the server
#   /var/www/lifts-bot/scripts/deploy.sh      # creates .env and stops: fill it in
#   /var/www/lifts-bot/scripts/deploy.sh      # installs and starts everything
# Update later: run the same script again (it does git pull).
set -euo pipefail

APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PHP=php8.4
WEB_USER=www-data
cd "$APP_DIR"

[ "$(id -u)" = 0 ] || { echo "Run as root"; exit 1; }

env_get() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }
artisan() { sudo -u "$WEB_USER" "$PHP" artisan "$@"; }

echo "==> Packages"
if ! command -v "$PHP" >/dev/null; then
    apt-get update
    apt-get install -y software-properties-common
    add-apt-repository -y ppa:ondrej/php
    apt-get update
    apt-get install -y nginx mysql-server git unzip curl \
        $PHP-fpm $PHP-cli $PHP-mysql $PHP-mbstring $PHP-xml $PHP-curl $PHP-zip $PHP-gd $PHP-intl $PHP-bcmath
fi
if ! command -v composer >/dev/null; then
    curl -sS https://getcomposer.org/installer | "$PHP" -- --install-dir=/usr/local/bin --filename=composer
fi

if [ ! -f .env ]; then
    cp .env.example .env
    # info, not debug: debug dumps every Telegram update; daily: old log files get removed
    sed -i -e 's/^APP_ENV=.*/APP_ENV=production/' -e 's/^APP_DEBUG=.*/APP_DEBUG=false/' \
        -e 's/^LOG_LEVEL=.*/LOG_LEVEL=info/' -e 's/^LOG_STACK=.*/LOG_STACK=daily/' \
        -e 's/^DB_HOST=.*/DB_HOST=127.0.0.1/' -e 's/^DB_USERNAME=.*/DB_USERNAME=lifts_bot/' \
        -e "s/^DB_PASSWORD=.*/DB_PASSWORD=$(openssl rand -hex 16)/" .env
    echo
    echo "Created $APP_DIR/.env. Fill in APP_URL, TELEGRAM_BOT_TOKEN and the other secrets, then run this script again."
    exit 0
fi

echo "==> Code"
git pull --ff-only
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction
mkdir -p storage/app storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
chown -R "$WEB_USER": storage bootstrap/cache .env
chmod 640 .env

echo "==> Database"
DB_NAME="$(env_get DB_DATABASE)"
DB_USER="$(env_get DB_USERNAME)"
DB_PASS="$(env_get DB_PASSWORD)"
mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL

echo "==> Laravel"
[ -n "$(env_get APP_KEY)" ] || artisan key:generate --force
artisan migrate --force
artisan optimize

echo "==> Scheduler (cron)"
# the scheduler starts telegram:poll every minute along with the parsers
echo "* * * * * $WEB_USER cd $APP_DIR && $PHP artisan schedule:run >> /dev/null 2>&1" > /etc/cron.d/lifts-bot
chmod 644 /etc/cron.d/lifts-bot

echo "==> Nginx"
HOST="$(env_get APP_URL | sed -E 's#^https?://##; s#[:/].*##')"
cat > /etc/nginx/sites-available/lifts-bot <<NGINX
server {
    listen 80;
    server_name $HOST;
    root $APP_DIR/public;
    index index.php;
    client_max_body_size 10m;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/$PHP-fpm.sock;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}
NGINX
ln -sf /etc/nginx/sites-available/lifts-bot /etc/nginx/sites-enabled/lifts-bot
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx "$PHP-fpm"

echo
echo "Done. The bot polls Telegram from cron within a minute."
# Let's Encrypt gives no certificates for a bare IP
if [[ ! "$HOST" =~ ^[0-9.]+$ ]] && [ ! -d "/etc/letsencrypt/live/$HOST" ]; then
    echo "HTTPS for the admin panel (after the domain points here):"
    echo "  apt-get install -y certbot python3-certbot-nginx && certbot --nginx -d $HOST"
fi
