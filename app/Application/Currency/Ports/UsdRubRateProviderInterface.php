<?php

declare(strict_types=1);

namespace App\Application\Currency\Ports;

use App\Application\Currency\DTO\UsdRubRate;

/**
 * Текущий курс USD/RUB для пересчёта сумм в интерфейсе.
 */
interface UsdRubRateProviderInterface
{
    /**
     * Курс либо null, если его не удалось получить и резервного нет.
     * Реализация не должна бросать исключения: интерфейс админки
     * должен работать и без доступа к внешнему сервису.
     */
    public function current(): ?UsdRubRate;
}
