<?php

declare(strict_types=1);

use App\Domain\Learn\ValueObjects\SnapshotHash;
use Tests\TestCase;

// Unit-тесты домена идут без Laravel — Domain от него не зависит.
// Feature — с TestCase (для HTTP и БД).
uses(TestCase::class)->in('Feature');

// beforeEach() Pest выполняет раньше setUp(), поэтому подготавливаем тестовые
// диски здесь: Storage::fake() не должен натыкаться на каталоги другого uid.
uses()->beforeEach(function (): void {
    TestCase::prepareFakeDisks();
})->in('Feature');

if (!function_exists('occupiedSlot')) {
    /**
     * Занятый слот домена для unit-тестов планировщика.
     */
    function occupiedSlot(
        \App\Domain\Scheduling\ValueObjects\TimeInterval $interval,
        float $weight = \App\Domain\Scheduling\ValueObjects\LessonWeight::DEFAULT,
    ): \App\Domain\Scheduling\ValueObjects\OccupiedSlot {
        return new \App\Domain\Scheduling\ValueObjects\OccupiedSlot($interval, $weight);
    }
}

if (!function_exists('legacyHourlyDomainRules')) {
    /**
     * Legacy-правила домена с окнами 08:00–14:00 и часовыми слотами.
     */
    function legacyHourlyDomainRules(
        int $maxMinutesPerDay = 0,
        int $maxLessonsPerDay = 6,
        int $maxLessonsPerWeek = 0,
    ): \App\Domain\Scheduling\ValueObjects\ScheduleRules {
        return \App\Domain\Scheduling\ValueObjects\ScheduleRules::fromArray([
            'version' => 1,
            'availability' => [[
                'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
                'windows' => [['from' => '08:00', 'to' => '14:00']],
            ]],
            'limits' => [
                'max_minutes_per_day' => $maxMinutesPerDay,
                'max_lessons_per_day' => $maxLessonsPerDay,
                'max_lessons_per_week' => $maxLessonsPerWeek,
            ],
        ]);
    }
}

if (!function_exists('domainNow')) {
    /**
     * Фиксированный «сейчас» — 2025-01-01 12:00:00 UTC.
     */
    function domainNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('2025-01-01 12:00:00 UTC');
    }
}

if (!function_exists('domainLater')) {
    /**
     * «Сейчас + 30 минут» — для проверки, что statusDate обновился.
     */
    function domainLater(): DateTimeImmutable
    {
        return new DateTimeImmutable('2025-01-01 12:30:00 UTC');
    }
}

if (!function_exists('domainSnapshot')) {
    function domainSnapshot(): SnapshotHash
    {
        return SnapshotHash::fromContent('lesson-payload');
    }
}

if (!function_exists('domainQuestions')) {
    /**
     * LearnQuestions с заданиями по заданным индексам (по умолчанию — [1]).
     * Индексы заданий должны совпадать с индексами ответов-штрихов
     * (strokeAnswers()) — это ключевой инвариант §8.1.
     */
    function domainQuestions(int ...$indices): \App\Domain\Learn\ValueObjects\LearnQuestions
    {
        $indices = $indices === [] ? [1] : $indices;

        return \App\Domain\Learn\ValueObjects\LearnQuestions::fromItems(
            array_map(
                static fn (int $i): \App\Domain\Learn\ValueObjects\QuestionItem =>
                    new \App\Domain\Learn\ValueObjects\QuestionItem(
                        index: $i,
                        question: "Q{$i}",
                        answer: 'A',
                        solution: 'S',
                        topic: 'math.test',
                        difficulty: 0.5,
                        seed: $i,
                    ),
                $indices,
            ),
        );
    }
}

if (!function_exists('strokeAnswers')) {
    /**
     * LearnAnswers с единственным ответом-штрихами по индексу задания.
     */
    function strokeAnswers(int $index = 1): \App\Domain\Learn\ValueObjects\LearnAnswers
    {
        return \App\Domain\Learn\ValueObjects\LearnAnswers::fromArray([strokeAnswer($index)]);
    }
}

if (!function_exists('strokeAnswer')) {
    /**
     * Сырой блок-ответ whiteboard для заданного индекса задания.
     *
     * @return array{index: int, version: int, strokes: list<array<string, mixed>>, whiteboard_width: int, whiteboard_height: int}
     */
    function strokeAnswer(int $index = 1): array
    {
        return [
            'index'            => $index,
            'version'          => 1,
            'strokes'          => [
                ['id' => "s_{$index}", 'points' => [['x' => 1.0, 'y' => 2.0]]],
            ],
            'whiteboard_width'  => 854,
            'whiteboard_height' => 314,
        ];
    }
}

if (!function_exists('domainZone')) {
    function domainZone(string $name = 'Europe/Moscow'): DateTimeZone
    {
        return new DateTimeZone($name);
    }
}

if (!function_exists('learnDomainDeps')) {
    /**
     * Зависимости для действий Learn, создающих домен personal:
     * in-memory репозиторий доменов + EnsurePersonalDomainAction.
     *
     * @return array{0: \Tests\Support\Fakes\InMemoryLearnDomainRepository, 1: \App\Application\LearningDomains\Actions\EnsurePersonalDomainAction}
     */
    function learnDomainDeps(?\Tests\Support\FrozenClock $clock = null): array
    {
        $clock ??= new \Tests\Support\FrozenClock(new DateTimeImmutable('2025-01-01 12:00:00 UTC'));
        $domains = new \Tests\Support\Fakes\InMemoryLearnDomainRepository();

        $ensure = new \App\Application\LearningDomains\Actions\EnsurePersonalDomainAction(
            $domains,
            new \Tests\Support\Fakes\FakeTransactionManager(),
            $clock,
        );

        return [$domains, $ensure];
    }
}
