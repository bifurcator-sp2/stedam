<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Services;

use App\Application\AI\Services\LlmCostCalculator;
use App\Application\CourseImport\DTO\CourseImportChunk;
use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Domain\CourseImport\Enums\CourseImportDifficulty;
use App\Domain\CourseImport\ValueObjects\CourseImportEstimate;
use App\Domain\CourseImport\ValueObjects\CourseImportSourceStats;
use DateTimeImmutable;

/**
 * Сводит ответ LLM-оценщика с детерминированным расчётом токенов:
 * вход считается по реальным чанкам и картинкам, выход/время — из ответа
 * LLM с ограничениями. Формулы описаны в docs/courses-extarctor.md.
 */
final readonly class CourseImportEstimateCalculator
{
    public function __construct(
        private CourseImportChunkImagePlanner $imagePlanner,
        private LlmCostCalculator $costCalculator,
    ) {}

    /**
     * @param  list<CourseImportChunk>  $chunks
     * @param  array<string, mixed>  $proposal
     */
    public function calculate(
        CourseImportPreparedDocument $document,
        array $chunks,
        CourseImportSourceStats $stats,
        array $proposal,
        DateTimeImmutable $now,
        string $provider,
        string $model,
    ): CourseImportEstimate {
        $charsPerToken = max(1, (int) config('course_import.llm.chars_per_token', 3));
        $imageTokens = max(0, (int) config('course_import.llm.image_tokens', 800));
        $overhead = max(0, (int) config('course_import.llm.prompt_overhead_tokens', 500));

        $inputTokens = 0;
        $visionImages = 0;

        foreach ($chunks as $chunk) {
            $plan = $this->imagePlanner->plan($document, $chunk);
            $imagesInCall = count($plan['embeddedImageIds']) + count($plan['pageNumbers']);
            $visionImages += $imagesInCall;

            $inputTokens += (int) ceil(mb_strlen($chunk->html) / $charsPerToken);
            $inputTokens += $imagesInCall * $imageTokens;
            $inputTokens += $overhead;
        }

        $outputTokens = $this->positiveInt($proposal['output_tokens_estimate'] ?? null);

        if ($outputTokens === null) {
            $outputTokens = max(256, (int) ceil($inputTokens * 0.6));
        }

        $maxOutput = max(256, (int) config('course_import.llm.max_estimate_output_tokens', 500000));
        $outputTokens = max(128, min($maxOutput, $outputTokens));

        $score = $this->positiveInt($proposal['difficulty_score'] ?? null);
        $difficultyValue = is_string($proposal['difficulty'] ?? null)
            ? strtolower(trim($proposal['difficulty']))
            : null;
        $difficulty = null;

        if ($difficultyValue !== null) {
            $difficulty = CourseImportDifficulty::tryFrom($difficultyValue);
        }

        if ($score === null) {
            $score = $difficulty?->defaultScore() ?? 3;
        }

        $score = max(1, min(5, $score));
        $difficulty ??= CourseImportDifficulty::fromScore($score);

        $maxLessons = max(1, (int) config('course_import.limits.max_lessons', 100));
        $lessons = $this->positiveInt($proposal['lessons_estimate'] ?? null);

        if ($lessons === null) {
            $lessons = max(1, count($chunks));
        }

        $lessons = max(1, min($maxLessons, $lessons));

        $maxBlocks = max(1, (int) config('course_import.limits.max_total_blocks', 1000));
        $blocks = $this->positiveInt($proposal['blocks_estimate'] ?? null) ?? max(1, $lessons * 3);
        $blocks = max(1, min($maxBlocks, $blocks));

        $minutes = $this->positiveFloat($proposal['minutes_estimate'] ?? null);

        if ($minutes !== null) {
            $timeSeconds = (int) round($minutes * 60);
        } else {
            $timeSeconds = count($chunks) * max(1, (int) config('course_import.llm.fallback_seconds_per_chunk', 30));
            $timeSeconds += $visionImages * max(0, (int) config('course_import.llm.fallback_seconds_per_image', 5));
            $timeSeconds = max(30, $timeSeconds);
        }

        $timeSeconds = max(30, min(21600, $timeSeconds));

        $notes = is_string($proposal['notes'] ?? null)
            ? trim(mb_substr($proposal['notes'], 0, 1000))
            : '';

        $cost = $this->costCalculator->calculate($provider, $model, $inputTokens, $outputTokens);

        return new CourseImportEstimate(
            difficulty: $difficulty,
            difficultyScore: $score,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            timeSeconds: $timeSeconds,
            lessons: $lessons,
            blocks: $blocks,
            source: $stats,
            notes: $notes,
            createdAt: $now,
            cost: $cost,
        );
    }

    private function positiveInt(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        if (is_float($value) && $value > 0) {
            return (int) round($value);
        }

        return null;
    }

    private function positiveFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return $value > 0 ? (float) $value : null;
        }

        if (is_string($value) && is_numeric($value) && (float) $value > 0) {
            return (float) $value;
        }

        return null;
    }
}
