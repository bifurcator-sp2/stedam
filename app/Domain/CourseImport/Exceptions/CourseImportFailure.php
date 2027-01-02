<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Ожидаемая ошибка пайплайна: код для API и безопасное сообщение
 * пользователю. Технические детали остаются в логе.
 */
final class CourseImportFailure extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly string $userMessage,
        ?Throwable $previous = null,
    ) {
        parent::__construct($userMessage, 0, $previous);
    }
}
