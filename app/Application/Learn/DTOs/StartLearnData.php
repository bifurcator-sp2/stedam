<?php

declare(strict_types=1);

namespace App\Application\Learn\DTOs;

use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\UserId;

final readonly class StartLearnData
{
    public function __construct(
        public UserId $userId,      // из auth
        public LessonId $lessonId,  // из body
        // Опциональный контекст: конкретный план/домен, если клиент
        // стартует запланированное прохождение из расписания
        // (docs/scheduler.md §2.3.5). null — legacy-поиск по паре ученик–урок.
        public ?int $planeScheduleId = null,
        public ?int $learnDomainId = null,
    ) {}
}
