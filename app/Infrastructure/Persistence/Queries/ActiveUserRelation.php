<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Queries;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Условия «действующей» связи графа user_relations.
 *
 * Связь действует, если:
 *   - уже началась: active_from IS NULL или active_from <= now();
 *   - ещё не закончилась: active_to IS NULL или active_to > now().
 *
 * Формула зафиксирована в одном месте: иначе scope прохождений (Learn),
 * контекст курсов (Course) и счётчики профиля (Community) начнут расходиться
 * на граничных датах.
 *
 * Момент сравнения передаётся параметром и по умолчанию берётся из PHP
 * (now()). Так условие не зависит от часового пояса сессии БД: PostgreSQL
 * сравнивает timestampTz по абсолютному времени, а NOW() в базе с другой
 * зоной (например, в тестах) дал бы другой момент.
 */
final class ActiveUserRelation
{
    /**
     * Оба условия активности (началась и не закончилась).
     *
     * @template TBuilder of QueryBuilder|EloquentBuilder
     * @param TBuilder $query
     * @return TBuilder
     */
    public static function apply(QueryBuilder|EloquentBuilder $query, ?DateTimeInterface $now = null): QueryBuilder|EloquentBuilder
    {
        $now ??= now();
        $from = 'active_from';
        $to = 'active_to';

        return $query->where(function (QueryBuilder|EloquentBuilder $q) use ($from, $now): void {
            $q->whereNull($from)
                ->orWhere($from, '<=', $now);
        })->where(function (QueryBuilder|EloquentBuilder $q) use ($to, $now): void {
            $q->whereNull($to)
                ->orWhere($to, '>', $now);
        });
    }

    /**
     * Только условие «ещё не закончилась» — как читали граф до появления
     * active_from. Нужен читателям, которым важна лишь дата окончания.
     *
     * @template TBuilder of QueryBuilder|EloquentBuilder
     * @param TBuilder $query
     * @return TBuilder
     */
    public static function notEnded(QueryBuilder|EloquentBuilder $query, ?DateTimeInterface $now = null): QueryBuilder|EloquentBuilder
    {
        $now ??= now();
        $to = 'active_to';

        return $query->where(function (QueryBuilder|EloquentBuilder $q) use ($to, $now): void {
            $q->whereNull($to)
                ->orWhere($to, '>', $now);
        });
    }
}
