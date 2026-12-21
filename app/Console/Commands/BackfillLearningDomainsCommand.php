<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\LearningDomains\Actions\EnsurePersonalDomainAction;
use App\Application\LearningDomains\Actions\EnsureTeacherGroupDomainAction;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Models\User;
use Illuminate\Console\Command;
use Throwable;

/**
 * Бэкфилл доменов обучения для уже существующих пользователей
 * (docs/scheduler.md §2.7, S1).
 *
 * Идемпотентен: можно запускать повторно. Домен personal получает каждый
 * пользователь, group.teacher — каждый пользователь с ролью teacher.
 * Правила по умолчанию создаются вместе с доменом в learn_domains.rules.
 */
final class BackfillLearningDomainsCommand extends Command
{
    protected $signature = 'learn-domains:backfill
                            {--chunk=200 : Размер чанка пользователей}';

    protected $description = 'Создаёт personal/group.teacher домены с правилами расписания по умолчанию для существующих пользователей';

    public function handle(
        EnsurePersonalDomainAction $personal,
        EnsureTeacherGroupDomainAction $teacher,
    ): int {
        $chunk = max(1, min((int) $this->option('chunk'), 1000));

        $total = User::query()->count();
        $personalProcessed = 0;
        $teacherProcessed = 0;
        $errors = 0;

        if ($total === 0) {
            $this->info('Пользователей нет — бэкфилл не требуется.');

            return self::SUCCESS;
        }

        $this->info("Пользователей к обработке: {$total}");

        User::query()
            ->orderBy('id')
            ->chunkById($chunk, function ($users) use (
                $personal,
                $teacher,
                &$personalProcessed,
                &$teacherProcessed,
                &$errors,
            ): void {
                foreach ($users as $user) {
                    $userId = new UserId((int) $user->getKey());

                    try {
                        $personal->execute($userId);
                        $personalProcessed++;

                        if ($user->hasRole('teacher')) {
                            $teacher->execute($userId);
                            $teacherProcessed++;
                        }
                    } catch (Throwable $e) {
                        $errors++;
                        $this->warn("  user #{$userId->value}: {$e->getMessage()}");
                    }
                }
            });

        $this->info(sprintf(
            'Готово: personal обработано — %d, teacher-доменов обработано — %d, ошибок — %d.',
            $personalProcessed,
            $teacherProcessed,
            $errors,
        ));

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
