# Деплой на Beget (VPS + Docker)

Прод-стек описан в [prod.yaml](../prod.yaml), образ собирается из
[docker/prod/Dockerfile](../docker/prod/Dockerfile).

## Чем прод отличается от локального compose.yaml

| Локально (Sail) | Прод |
| --- | --- |
| `php -S` + bind-mount исходников | php-fpm 8.5 + nginx, код внутри образа |
| xdebug, Vite, selenium, mailpit | выключены/не входят в стек |
| MySQL, Meilisearch (не используются приложением) | убраны |
| Порты БД/Redis/MinIO наружу | только внутренняя сеть `backend` |
| HTTPS нет | Caddy + Let's Encrypt |
| `sail-pgsql` и т.п. | named volumes + ротация логов |

Meilisearch в прод не включён: в коде нет ни `laravel/scout`, ни обращений к
Meilisearch, сервис в `compose.yaml` остался от шаблона Sail.

## Требования

* VPS Beget Cloud: **2 vCPU / 4 ГБ RAM / 20 ГБ SSD** минимум.
  На 1 ГБ сборка может упасть по OOM (см. раздел «Если не хватает памяти»).
* Ubuntu 22.04/24.04, Docker Engine + Compose v2.
* Домен (например, `stedam.ru`), A-запись которого указывает на IP сервера.
* Открытые порты **80** и **443** (в панели Beget, если включён файрвол, и в
  `ufw`).

## 1. Docker

```bash
curl -fsSL https://get.docker.com | sh
systemctl enable --now docker
docker compose version
```

Либо в панели Beget: «Облачные серверы» → Marketplace → Docker.

## Где лежат данные

Проект называется `stedam-prod`, поэтому все тома получают этот префикс:

| Том | Что внутри |
| --- | --- |
| `stedam-prod_pgdata` | PostgreSQL |
| `stedam-prod_redisdata` | Redis (AOF: очередь, кэш, локи) |
| `stedam-prod_minio` | файлы S3-бакетов |
| `stedam-prod_storage` | `storage/` приложения: логи, бэкапы БД, public-файлы |
| `stedam-prod_caddy_data`, `stedam-prod_caddy_config` | сертификаты и состояние Caddy |

`docker compose -f prod.yaml down` контейнеры удаляет, а тома — нет.
`down -v` удаляет и данные; используйте его только осознанно.

## 2. Код

```bash
sudo mkdir -p /var/www/stedam
sudo chown "$USER":"$USER" /var/www/stedam
cd /var/www/stedam
git clone <адрес-репозитория> .
```

## 3. Окружение

```bash
cp .env.production.example .env
chmod 600 .env
```

Заполните в `.env`:

* `APP_DOMAIN`, `APP_URL`, `FRONTEND_URL` — ваш домен;
* `APP_KEY`:
  ```bash
  echo "base64:$(openssl rand -base64 32 | tr -d '\n')"
  ```
* `DB_PASSWORD` — пароль PostgreSQL (тот же уходит в контейнер `pgsql`);
* `MINIO_ROOT_PASSWORD` — и **те же значения** в
  `AWS_PUBLIC_SECRET_ACCESS_KEY` / `AWS_PRIVATE_SECRET_ACCESS_KEY`;
* `AWS_URL_PUBLIC` — `https://<домен>/s3/stedam-public`;
* `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS` — ваш домен;
* реквизиты SMTP Beget (`smtp.beget.com:465`, `MAIL_SCHEME=smtps`);
* `DEEPSEEK_API_KEY`.

Пароли пишите без пробелов и символов `$`, `#` — compose использует этот же
файл для подстановок.

## 4. Сборка и запуск

```bash
docker compose -f prod.yaml build      # 5–15 минут в первый раз
docker compose -f prod.yaml up -d
docker compose -f prod.yaml ps
```

Caddy сам получит сертификат после того, как DNS начнёт указывать на сервер.

Если на сервере уже работает хостовый nginx/apache на 80/443 (например, от
старого деплоя без Docker), Caddy не сможет занять порты. Остановите старый
веб-сервер или используйте внешний reverse proxy (раздел 10), убрав Caddy.

## 5. Инициализация

```bash
docker compose -f prod.yaml run --rm app php artisan migrate --force
docker compose -f prod.yaml run --rm app php artisan s3:config --force
```

`s3:config` создаёт бакеты `stedam-public`/`stedam-private`, ставит
публичную политику на первый и проверяет запись/чтение.

При необходимости — сидеры (только безопасные):

```bash
docker compose -f prod.yaml run --rm app php artisan db:seed --class=CountrySeeder --force
```

VAPID-ключи для push (если ещё не заполнены):

```bash
docker compose -f prod.yaml run --rm app php artisan webpush:vapid --subject="mailto:admin@stedam.ru"
```
Полученные значения впишите в `.env` и перезапустите контейнеры.

## 6. Проверка

```bash
curl -fsS https://stedam.ru/up && echo OK
docker compose -f prod.yaml logs -f caddy app
```

Публичный файл из S3 должен открываться по адресу
`https://stedam.ru/s3/stedam-public/<путь>`.

## 7. Обновление версии

При push в `main` GitHub Actions
([.github/workflows/deploy.yml](../.github/workflows/deploy.yml)) сам собирает
образ, применяет миграции и перезапускает стек. Вручную то же самое:

```bash
cd /var/www/stedam
git pull
docker compose -f prod.yaml build
docker compose -f prod.yaml run --rm -T app php artisan migrate --force
docker compose -f prod.yaml up -d --remove-orphans --wait
```

Том `storage` (логи, бэкапы, публичные файлы вне S3) сохраняется.

### Автодеплой (GitHub Actions)

Репозиторий на сервере должен лежать **в корне прод-стека**, то есть рядом с
`prod.yaml` (по умолчанию `/var/www/stedam`). Старый workflow деплоил
`/var/www/stedam/public` — при переезде либо перенесите checkout, либо задайте
переменную репозитория `DEPLOY_PATH`.

Secrets: `VPS_HOST`, `VPS_USER`, `SSH_PRIVATE_KEY`, опционально `VPS_PORT`.
Пользователь должен иметь доступ к Docker (`/etc/group`, группа `docker`).

Workflow:

1. проверяет, что есть `.env`, `APP_KEY`, `APP_DOMAIN` и доступ к Docker;
2. делает `git fetch/reset/clean` (untracked `.env` и `storage/` не трогаются);
3. собирает образ и выполняет `migrate --force`;
4. прогоняет идемпотентный `CountrySeeder`;
5. поднимает стек с `--wait` (ждёт healthy) и чистит старые образы.

Параллельные деплои запрещены через `concurrency`; при ошибке в лог
выводятся последние строки `app`. `BlockTypeSeeder` из старого workflow
удалён — такого класса в проекте больше нет.

## 8. Бэкапы

Планировщик (`scheduler`) ежедневно в 01:30 запускает
`php artisan db:backup --verify`; дампы в формате `pg_dump -Fc` лежат в томе
`storage`: `storage/app/private/backups`, хранятся `BACKUP_RETENTION_DAYS`
дней.

Скопировать дампы с сервера к себе:

```bash
docker compose -f prod.yaml cp app:/var/www/html/storage/app/private/backups ./backups
```

Для внешнего хранения поставьте `BACKUP_DISK=s3_private` — дампы уедут в
приватный бакет. Восстановление — см. [docs/db-backup-restore.md](db-backup-restore.md).

## 9. Вместо MinIO — S3 Beget

1. Создайте в панели Beget два бакета (публичный и приватный) и ключи доступа.
2. В `.env`: `AWS_ENDPOINT` (endpoint S3 Beget), `AWS_PUBLIC_*`,
   `AWS_PRIVATE_*`, `AWS_BUCKET_*`, `AWS_URL_PUBLIC`.
3. В `prod.yaml` уберите сервис `minio`, его `depends_on` у `app`/`caddy`
   и том `minio`. Маршрут `handle_path /s3/*` в Caddyfile можно удалить.
4. `docker compose -f prod.yaml up -d --build` и
   `docker compose -f prod.yaml run --rm app php artisan s3:config --force`
   (если ключам разрешено создавать бакеты; иначе настройте их в панели).

## 10. Если HTTPS уже терминирует другой прокси

Nginx Proxy Manager, Cloudflare Tunnel, хостовый nginx и т.п.:

1. Уберите сервис `caddy` из `prod.yaml`.
2. Опубликуйте приложение только на localhost:

   ```yaml
   services:
     app:
       ports:
         - "127.0.0.1:8080:80"
   ```

3. `TRUSTED_PROXIES=*` в `.env` уже задан — Laravel увидит HTTPS и реальный
   IP клиента через `X-Forwarded-*`.
4. `AWS_URL_PUBLIC` должен указывать на тот же публичный домен/путь, через
   который проксируется MinIO.

## 11. Если не хватает памяти

Сборка PHP-расширений и `npm ci` — самые тяжёлые шаги. На VPS с 1–2 ГБ
добавьте swap:

```bash
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

Количество php-fpm-воркеров задаётся в
[docker/prod/php-fpm.conf](../docker/prod/php-fpm.conf) (`pm.max_children`).

## 12. Типовые проблемы

* **502 Bad Gateway** — `docker compose -f prod.yaml logs app`; чаще всего
  ошибка в `.env` (неверный `APP_KEY`, нет доступа к БД) или права на
  `storage`.
* **Caddy не выпускает сертификат** — проверьте A-запись, что 80/443 открыты,
  и `docker compose -f prod.yaml logs caddy`.
* **Изменили `.env` — ничего не произошло** — конфиг кэшируется при старте
  контейнера: `docker compose -f prod.yaml up -d --force-recreate`.
* **Долгая загрузка/500 при больших файлах** — лимиты согласованы:
  PHP `post_max_size=120M`, nginx/Caddy `120m`.
* **Автодеплой не находит `prod.yaml`** — репозиторий на сервере лежит не в
  корне стека (например, в `public/`). Перенесите checkout или задайте
  переменную репозитория `DEPLOY_PATH`.
* **Деплой падает на `docker info`** — пользователь из `VPS_USER` не входит в
  группу `docker`: `sudo usermod -aG docker $USER` и перелогиниться.
