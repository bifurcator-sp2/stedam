#!/usr/bin/env bash
#
# Внешний watchdog для VPS (host cron). Внутренний health-checker живёт
# внутри приложения и не может сообщить, если упали app/PostgreSQL/scheduler.
#
# Установка:
#   install -m 0755 docker/prod/health-watchdog.sh /usr/local/bin/stedam-health-watchdog.sh
#   crontab -e
#   * * * * * HEALTH_URL=https://stedam.ru/up HEALTH_METRICS_TOKEN=... /usr/local/bin/stedam-health-watchdog.sh
#
# Сейчас пишет в syslog (logger). Когда появится Telegram-бот — сюда же
# добавляется прямая отправка в Bot API (Laravel может быть недоступен).

set -euo pipefail

HEALTH_URL="${HEALTH_URL:-https://stedam.ru/up}"
METRICS_URL="${HEALTH_METRICS_URL:-${HEALTH_URL%/up}/metrics}"
METRICS_TOKEN="${HEALTH_METRICS_TOKEN:-}"

log() {
    # В контейнерах/CI /dev/log может отсутствовать — не считаем это ошибкой.
    if command -v logger >/dev/null 2>&1; then
        logger -t stedam-health "$1" 2>/dev/null || true
    fi
}

fail() {
    local message="$1"
    log "CRITICAL: ${message}"
    echo "CRITICAL: ${message}" >&2
    exit 1
}

if ! curl -fsS --max-time 5 "$HEALTH_URL" >/dev/null 2>&1; then
    fail "app /up недоступен: ${HEALTH_URL}"
fi

if [[ -n "$METRICS_TOKEN" ]]; then
    metrics="$(curl -fsS --max-time 5 \
        -H "Authorization: Bearer ${METRICS_TOKEN}" \
        "$METRICS_URL" 2>/dev/null)" || fail "metrics недоступны: ${METRICS_URL}"

    if ! grep -q 'health_status{check="scheduler.heartbeat",component="scheduler",status="ok"} 1' <<<"$metrics"; then
        fail "scheduler.heartbeat не в статусе ok"
    fi
fi

log "OK: ${HEALTH_URL}"
