<?php

return [
    'conflicts' => [
        'none' => 'There are no schedule conflicts.',
        'found' => 'Schedule conflicts found: :count.',
        'notification_title' => 'Schedule conflicts',
        'notification_text' => 'Lesson conflicts found: :count.',
        'line' => 'Course ":course" (lesson ":lesson") in domain ":domain": :first_start — :first_end conflicts with course ":course2" (lesson ":lesson2") in domain ":domain2": :second_start — :second_end. Overlap: :overlap_start — :overlap_end.',
        'course_fallback' => 'Course #:id',
        'lesson_fallback' => 'Lesson #:id',
        'domain_fallback' => 'Domain #:id',
    ],
];
