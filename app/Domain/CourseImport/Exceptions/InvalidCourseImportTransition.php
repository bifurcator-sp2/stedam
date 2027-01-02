<?php

declare(strict_types=1);

namespace App\Domain\CourseImport\Exceptions;

use RuntimeException;

final class InvalidCourseImportTransition extends RuntimeException {}
