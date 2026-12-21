<?php

declare(strict_types=1);

use App\Domain\Health\Enums\HealthStatus;
use App\Events\HealthStatusChanged;
use App\Infrastructure\Telegram\TelegramAlertSender;
use App\Listeners\Health\SendTelegramHealthAlert;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

function tgHealthEvent(): HealthStatusChanged
{
    return new HealthStatusChanged(
        checkKey: 'queue.worker.heartbeat',
        component: 'queue',
        from: HealthStatus::Ok,
        to: HealthStatus::Critical,
        message: 'Воркер не отвечает',
        context: ['age_seconds' => 600],
        occurredAt: CarbonImmutable::parse('2026-12-11T15:00:00+00:00'),
    );
}

it('отправляет один Telegram-алерт на каждый chat_id', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    config([
        'health.telegram.enabled' => true,
        'health.telegram.bot_token' => 'TEST_TOKEN',
        'health.telegram.chat_ids' => ['123', '456'],
    ]);

    app(TelegramAlertSender::class)->send(tgHealthEvent());

    Http::assertSentCount(2);

    Http::assertSent(function ($request): bool {
        $text = (string) ($request['text'] ?? '');

        return str_contains($request->url(), '/botTEST_TOKEN/sendMessage')
            && $request['chat_id'] === '123'
            && str_contains($text, 'Health alert: queue')
            && str_contains($text, 'Воркер не отвечает')
            && str_contains($text, 'queue.worker.heartbeat');
    });
});

it('ничего не отправляет, если Telegram выключен', function (): void {
    Http::fake();

    config([
        'health.telegram.enabled' => false,
        'health.telegram.bot_token' => 'TEST_TOKEN',
        'health.telegram.chat_ids' => ['123'],
    ]);

    app(TelegramAlertSender::class)->send(tgHealthEvent());

    Http::assertNothingSent();
});

it('ничего не отправляет без chat_ids', function (): void {
    Http::fake();

    config([
        'health.telegram.enabled' => true,
        'health.telegram.bot_token' => 'TEST_TOKEN',
        'health.telegram.chat_ids' => [],
    ]);

    app(TelegramAlertSender::class)->send(tgHealthEvent());

    Http::assertNothingSent();
});

it('слушатель дублирует алерт в Telegram', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    config([
        'health.telegram.enabled' => true,
        'health.telegram.bot_token' => 'TEST_TOKEN',
        'health.telegram.chat_ids' => ['123'],
    ]);

    // Под artisan test провайдер мог зарегистрировать слушатель дважды.
    Event::forget(HealthStatusChanged::class);
    Event::listen(HealthStatusChanged::class, SendTelegramHealthAlert::class);

    Event::dispatch(tgHealthEvent());

    Http::assertSentCount(1);
});
