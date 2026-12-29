<?php

declare(strict_types=1);

namespace App\Application\Learn\Ports;

use App\Domain\Learn\Entities\Learn;

/**
 * Правила допуска к старту существующего прохождения.
 *
 * Ученик больше не создаёт прохождения вручную: стартовать можно только
 * Learn, который уже выдан планом (занятие — scheduled, задание — created
 * без даты) либо запланирован учителем. Для плановых learns дополнительно
 * действует строгая последовательность уроков курса.
 *
 * Порт принадлежит контексту Learn; реализация живёт в инфраструктуре
 * Scheduling и знает о плане/курсе.
 */
interface LearnStartPolicyInterface
{
    /**
     * @throws \App\Application\Learn\Exceptions\LearnAccessDenied
     */
    public function assertCanStart(Learn $learn): void;
}
