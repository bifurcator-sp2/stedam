<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\Exceptions;

use RuntimeException;

/** Служебное прерывание: импорт отменён или удалён, пока задача работала. */
final class CourseImportCanceled extends RuntimeException {}
