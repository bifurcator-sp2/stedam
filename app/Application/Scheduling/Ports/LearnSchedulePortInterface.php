<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Ports;

use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\UserId;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use DateTimeImmutable;

/**
 * Идемпотентное создание/поиск прохождений из расписания
 * (docs/scheduler.md §2.6: LearnSchedulePort).
 *
 * Learn не знает о расписании: порт живёт в Scheduling, а реализация
 * использует LearnRepositoryInterface.
 */
interface LearnSchedulePortInterface
{
    /**
     * Создать scheduled Learn урока плана, если активного для
     * (user, lesson, plan) ещё нет. Возвращает существующий либо новый.
     */
    public function schedule(
        UserId $studentId,
        LessonId $lessonId,
        LearnDomainId $learnDomainId,
        PlaneScheduleId $planeScheduleId,
        DateTimeImmutable $scheduledAt,
        DateTimeImmutable $now,
    ): Learn;

    /**
     * Выдать урок-задание из плана без schedule_date (status created).
     * Идемпотентно: если активное прохождение для (user, lesson, plan) уже
     * есть, возвращает его.
     */
    public function assignUnscheduled(
        UserId $studentId,
        LessonId $lessonId,
        LearnDomainId $learnDomainId,
        PlaneScheduleId $planeScheduleId,
        DateTimeImmutable $now,
    ): Learn;

    /**
     * Все прохождения ученика по плану (включая завершённые) — для
     * определения следующего урока в последовательности.
     *
     * @return list<Learn>
     */
    public function listForPlanUser(
        PlaneScheduleId $planeScheduleId,
        UserId $studentId,
    ): array;

    /**
     * Запланированные, но ещё не начатые прохождения плана (для
     * перепланирования, docs/scheduler.md §2.5.5).
     *
     * @return list<Learn>
     */
    public function listScheduledUnstarted(PlaneScheduleId $planeScheduleId): array;

    /**
     * Перенести scheduled-прохождение на новую дату. Допустимо только для
     * ещё не начатого (status = scheduled, started_at IS NULL).
     */
    public function rescheduleScheduled(
        Learn $learn,
        DateTimeImmutable $scheduledAt,
        DateTimeImmutable $now,
    ): Learn;

    /**
     * Есть ли по плану начатое прохождение
     * (in_progress/done/graded) — тогда сдвигать plan.date_from нельзя.
     */
    public function hasStartedLearns(PlaneScheduleId $planeScheduleId): bool;

    /**
     * Архивировать будущие scheduled-прохождения ученика по плану, ещё не
     * начатые (docs/scheduler.md §2.3.3, §2.5.4). Возвращает число
     * заархивированных.
     */
    public function archiveFutureScheduledForUser(
        PlaneScheduleId $planeScheduleId,
        UserId $studentId,
        DateTimeImmutable $now,
    ): int;

    /**
     * Физически удалить ещё не начатые learns плана (docs/scheduler.md
     * §2.3.2, удаление плана): status ∈ created/scheduled, started_at NULL.
     *
     * @return int число удалённых прохождений
     */
    public function deleteUnstartedForPlan(PlaneScheduleId $planeScheduleId): int;
}
