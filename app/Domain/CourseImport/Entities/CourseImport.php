<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\Entities;

use App\Domain\CourseImport\Enums\CourseImportStage;
use App\Domain\CourseImport\Enums\CourseImportStatus;
use App\Domain\CourseImport\Exceptions\CourseImportExpired;
use App\Domain\CourseImport\Exceptions\InvalidCourseImportTransition;
use App\Domain\CourseImport\ValueObjects\CourseImportError;
use App\Domain\CourseImport\ValueObjects\CourseImportEstimate;
use App\Domain\CourseImport\ValueObjects\CourseImportProgress;
use App\Domain\CourseImport\ValueObjects\CourseImportResult;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Импорт курса. Агрегат хранится как manifest.json в папке импорта; в БД
 * не пишется. Все переходы статуса проверяются здесь, поэтому HTTP-слой
 * и очереди не могут разойтись в правилах.
 */
final class CourseImport
{
    public const SCHEMA_VERSION = 1;

    private CourseImportStatus $status;

    private DateTimeImmutable $updatedAt;

    private ?DateTimeImmutable $approvedAt = null;

    private ?DateTimeImmutable $startedAt = null;

    private ?DateTimeImmutable $finishedAt = null;

    private ?CourseImportEstimate $estimate = null;

    private ?CourseImportProgress $progress = null;

    private ?CourseImportResult $result = null;

    private ?CourseImportError $error = null;

    /**
     * Дополнительные указания пользователя к обработке этого импорта,
     * задаются при согласовании оценки. Не являются частью course.json;
     * передаются в промпты harness и генерации.
     */
    private ?string $instructions = null;

    /**
     * Очищенные указания, которые реально передаются в модель. Заполняются
     * при processing после семантической фильтрации (если она запускалась);
     * исходные instructions остаются доступны отдельно.
     */
    private ?string $effectiveInstructions = null;

    /** @var array<string, mixed> */
    private array $diagnostics = [];

    private function __construct(
        public readonly string $id,
        public readonly int $userId,
        public readonly string $originalName,
        public readonly string $sourceFilename,
        public readonly string $extension,
        public readonly string $mime,
        public readonly int $sizeBytes,
        public readonly string $sha256,
        public readonly DateTimeImmutable $createdAt,
        public readonly DateTimeImmutable $expiresAt,
        CourseImportStatus $status,
        DateTimeImmutable $updatedAt,
    ) {
        $this->status = $status;
        $this->updatedAt = $updatedAt;
    }

    public static function create(
        string $id,
        int $userId,
        string $originalName,
        string $sourceFilename,
        string $extension,
        string $mime,
        int $sizeBytes,
        string $sha256,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt,
    ): self {
        return new self(
            id: $id,
            userId: $userId,
            originalName: $originalName,
            sourceFilename: $sourceFilename,
            extension: $extension,
            mime: $mime,
            sizeBytes: $sizeBytes,
            sha256: $sha256,
            createdAt: $createdAt,
            expiresAt: $expiresAt,
            status: CourseImportStatus::Uploaded,
            updatedAt: $createdAt,
        );
    }

    public function status(): CourseImportStatus
    {
        return $this->status;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function approvedAt(): ?DateTimeImmutable
    {
        return $this->approvedAt;
    }

    public function startedAt(): ?DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function finishedAt(): ?DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function estimate(): ?CourseImportEstimate
    {
        return $this->estimate;
    }

    public function progress(): ?CourseImportProgress
    {
        return $this->progress;
    }

    public function result(): ?CourseImportResult
    {
        return $this->result;
    }

    public function error(): ?CourseImportError
    {
        return $this->error;
    }

    /**
     * @return array<string, mixed>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    public function isExpired(?DateTimeImmutable $now = null): bool
    {
        return ($now ?? new DateTimeImmutable) >= $this->expiresAt;
    }

    public function assertNotExpired(?DateTimeImmutable $now = null): void
    {
        if ($this->isExpired($now)) {
            throw new CourseImportExpired('Import has expired.');
        }
    }

    public function markEstimating(?DateTimeImmutable $at = null): void
    {
        $this->transition(CourseImportStatus::Estimating, $at);
    }

    public function setEstimate(CourseImportEstimate $estimate, ?DateTimeImmutable $at = null): void
    {
        if ($this->status !== CourseImportStatus::Estimating) {
            throw $this->invalidTransition(CourseImportStatus::EstimateReady);
        }

        $this->estimate = $estimate;
        $this->transition(CourseImportStatus::EstimateReady, $at);
    }

    public function instructions(): ?string
    {
        return $this->instructions;
    }

    public function effectiveInstructions(): ?string
    {
        return $this->effectiveInstructions;
    }

    public function approve(?DateTimeImmutable $at = null, ?string $instructions = null): void
    {
        $at ??= new DateTimeImmutable;

        if ($this->status !== CourseImportStatus::EstimateReady) {
            throw $this->invalidTransition(CourseImportStatus::Processing);
        }

        $this->assertNotExpired($at);

        $instructions = $instructions !== null ? trim($instructions) : null;
        $this->instructions = $instructions === '' ? null : $instructions;
        $this->effectiveInstructions = null;

        $this->approvedAt = $at;
        $this->startedAt = $at;
        $this->status = CourseImportStatus::Processing;
        $this->updatedAt = $at;
        $this->error = null;
        $this->progress = new CourseImportProgress(
            CourseImportStage::Preparing,
        );
    }

    public function setEffectiveInstructions(?string $instructions, ?DateTimeImmutable $at = null): void
    {
        $instructions = $instructions !== null ? trim($instructions) : null;
        $this->effectiveInstructions = $instructions === '' ? null : $instructions;
        $this->updatedAt = $at ?? new DateTimeImmutable;
    }

    public function setProgress(CourseImportProgress $progress, ?DateTimeImmutable $at = null): void
    {
        if (! in_array($this->status, [CourseImportStatus::Estimating, CourseImportStatus::Processing], true)) {
            throw $this->invalidTransition($this->status);
        }

        $this->progress = $progress;
        $this->updatedAt = $at ?? new DateTimeImmutable;
    }

    public function mergeDiagnostics(array $diagnostics, ?DateTimeImmutable $at = null): void
    {
        $this->diagnostics = array_replace($this->diagnostics, $diagnostics);
        $this->updatedAt = $at ?? new DateTimeImmutable;
    }

    public function markReady(CourseImportResult $result, ?DateTimeImmutable $at = null): void
    {
        if ($this->status !== CourseImportStatus::Processing) {
            throw $this->invalidTransition(CourseImportStatus::Ready);
        }

        $at ??= new DateTimeImmutable;

        $this->status = CourseImportStatus::Ready;
        $this->result = $result;
        $this->error = null;
        $this->progress = null;
        $this->finishedAt = $at;
        $this->updatedAt = $at;
    }

    public function markFailed(CourseImportError $error, ?DateTimeImmutable $at = null): void
    {
        if (! in_array($this->status, [CourseImportStatus::Estimating, CourseImportStatus::Processing], true)) {
            throw $this->invalidTransition(CourseImportStatus::Failed);
        }

        $at ??= new DateTimeImmutable;

        $this->status = CourseImportStatus::Failed;
        $this->error = $error;
        $this->progress = null;
        $this->finishedAt = $at;
        $this->updatedAt = $at;
    }

    public function cancel(?DateTimeImmutable $at = null): void
    {
        if ($this->status === CourseImportStatus::Canceled) {
            return;
        }

        if (! $this->status->canCancel()) {
            throw $this->invalidTransition(CourseImportStatus::Canceled);
        }

        $at ??= new DateTimeImmutable;

        $this->status = CourseImportStatus::Canceled;
        $this->finishedAt = $at;
        $this->progress = null;
        $this->updatedAt = $at;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'id' => $this->id,
            'user_id' => $this->userId,
            'status' => $this->status->value,
            'original_name' => $this->originalName,
            'source_filename' => $this->sourceFilename,
            'extension' => $this->extension,
            'mime' => $this->mime,
            'size_bytes' => $this->sizeBytes,
            'sha256' => $this->sha256,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'updated_at' => $this->updatedAt->format(DATE_ATOM),
            'expires_at' => $this->expiresAt->format(DATE_ATOM),
            'instructions' => $this->instructions,
            'effective_instructions' => $this->effectiveInstructions,
            'approved_at' => $this->approvedAt?->format(DATE_ATOM),
            'started_at' => $this->startedAt?->format(DATE_ATOM),
            'finished_at' => $this->finishedAt?->format(DATE_ATOM),
            'estimate' => $this->estimate?->toArray(),
            'progress' => $this->progress?->toArray(),
            'result' => $this->result?->toArray(),
            'error' => $this->error?->toArray(),
            'diagnostics' => $this->diagnostics,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $version = (int) ($data['schema_version'] ?? 0);

        if ($version !== self::SCHEMA_VERSION) {
            throw new InvalidArgumentException("Unsupported course import schema version: {$version}.");
        }

        try {
            $status = CourseImportStatus::from((string) ($data['status'] ?? ''));
            $createdAt = new DateTimeImmutable((string) ($data['created_at'] ?? ''));
            $updatedAt = new DateTimeImmutable((string) ($data['updated_at'] ?? ''));
            $expiresAt = new DateTimeImmutable((string) ($data['expires_at'] ?? ''));
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Invalid course import manifest.', 0, $e);
        }

        $import = new self(
            id: (string) ($data['id'] ?? ''),
            userId: (int) ($data['user_id'] ?? 0),
            originalName: (string) ($data['original_name'] ?? ''),
            sourceFilename: (string) ($data['source_filename'] ?? ''),
            extension: (string) ($data['extension'] ?? ''),
            mime: (string) ($data['mime'] ?? ''),
            sizeBytes: (int) ($data['size_bytes'] ?? 0),
            sha256: (string) ($data['sha256'] ?? ''),
            createdAt: $createdAt,
            expiresAt: $expiresAt,
            status: $status,
            updatedAt: $updatedAt,
        );

        $instructions = $data['instructions'] ?? null;
        $import->instructions = is_string($instructions) && trim($instructions) !== ''
            ? trim($instructions)
            : null;

        $effectiveInstructions = $data['effective_instructions'] ?? null;
        $import->effectiveInstructions = is_string($effectiveInstructions) && trim($effectiveInstructions) !== ''
            ? trim($effectiveInstructions)
            : null;

        $import->approvedAt = self::dateOrNull($data['approved_at'] ?? null);
        $import->startedAt = self::dateOrNull($data['started_at'] ?? null);
        $import->finishedAt = self::dateOrNull($data['finished_at'] ?? null);

        if (is_array($data['estimate'] ?? null)) {
            $import->estimate = CourseImportEstimate::fromArray($data['estimate']);
        }

        if (is_array($data['progress'] ?? null)) {
            $import->progress = CourseImportProgress::fromArray($data['progress']);
        }

        if (is_array($data['result'] ?? null)) {
            $import->result = CourseImportResult::fromArray($data['result']);
        }

        if (is_array($data['error'] ?? null)) {
            $import->error = CourseImportError::fromArray($data['error']);
        }

        if (is_array($data['diagnostics'] ?? null)) {
            $import->diagnostics = $data['diagnostics'];
        }

        if ($import->id === '' || $import->userId < 1) {
            throw new InvalidArgumentException('Invalid course import manifest identity.');
        }

        return $import;
    }

    private static function dateOrNull(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return new DateTimeImmutable($value);
    }

    private function assertStatus(CourseImportStatus $expected): void
    {
        if ($this->status !== $expected) {
            throw $this->invalidTransition($expected);
        }
    }

    private function transition(CourseImportStatus $to, ?DateTimeImmutable $at = null): void
    {
        $allowed = match ($this->status) {
            CourseImportStatus::Uploaded => [CourseImportStatus::Estimating],
            CourseImportStatus::Estimating => [CourseImportStatus::EstimateReady],
            default => [],
        };

        if (! in_array($to, $allowed, true)) {
            throw $this->invalidTransition($to);
        }

        $this->status = $to;
        $this->updatedAt = $at ?? new DateTimeImmutable;
    }

    private function invalidTransition(CourseImportStatus $to): InvalidCourseImportTransition
    {
        return new InvalidCourseImportTransition(
            "Cannot transition course import from [{$this->status->value}] to [{$to->value}].",
        );
    }
}
