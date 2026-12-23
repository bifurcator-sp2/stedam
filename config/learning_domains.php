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

        // Автоправило personal/group.teacher: не более 6 уроков в день.
        'max_lessons_per_day' => env('LEARN_DOMAIN_MAX_LESSONS_PER_DAY', 6),
    ],
];
