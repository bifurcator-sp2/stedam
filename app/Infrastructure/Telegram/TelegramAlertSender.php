<?php

declare(strict_types=1);

namespace App\Infrastructure\Telegram;

use App\Domain\Health\Enums\HealthStatus;
use App\Events\HealthStatusChanged;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Отправка health-алертов в Telegram Bot API.
 *
 * Настройки — config/health.php: telegram.enabled / bot_token / chat_ids.
 * Получатели — админские чаты (личные или группа), перечисленные в
 * HEALTH_TELEGRAM_CHAT_IDS. Один алерт = одно сообщение на каждый chat_id,
 * независимо от количества админов в БД: это исключает дубли, которые
 * появились бы при отправке через канал нотификации на каждого User.
 *
 * Ошибки Telegram не пробрасываются: health-check не должен падать из-за
 * недоступности внешнего сервиса. Они логируются без токена бота.
 */
final readonly class TelegramAlertSender
{
    public function __construct(private Repository $config) {}

    public function send(HealthStatusChanged $event): void
    {
        $settings = (array) $this->config->get('health.telegram', []);

        if (! (bool) ($settings['enabled'] ?? false)) {
            return;
        }

        $token = trim((string) ($settings['bot_token'] ?? ''));
        $chatIds = array_values(array_filter(
            array_map('strval', (array) ($settings['chat_ids'] ?? [])),
            static fn (string $id): bool => $id !== '',
        ));

        if ($token === '') {
            Log::warning('Health Telegram: не задан HEALTH_TELEGRAM_BOT_TOKEN');

            return;
        }

        if ($chatIds === []) {
            Log::warning('Health Telegram: не задан HEALTH_TELEGRAM_CHAT_IDS');

            return;
        }

        $text = mb_substr($this->format($event), 0, 4000, 'UTF-8');

        foreach ($chatIds as $chatId) {
            try {
                $response = Http::timeout(10)
                    ->acceptJson()
                    ->asJson()
                    ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                        'chat_id' => $chatId,
                        'text' => $text,
                        'disable_web_page_preview' => true,
                    ]);

                if (! $response->successful() || $response->json('ok') !== true) {
                    Log::warning('Health Telegram: сообщение не отправлено', [
                        'chat_id' => $chatId,
                        'status' => $response->status(),
                    ]);
                }
            } catch (Throwable $e) {
                Log::warning('Health Telegram: ошибка отправки', [
                    'chat_id' => $chatId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function format(HealthStatusChanged $event): string
    {
        $recovery = $event->isRecovery();
        $icon = $recovery
            ? '✅'
            : ($event->to === HealthStatus::Critical ? '🚨' : '⚠️');

        $title = $recovery
            ? "Восстановление: {$event->component}"
            : "Health alert: {$event->component} — {$event->to->label()}";

        $lines = [
            $icon.' '.$title,
            $event->message,
            '',
            'check: '.$event->checkKey,
            'status: '.$event->from->value.' → '.$event->to->value,
            'occurred_at: '.$event->occurredAt->toIso8601String(),
        ];

        if ($event->context !== []) {
            $context = json_encode(
                $event->context,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );

            if (is_string($context)) {
                $lines[] = 'context: '.$context;
            }
        }

        return implode("\n", $lines);
    }
}
