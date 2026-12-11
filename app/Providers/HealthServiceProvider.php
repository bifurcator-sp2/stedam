<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\HealthStatusChanged;
use App\Infrastructure\Health\HealthCheckRegistry;
use App\Listeners\Health\NotifyAdminsAboutHealthStatusChange;
use App\Listeners\Health\SendTelegramHealthAlert;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Health checks: реестр проверок + явная регистрация слушателя.
 *
 * В bootstrap/app.php стоит withEvents(discover: false), поэтому слушатели
 * НЕ находятся автоматом — регистрируем здесь.
 */
final class HealthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(HealthCheckRegistry::class);
    }

    public function boot(): void
    {
        Event::listen(
            HealthStatusChanged::class,
            NotifyAdminsAboutHealthStatusChange::class,
        );

        // Telegram-дубль алерта: одно сообщение на событие, независимо
        // от количества админов в БД (см. SendTelegramHealthAlert).
        Event::listen(
            HealthStatusChanged::class,
            SendTelegramHealthAlert::class,
        );
    }
}
