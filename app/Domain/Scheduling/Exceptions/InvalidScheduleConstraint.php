<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Exceptions;

use InvalidArgumentException;

/**
 * Некорректный JSON правил расписания/фильтра плана (docs/scheduler.md §2.4).
 */
final class InvalidScheduleConstraint extends InvalidArgumentException {}
