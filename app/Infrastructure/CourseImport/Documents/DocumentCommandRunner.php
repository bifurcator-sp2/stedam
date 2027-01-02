<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Запуск внешних конвертеров (poppler, LibreOffice, antiword) без shell.
 * Нет бинарника — понятная ошибка tool_missing; ошибка конвертера — общий
 * код операции, детали (stderr) уходят в лог, не в API.
 */
final class DocumentCommandRunner
{
    public function __construct(private readonly ExecutableFinder $finder) {}

    public function find(string $binary): ?string
    {
        return $this->finder->find($binary);
    }

    /**
     * @param  list<string>  $command
     */
    public function run(array $command, string $errorCode, string $userMessage): string
    {
        $process = new Process($command);
        $process->setTimeout((float) config('course_import.binaries.timeout_seconds', 180));

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            Log::warning('Course import external command timed out', [
                'command' => $command[0] ?? null,
                'timeout' => $e->getMessage(),
            ]);

            throw new CourseImportFailure($errorCode, $userMessage, $e);
        } catch (Throwable $e) {
            Log::warning('Course import external command failed to start', [
                'command' => $command[0] ?? null,
                'error' => $e->getMessage(),
            ]);

            throw new CourseImportFailure($errorCode, $userMessage, $e);
        }

        if (! $process->isSuccessful()) {
            Log::warning('Course import external command failed', [
                'command' => $command[0] ?? null,
                'exit_code' => $process->getExitCode(),
                'stderr' => substr($process->getErrorOutput(), 0, 2000),
            ]);

            throw new CourseImportFailure($errorCode, $userMessage);
        }

        return $process->getOutput();
    }
}
