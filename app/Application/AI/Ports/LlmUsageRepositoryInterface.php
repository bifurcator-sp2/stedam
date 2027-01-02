<?php

declare(strict_types=1);

namespace App\Application\AI\Ports;

use App\Application\AI\DTO\LlmUsageRecord;

interface LlmUsageRepositoryInterface
{
    public function record(LlmUsageRecord $record): void;
}
