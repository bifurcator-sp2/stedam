<?php

declare(strict_types=1);

use App\Application\Course\Strategies\AdmissionStrategyInterface;
use App\Application\Course\Strategies\AverageLessonGradesStrategy;
use App\Application\Course\Strategies\CompletionStrategyInterface;
use App\Application\Course\Strategies\GradeStrategyInterface;
use App\Application\Course\Strategies\LessonCountCompletionStrategy;
use App\Application\Course\Strategies\SequentialAdmissionStrategy;

/**
 * Конфигурация домена курсов.
 *
 * Стратегии (§7) подключаются через интерфейс — чтобы можно было поменять
 * правило оценки/допуска, не трогая Actions и домен.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Стратегии
    |--------------------------------------------------------------------------
    |
    | grade      — как из оценок уроков получить оценку курса;
    | completion — как посчитать пройденность курса;
    | admission  — кто допущен к следующему уроку (dormant: порог временно
    |              не учитывается в решениях о доступе, см. docs/scheduler.md
    |              §2.3.6, §2.8).
    |
    */

    'strategies' => [
        'grade' => AverageLessonGradesStrategy::class,
        'completion' => LessonCountCompletionStrategy::class,
        'admission' => SequentialAdmissionStrategy::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Разрешение стратегий по имени
    |--------------------------------------------------------------------------
    */

    'contracts' => [
        GradeStrategyInterface::class => 'strategies.grade',
        CompletionStrategyInterface::class => 'strategies.completion',
        AdmissionStrategyInterface::class => 'strategies.admission',
    ],

];
