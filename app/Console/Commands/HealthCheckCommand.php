<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Health\HealthChecker;
use Illuminate\Console\Command;
use Throwable;

final class HealthCheckCommand extends Command
{
    protected $signature = 'health:check
                            {--force : Прогнать все проверки, игнорируя interval}
                            {--json : Вывести результат в JSON}';

    protected $description = 'Прогоняет health-проверки и пишет историю в health_checks';

    public function handle(HealthChecker $checker): int
    {
        if (! config('health.enabled', true)) {
            $this->warn('Health checks отключены (HEALTH_ENABLED=false).');

            return self::SUCCESS;
        }

        // Файловая блокировка, а не Cache::lock: health:check должен работать
        // и во время недоступности Redis, иначе мы не сможем записать, что
        // Redis недоступен. Один scheduler в проде — этого достаточно.
        $lockPath = storage_path('framework/health/check.lock');
        $lockDirectory = dirname($lockPath);

        if (! is_dir($lockDirectory) && ! @mkdir($lockDirectory, 0775, true) && ! is_dir($lockDirectory)) {
            $this->warn("Не удалось создать каталог для lock: {$lockDirectory}");
        }

        $lockHandle = @fopen($lockPath, 'c');

        if ($lockHandle !== false && ! flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            $this->warn('Предыдущий health:check ещё выполняется — пропуск.');

            return self::SUCCESS;
        }

        try {
            $results = $checker->run((bool) $this->option('force'));
        } catch (Throwable $e) {
            $this->error("health:check упал: {$e->getMessage()}");

            return self::FAILURE;
        } finally {
            if ($lockHandle !== false) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($results, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($results === []) {
            $this->info('Нет проверок, которым пора выполняться.');

            return self::SUCCESS;
        }

        $this->table(
            ['check', 'component', 'status', 'change', 'ms', 'message'],
            array_map(static fn (array $row): array => [
                $row['key'],
                $row['component'],
                $row['status'],
                $row['is_change'] ? 'yes' : '',
                $row['duration_ms'],
                $row['message'],
            ], $results),
        );

        return self::SUCCESS;
    }
}
