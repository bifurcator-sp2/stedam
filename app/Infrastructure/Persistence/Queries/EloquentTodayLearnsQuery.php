<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Queries;

use App\Application\Learn\DTOs\TodayLearn;
use App\Application\Learn\Ports\TodayLearnsQueryInterface;
use App\Application\Shared\Clock;
use App\Domain\Learn\ValueObjects\UserId;
use App\Models\Learn as LearnModel;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Занятия ученика на текущий локальный день в каждом домене.
 *
 * «Сегодня» определяется в timezone домена занятия (для legacy-строк без
 * домена — в app timezone). Поэтому один запрос может объединять домены с
 * разными часовыми поясами: дата и местное время start_local считаются
 * именно для домена конкретной строки, а сортировка — по абсолютному
 * времени начала.
 */
final readonly class EloquentTodayLearnsQuery implements TodayLearnsQueryInterface
{
    public function __construct(
        private Clock $clock,
    ) {}

    /**
     * @return list<TodayLearn>
     */
    public function forUser(UserId $userId): array
    {
        $now = $this->clock->now();
        $utc = new DateTimeZone('UTC');

        // Запас в сутки в обе стороны покрывает любые часовые пояса
        // (UTC-12..UTC+14); точная «сегодняшность» проверяется ниже по
        // timezone домена.
        $from = $now->setTimezone($utc)->modify('-1 day');
        $to = $now->setTimezone($utc)->modify('+1 day');

        /** @var list<LearnModel> $models */
        $models = LearnModel::query()
            ->where('user_id', $userId->value)
            ->whereNull('archived_at')
            ->whereNotNull('schedule_date')
            ->whereBetween('schedule_date', [
                $from->format('Y-m-d H:i:sP'),
                $to->format('Y-m-d H:i:sP'),
            ])
            ->with(['lesson:id,title', 'learnDomain', 'planeSchedule:id,object,object_id'])
            ->get()
            ->all();

        $todayByTimezone = [];
        $items = [];

        foreach ($models as $model) {
            $instant = DateTimeImmutable::createFromInterface($model->schedule_date);
            $timezoneName = $model->learnDomain?->timezone
                ?? (string) config('app.timezone', 'UTC');
            $timezone = new DateTimeZone($timezoneName);

            $localDate = $instant->setTimezone($timezone)->format('Y-m-d');
            $today = $todayByTimezone[$timezoneName]
                ??= $now->setTimezone($timezone)->format('Y-m-d');

            if ($localDate !== $today) {
                continue;
            }

            $items[] = new TodayLearn(
                learnId: (int) $model->id,
                lessonId: (int) $model->lesson_id,
                lessonTitle: $model->lesson?->title,
                learnDomainId: $model->learn_domain_id,
                domainTitle: $model->learnDomain?->title,
                domainType: $model->learnDomain?->type?->value,
                timezone: $timezoneName,
                planeScheduleId: $model->plane_schedule_id,
                object: $model->planeSchedule?->object,
                objectId: $model->planeSchedule?->object_id,
                status: $model->status->value,
                scheduleDate: $instant,
                localDate: $localDate,
                startLocal: $instant->setTimezone($timezone)->format('H:i'),
            );
        }

        usort(
            $items,
            static fn (TodayLearn $a, TodayLearn $b): int => $a->scheduleDate->getTimestamp() <=> $b->scheduleDate->getTimestamp()
                ?: $a->learnId <=> $b->learnId,
        );

        return $items;
    }
}
