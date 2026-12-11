<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Infrastructure\Health\HealthHeartbeatWriter;
use Illuminate\Console\Command;
use Throwable;

final class HealthHeartbeatCommand extends Command
{
    protected $signature = 'health:heartbeat
                            {name : Имя heartbeat (scheduler, cron.learn_make_grades, ...)}
                            {--status=ok : ok|failed|stopped|starting}
                            {--message= : Краткое описание}';

    protected $description = 'Записывает файловый heartbeat для health-проверки';

    public function handle(HealthHeartbeatWriter $writer): int
    {
        try {
            $writer->write(
                (string) $this->argument('name'),
                (string) $this->option('status'),
                ['message' => (string) $this->option('message')],
            );
        } catch (Throwable $e) {
            $this->error("Не удалось записать heartbeat: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info('Heartbeat записан: '.$this->argument('name'));

        return self::SUCCESS;
    }
}
