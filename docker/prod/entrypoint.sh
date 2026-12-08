#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

APP_USER="www-data"
APP_UID="$(id -u "$APP_USER")"
APP_GID="$(id -g "$APP_USER")"

# storage/ лежит в named volume. При первом создании тома Docker копирует
# туда каталог из образа (владелец уже www-data), но если том создан
# вручную/старым способом — выравниваем владельца один раз.
if [ "$(stat -c '%u' storage)" != "$APP_UID" ]; then
    echo "[entrypoint] выставляю права на storage (один раз)…"
    chown -R "$APP_UID:$APP_GID" storage
fi

# public/storage -> storage/app/public (идемпотентно).
if [ ! -e public/storage ]; then
    ln -sfn ../storage/app/public public/storage
fi

# Конфиг кэшируется в самом контейнере при старте: значения приходят из
# .env через env_file и различаются между стендами. После изменения .env
# нужно ПЕРЕСОЗДАТЬ контейнер (up -d --force-recreate): restart не
# перечитывает env_file и оставит старые переменные.
# APP_SKIP_CONFIG_CACHE=1 — отключить.
if [ "${APP_SKIP_CONFIG_CACHE:-0}" != "1" ]; then
    gosu "$APP_USER" php artisan config:cache --quiet
fi

if [ "$#" -gt 0 ]; then
    exec gosu "$APP_USER" "$@"
fi

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
