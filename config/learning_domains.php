<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Домены обучения (docs/scheduler.md §2.3.1, §2.3.4)
    |--------------------------------------------------------------------------
    */
    'defaults' => [
        'personal_title' => env('LEARN_DOMAIN_PERSONAL_TITLE', 'Личное обучение'),
        'teacher_title' => env('LEARN_DOMAIN_TEACHER_TITLE', 'Групповые занятия'),

        // Автоправило personal/group.teacher: не более 12 часов в день.
        'max_minutes_per_day' => 720,
    ],
];
