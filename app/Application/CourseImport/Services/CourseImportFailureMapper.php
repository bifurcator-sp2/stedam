<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Services;

use App\Application\AI\Exceptions\LlmConfigurationException;
use App\Application\AI\Exceptions\LlmRequestException;
use App\Application\AI\Exceptions\LlmTimeoutException;
use App\Domain\CourseImport\Exceptions\CourseImportExpired;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use App\Domain\CourseImport\ValueObjects\CourseImportError;
use Throwable;

/**
 * Превращает исключение пайплайна в безопасные code/message для API.
 * Технические подробности (stderr, body LLM, пути) в манифест не попадают.
 */
final class CourseImportFailureMapper
{
    public function map(Throwable $exception): CourseImportError
    {
        if ($exception instanceof CourseImportFailure) {
            return new CourseImportError($exception->errorCode, $exception->userMessage);
        }

        if ($exception instanceof CourseImportExpired) {
            return new CourseImportError(
                'import_expired',
                'Срок хранения импорта истёк. Загрузите файл заново.',
            );
        }

        if ($exception instanceof LlmConfigurationException) {
            return new CourseImportError(
                'llm_not_configured',
                'LLM для импорта курсов не настроена. Сообщите администратору.',
            );
        }

        if ($exception instanceof LlmTimeoutException) {
            return new CourseImportError(
                'llm_timeout',
                'LLM не ответила вовремя. Попробуйте ещё раз позже.',
            );
        }

        if ($exception instanceof LlmRequestException) {
            return new CourseImportError(
                'llm_request_failed',
                'Ошибка запроса к LLM. Попробуйте ещё раз позже.',
            );
        }

        return new CourseImportError(
            'internal_error',
            'Не удалось обработать файл. Попробуйте ещё раз.',
        );
    }
}
