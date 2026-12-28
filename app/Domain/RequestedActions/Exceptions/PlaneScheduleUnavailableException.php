<?php

declare(strict_types=1);

namespace App\Domain\RequestedActions\Exceptions;

/**
 * План расписания, на который была создана заявка, к моменту выполнения
 * стал недоступен (удалён/сменил тип/объект). Повторять handle() бессмысленно
 * → *→error, error_code PlaneScheduleUnavailable.
 */
final class PlaneScheduleUnavailableException extends RequestedActionFatalException
{
    public static function withId(int $planId, string $reason = ''): self
    {
        $message = "Plane schedule {$planId} is not available";

        if ($reason !== '') {
            $message .= ": {$reason}";
        }

        return new self($message);
    }
}
