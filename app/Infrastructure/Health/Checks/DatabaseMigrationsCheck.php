<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Illuminate\Database\Migrations\Migrator;
use Throwable;

final readonly class DatabaseMigrationsCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        try {
            /** @var Migrator $migrator */
            $migrator = app('migrator');

            $files = $migrator->getMigrationFiles([database_path('migrations')]);
            $ran = $migrator->getRepository()->getRan();

            $pending = array_values(array_diff(array_keys($files), $ran));
        } catch (Throwable $e) {
            return HealthCheckResult::critical(
                "Не удалось прочитать статус миграций: {$e->getMessage()}",
                ['exception' => $e::class],
            );
        }

        if ($pending === []) {
            return HealthCheckResult::ok('Pending-миграций нет', ['pending' => 0]);
        }

        return HealthCheckResult::warning(
            sprintf('Есть неприменённые миграции: %d', count($pending)),
            [
                'pending' => count($pending),
                'migrations' => array_slice($pending, 0, 10),
            ],
        );
    }
}
