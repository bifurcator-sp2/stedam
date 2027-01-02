<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\ValueObjects;

use App\Domain\CourseImport\Enums\CourseImportDifficulty;
use App\Domain\Shared\ValueObjects\LlmCost;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Предварительная оценка работы. Не гарантия: факт может отличаться,
 * поэтому рядом с оценкой всегда лежат исходные stats и createdAt, а
 * согласование привязано к конкретному манифесту.
 */
final readonly class CourseImportEstimate
{
    public readonly int $totalTokens;

    public function __construct(
        public CourseImportDifficulty $difficulty,
        public int $difficultyScore,
        public int $inputTokens,
        public int $outputTokens,
        public int $timeSeconds,
        public int $lessons,
        public int $blocks,
        public CourseImportSourceStats $source,
        public string $notes,
        public DateTimeImmutable $createdAt,
        public ?LlmCost $cost = null,
    ) {
        if ($difficultyScore < 1 || $difficultyScore > 5) {
            throw new InvalidArgumentException('Difficulty score must be between 1 and 5.');
        }

        if ($inputTokens < 0 || $outputTokens < 0) {
            throw new InvalidArgumentException('Token estimates cannot be negative.');
        }

        if ($timeSeconds < 0 || $lessons < 1 || $blocks < 1) {
            throw new InvalidArgumentException('Invalid estimate values.');
        }

        $this->totalTokens = $inputTokens + $outputTokens;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'difficulty' => $this->difficulty->value,
            'difficulty_score' => $this->difficultyScore,
            'tokens' => [
                'input' => $this->inputTokens,
                'output' => $this->outputTokens,
                'total' => $this->totalTokens,
            ],
            'time_seconds' => $this->timeSeconds,
            'lessons' => $this->lessons,
            'blocks' => $this->blocks,
            'source' => $this->source->toArray(),
            'notes' => $this->notes,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            // Прогноз стоимости основного прохода генерации (не стоимость
            // уже выполненной оценки — она пишется в llm_usages).
            'cost' => $this->cost?->toArray(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $tokens = $data['tokens'] ?? null;

        if (! is_array($tokens)) {
            throw new InvalidArgumentException('Estimate tokens must be an object.');
        }

        try {
            $difficulty = CourseImportDifficulty::from((string) ($data['difficulty'] ?? ''));
            $createdAt = new DateTimeImmutable((string) ($data['created_at'] ?? ''));
        } catch (Throwable $e) {
            throw new InvalidArgumentException('Invalid estimate difficulty or date.', 0, $e);
        }

        $source = $data['source'] ?? null;

        if (! is_array($source)) {
            throw new InvalidArgumentException('Estimate source stats must be an object.');
        }

        $cost = $data['cost'] ?? null;

        return new self(
            difficulty: $difficulty,
            difficultyScore: self::int($data, 'difficulty_score'),
            inputTokens: self::int($tokens, 'input'),
            outputTokens: self::int($tokens, 'output'),
            timeSeconds: self::int($data, 'time_seconds'),
            lessons: self::int($data, 'lessons'),
            blocks: self::int($data, 'blocks'),
            source: CourseImportSourceStats::fromArray($source),
            notes: (string) ($data['notes'] ?? ''),
            createdAt: $createdAt,
            cost: is_array($cost) ? LlmCost::fromArray($cost) : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function int(array $data, string $key): int
    {
        if (! is_int($data[$key] ?? null)) {
            throw new InvalidArgumentException("Estimate field [{$key}] must be an integer.");
        }

        return $data[$key];
    }
}
