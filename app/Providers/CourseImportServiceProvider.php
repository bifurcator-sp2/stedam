<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\CourseImport\Ports\CourseImportDocumentPreparerInterface;
use App\Application\CourseImport\Ports\CourseImportHtmlSanitizerInterface;
use App\Application\CourseImport\Ports\CourseImportInstructionFilterInterface;
use App\Application\CourseImport\Ports\CourseImportLlmClientInterface;
use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Application\CourseImport\Ports\CourseImportStorageInterface;
use App\Application\CourseImportHarness\Ports\CourseImportHarnessInterface;
use App\Application\CourseImportHarness\Ports\PageVisualAnalyzerInterface;
use App\Infrastructure\CourseImport\Documents\LocalCourseImportDocumentPreparer;
use App\Infrastructure\CourseImport\Html\DomCourseImportHtmlSanitizer;
use App\Infrastructure\CourseImport\Llm\LlmCourseImportClient;
use App\Infrastructure\CourseImport\Llm\LlmCourseImportInstructionFilter;
use App\Infrastructure\CourseImport\Storage\CourseImportStoragePaths;
use App\Infrastructure\CourseImport\Storage\FileCourseImportRepository;
use App\Infrastructure\CourseImport\Storage\FileCourseImportStorage;
use App\Infrastructure\CourseImportHarness\Llm\LlmPageVisualAnalyzer;
use App\Infrastructure\CourseImportHarness\PageVisualHarness;
use Illuminate\Support\ServiceProvider;

/**
 * Импорт учебных курсов: адаптеры файлового хранилища, извлечения
 * документов и LLM. Курсы/уроки в БД не пишутся — только файлы.
 */
final class CourseImportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CourseImportStoragePaths::class, function (): CourseImportStoragePaths {
            return new CourseImportStoragePaths(
                disk: (string) config('course_import.disk', 'local'),
                root: (string) config('course_import.root', 'courses_import'),
            );
        });

        $this->app->bind(CourseImportRepositoryInterface::class, FileCourseImportRepository::class);
        $this->app->bind(CourseImportStorageInterface::class, FileCourseImportStorage::class);
        $this->app->bind(CourseImportDocumentPreparerInterface::class, LocalCourseImportDocumentPreparer::class);
        $this->app->bind(CourseImportHtmlSanitizerInterface::class, DomCourseImportHtmlSanitizer::class);
        $this->app->bind(CourseImportLlmClientInterface::class, LlmCourseImportClient::class);
        $this->app->bind(CourseImportInstructionFilterInterface::class, LlmCourseImportInstructionFilter::class);

        // Отдельный механизм визуального разбора страниц course_import_harness.
        $this->app->bind(PageVisualAnalyzerInterface::class, LlmPageVisualAnalyzer::class);
        $this->app->bind(CourseImportHarnessInterface::class, PageVisualHarness::class);
    }
}
