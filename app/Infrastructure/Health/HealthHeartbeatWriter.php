<?php

declare(strict_types=1);

namespace App\Infrastructure\Health;

/**
 * Единая точка записи файловых heartbeat'ов (scheduler, queue-worker,
 * pre-grader, кроны).
 */
final readonly class HealthHeartbeatWriter
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function write(string $name, string $status = 'ok', array $context = []): void
    {
        if (! preg_match('/^[a-z0-9_.-]+$/i', $name)) {
            throw new \InvalidArgumentException("Некорректное имя heartbeat: {$name}");
        }

        (new HeartbeatFile(HealthPaths::heartbeat($name)))->write($context + [
            'status' => $status,
        ]);
    }
}
