# syntax=docker/dockerfile:1.7

# ============================================================================
#  Прод-образ приложения: php-fpm 8.5 + nginx + supervisor.
#  Собирается один раз, из него же работают все artisan-воркеры.
# ============================================================================

# ----------------------------------------------------------------------------
#  1. Composer-зависимости (без dev), с оптимизированным автозагрузчиком.
# ----------------------------------------------------------------------------
FROM php:8.5-cli-bookworm AS vendor

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libpq-dev libicu-dev libzip-dev \
        libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j4 pdo_pgsql intl zip bcmath gd \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/html

# Полный контекст: нужен classmap и path-репозиторий packages/.
COPY . .

RUN composer install \
        --no-dev \
        --no-scripts \
        --prefer-dist \
        --no-progress \
        --optimize-autoloader \
    && rm -rf /root/.composer/cache

# ----------------------------------------------------------------------------
#  2. Фронтенд (Vite): public/build не хранится в git.
# ----------------------------------------------------------------------------
FROM node:24-bookworm-slim AS assets

WORKDIR /app

# Официальный registry по умолчанию; на серверах, где npmjs недоступен,
# передайте зеркало: NPM_REGISTRY=https://registry.npmmirror.com docker compose build
ARG NPM_REGISTRY=https://registry.npmjs.org

COPY package.json package-lock.json ./
RUN npm config set registry "$NPM_REGISTRY" \
    && npm config set fetch-retries 5 \
    && npm config set fetch-retry-mintimeout 20000 \
    && npm config set fetch-retry-maxtimeout 120000 \
    && npm ci --ignore-scripts --no-audit --no-fund

COPY vite.config.js ./
COPY resources ./resources

RUN npm run build

# ----------------------------------------------------------------------------
#  3. PHP-расширения рантайма. Компилятор и -dev-пакеты остаются здесь и
#     не попадают в итоговый образ.
# ----------------------------------------------------------------------------
FROM php:8.5-fpm-bookworm AS extensions

# opcache в официальном образе php:8.5 уже собран и включён — отдельно
# ставить его нельзя (make install падает на пустом modules/).
# phpredis собираем с LZ4: config/database.php использует
# Redis::COMPRESSION_LZ4 для кэша.
RUN apt-get update && apt-get install -y --no-install-recommends \
        $PHPIZE_DEPS libpq-dev libicu-dev libzip-dev \
        libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev \
        liblz4-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j4 \
        pdo_pgsql pgsql intl zip bcmath gd exif pcntl \
    && cd /tmp \
    && pecl download redis-6.3.0 \
    && tar xzf redis-6.3.0.tgz \
    && cd redis-6.3.0 \
    && phpize \
    && ./configure --enable-redis-lz4 --with-liblz4 \
    && make -j4 \
    && make install \
    && docker-php-ext-enable redis \
    && cd /tmp \
    && rm -rf redis-6.3.0 redis-6.3.0.tgz \
    && rm -rf /tmp/pear /var/lib/apt/lists/*

# ----------------------------------------------------------------------------
#  4. Рантайм.
# ----------------------------------------------------------------------------
FROM php:8.5-fpm-bookworm AS runtime

ENV APP_ENV=production \
    TZ=UTC

WORKDIR /var/www/html

RUN apt-get update && apt-get install -y --no-install-recommends \
        nginx supervisor gosu curl ca-certificates \
        libpq5 libicu72 libzip4 libpng16-16 libjpeg62-turbo libwebp7 libfreetype6 \
        liblz4-1 \
        poppler-utils \
        qpdf \
        antiword \
        libreoffice-writer-nogui \
    && rm -rf /var/lib/apt/lists/*

# db:backup использует pg_dump/pg_restore. Сервер postgres:17, поэтому и
# клиент 17 — в bookworm своего 17-го нет, берём из PGDG.
RUN install -d /usr/share/postgresql-common/pgdg \
    && curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc \
        -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc \
    && echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt bookworm-pgdg main" \
        > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends postgresql-client-17 \
    && rm -rf /var/lib/apt/lists/*

COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

COPY --from=vendor /var/www/html/vendor ./vendor
COPY . .
COPY --from=assets /app/public/build ./public/build

RUN mkdir -p \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && ln -sfn ../storage/app/public public/storage \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/prod/php.ini /usr/local/etc/php/conf.d/99-app.ini
COPY docker/prod/php-fpm.conf /usr/local/etc/php-fpm.d/zzz-app.conf
COPY docker/prod/nginx.conf /etc/nginx/nginx.conf
COPY docker/prod/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/prod/entrypoint.sh /usr/local/bin/entrypoint.sh

RUN chmod +x /usr/local/bin/entrypoint.sh \
    && rm -f /etc/nginx/sites-enabled/default

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
