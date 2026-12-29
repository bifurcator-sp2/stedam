<?php

return [
    'conflicts' => [
        'none' => 'Пересечений в расписании нет.',
        'found' => 'Найдено пересечений в расписании: :count.',
        'notification_title' => 'Пересечения в расписании',
        'notification_text' => 'Найдено пересечений занятий: :count.',
        'line' => 'Курс «:course» (урок «:lesson») в домене «:domain»: :first_start — :first_end пересекается с курсом «:course2» (урок «:lesson2») в домене «:domain2»: :second_start — :second_end. Общее время: :overlap_start — :overlap_end.',
        'course_fallback' => 'Курс #:id',
        'lesson_fallback' => 'Урок #:id',
        'domain_fallback' => 'Домен #:id',
    ],
];
