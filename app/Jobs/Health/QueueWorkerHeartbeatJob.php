<?php

declare(strict_types=1);

namespace App\Jobs\Health;

use App\Infrastructure\Health\HealthHeartbeatWriter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Доказательство, что queue-worker реально разбирает очередь.
 *
 * Job раз в минуту ставит scheduler. Если воркер мёртв или очередь стоит,
 * файл queue-worker.heartbeat не обновляется, и health-проверка это увидит.
 */
final class QueueWorkerHeartbeatJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 120;

    public function uniqueId(): string
    {
        return 'health:queue-worker-heartbeat';
    }

    public function handle(HealthHeartbeatWriter $writer): void
    {
        $writer->write('queue-worker', 'ok', [
            'queue_connection' => config('queue.default'),
            'queue' => config('queue.connections.'.config('queue.default').'.queue', 'default'),
        ]);
    }
}
