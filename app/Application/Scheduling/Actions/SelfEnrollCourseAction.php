<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Actions\EnsurePersonalDomainAction;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

/**
 * Самостоятельная запись ученика на курс (docs/scheduler.md §2.5.6):
 * создаёт план в personal-домене; владелец автоматически записывается на
 * него (см. CreatePlaneScheduleAction). Курс не обязан стоять в расписании.
 * Для платформенного курса дата начала не может быть раньше сегодняшнего
 * локального дня personal-домена (сегодняшняя дата допустима).
 */
final readonly class SelfEnrollCourseAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private EnsurePersonalDomainAction $ensurePersonalDomain,
        private CreatePlaneScheduleAction $createPlan,
    ) {}

    public function execute(
        UserId $userId,
        int $courseId,
        DateTimeImmutable|string $dateFrom,
        ?PlanRules $rules = null,
    ): PlaneSchedule {
        $domain = $this->domains->findPersonalByUser($userId)
            ?? $this->ensurePersonalDomain->execute($userId);

        $domainId = $domain->id()
            ?? throw new LogicException('Saved personal domain must have an id');

        return $this->createPlan->execute(
            actorId: $userId,
            domainId: $domainId,
            object: PlanObject::course($courseId),
            dateFrom: $this->parseDateFrom($dateFrom, $domain->timezone()->toDateTimeZone()),
            rules: $rules,
        );
    }

    /**
     * Дата без времени трактуется как начало локального дня personal-домена:
     * так «сегодня» от фронтенда совпадает с сегодняшним днём расписания.
     */
    private function parseDateFrom(
        DateTimeImmutable|string $dateFrom,
        DateTimeZone $timezone,
    ): DateTimeImmutable {
        if ($dateFrom instanceof DateTimeImmutable) {
            return $dateFrom;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1) {
            return new DateTimeImmutable($dateFrom.' 00:00:00', $timezone);
        }

        return (new DateTimeImmutable($dateFrom))->setTimezone(new DateTimeZone('UTC'));
    }
}
