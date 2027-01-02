<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Actions;

use App\Application\CourseImport\DTO\CourseImportEstimateRequest;
use App\Application\CourseImport\Ports\CourseImportDocumentPreparerInterface;
use App\Application\CourseImport\Ports\CourseImportLlmClientInterface;
use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Application\CourseImport\Ports\CourseImportStorageInterface;
use App\Application\CourseImport\Services\CourseImportChunker;
use App\Application\CourseImport\Services\CourseImportEstimateCalculator;
use App\Application\CourseImport\Services\CourseImportLimits;
use App\Application\CourseImport\Services\CourseImportSourceAnalyzer;
use App\Application\Shared\Clock;
use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Enums\CourseImportStage;
use App\Domain\CourseImport\Enums\CourseImportStatus;
use App\Domain\CourseImport\Exceptions\CourseImportCanceled;
use App\Domain\CourseImport\Exceptions\CourseImportExpired;
use App\Domain\CourseImport\Exceptions\CourseImportNotFound;
use App\Domain\CourseImport\ValueObjects\CourseImportProgress;

/**
 * Этап оценки: подготовка документа (если ещё не готова), разбиение на
 * чанки, дешёвый запрос к LLM со статистикой и вырезками, нормализация
 * ответа в CourseImportEstimate.
 */
final readonly class EstimateCourseImportAction
{
    public function __construct(
        private CourseImportRepositoryInterface $imports,
        private CourseImportStorageInterface $storage,
        private CourseImportDocumentPreparerInterface $preparer,
        private CourseImportChunker $chunker,
        private CourseImportSourceAnalyzer $analyzer,
        private CourseImportEstimateCalculator $calculator,
        private CourseImportLlmClientInterface $llm,
        private CourseImportLimits $limits,
        private Clock $clock,
    ) {}

    public function execute(int $userId, string $importId): void
    {
        $import = $this->imports->find($userId, $importId);

        if ($import === null) {
            throw new CourseImportNotFound('Course import not found.');
        }

        if ($import->status() !== CourseImportStatus::Estimating) {
            return;
        }

        $now = $this->clock->now();

        if ($import->isExpired($now)) {
            throw new CourseImportExpired('Import has expired.');
        }

        $this->setProgress($userId, $importId, new CourseImportProgress(CourseImportStage::Preparing));

        $workDir = $this->storage->workDirectory($userId, $importId);
        $document = $this->preparer->load($workDir);

        if ($document === null) {
            $this->storage->resetWork($userId, $importId);
            $document = $this->preparer->prepare(
                $this->storage->sourcePath($userId, $importId, $import->sourceFilename),
                $import->extension,
                $workDir,
            );
            $this->preparer->save($workDir, $document);
        }

        $this->ensureEstimating($userId, $importId);

        $chunks = $this->chunker->chunk($document);
        $this->limits->assertCanProcess($document, $chunks);
        $stats = $this->analyzer->stats($document, $chunks);

        $this->imports->update(
            $userId,
            $importId,
            function (CourseImport $current) use ($stats, $document): CourseImport {
                $this->ensureCurrentIsEstimating($current);

                $current->setProgress(new CourseImportProgress(CourseImportStage::Estimating), $this->clock->now());
                $current->mergeDiagnostics([
                    'pipeline_version' => (int) config('course_import.pipeline_version', 1),
                    'source_stats' => $stats->toArray(),
                    'prepared_at' => $this->clock->now()->format(DATE_ATOM),
                    'pdf_parts' => array_map(
                        static fn ($part): array => $part->toArray(),
                        $document->pdfParts,
                    ),
                ], $this->clock->now());

                return $current;
            },
        );

        $proposal = $this->llm->estimate(new CourseImportEstimateRequest(
            importId: $importId,
            userId: $userId,
            originalName: $import->originalName,
            format: $import->extension,
            stats: $stats,
            snippets: $this->analyzer->snippets($document),
        ));

        $target = $this->llm->generationTarget();

        $estimate = $this->calculator->calculate(
            document: $document,
            chunks: $chunks,
            stats: $stats,
            proposal: $proposal,
            now: $this->clock->now(),
            provider: $target['provider'],
            model: $target['model'],
        );

        $this->imports->update(
            $userId,
            $importId,
            function (CourseImport $current) use ($estimate): CourseImport {
                if ($current->status() !== CourseImportStatus::Estimating) {
                    throw new CourseImportCanceled('Course import is no longer estimating.');
                }

                $current->setEstimate($estimate, $this->clock->now());

                return $current;
            },
        );
    }

    private function ensureEstimating(int $userId, string $importId): void
    {
        $current = $this->imports->find($userId, $importId);

        if ($current === null) {
            throw new CourseImportNotFound('Course import not found.');
        }

        $this->ensureCurrentIsEstimating($current);
    }

    private function ensureCurrentIsEstimating(CourseImport $import): void
    {
        if ($import->status() !== CourseImportStatus::Estimating) {
            throw new CourseImportCanceled('Course import is no longer estimating.');
        }

        if ($import->isExpired($this->clock->now())) {
            throw new CourseImportExpired('Import has expired.');
        }
    }

    private function setProgress(int $userId, string $importId, CourseImportProgress $progress): void
    {
        $this->imports->update(
            $userId,
            $importId,
            function (CourseImport $current) use ($progress): CourseImport {
                if ($current->status() !== CourseImportStatus::Estimating) {
                    throw new CourseImportCanceled('Course import is no longer estimating.');
                }

                $current->setProgress($progress, $this->clock->now());

                return $current;
            },
        );
    }
}
