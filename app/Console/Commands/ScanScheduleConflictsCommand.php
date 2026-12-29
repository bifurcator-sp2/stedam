<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Scheduling\Actions\AnalyzeUserScheduleConflictsAction;
use App\Application\Scheduling\Actions\DetectChangedScheduleUsersAction;
use App\Application\Shared\Clock;
use App\Jobs\Scheduling\AnalyzeUserScheduleConflictsJob;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Инкрементальный скан изменений расписаний (docs/scheduler.md §2.5.5).
 *
 * Ищет learn_domains и plane_schedules с updated_at новее курсора, собирает
 * учеников (активные записи) и преподавателей (teacher_id) и запускает для
 * них AnalyzeUserScheduleConflictsAction. По умолчанию ставит на пользователя
 * задачу в очередь, --sync выполняет расчёт сразу.
 *
 * Курсор последнего скана хранится в кэше. Если кэша/курсора нет, сканируется
 * окно последних lookback_minutes (config/scheduling.php).
 */
final class ScanScheduleConflictsCommand extends Command
{
    private const string CURSOR_KEY = 'scheduling.conflicts_scan.cursor';

    protected $signature = 'schedule:scan-conflicts
                            {--since= : ISO-8601 момент, с которого сканировать изменения (переопределяет курсор)}
                            {--sync : Пересчитать конфликты сразу, не отправляя задачи в очередь}';

    protected $description = 'Сканирует изменения доменов и планов и пересчитывает пересечения у затронутых учеников и преподавателей';

    public function handle(
        DetectChangedScheduleUsersAction $detect,
        AnalyzeUserScheduleConflictsAction $analyze,
        Clock $clock,
    ): int {
        $startedAt = $clock->now();

        try {
            $since = $this->resolveSince($startedAt);
        } catch (Throwable $e) {
            $this->error('Не удалось разобрать --since: ' . $e->getMessage());

            return self::FAILURE;
        }

        $users = $detect->execute($since);

        if ($users === []) {
            $this->info('Изменений расписания, требующих пересчёта, нет.');
            $this->rememberCursor($startedAt);

            return self::SUCCESS;
        }

        $sync = (bool) $this->option('sync');
        $failed = 0;

        foreach ($users as $userId) {
            if (!$sync) {
                AnalyzeUserScheduleConflictsJob::dispatch($userId->value);

                continue;
            }

            try {
                $analyze->execute($userId, notifyIfUnchanged: false);
            } catch (Throwable $e) {
                $failed++;
                $this->warn(sprintf(
                    'Пользователь #%d: ошибка — %s',
                    $userId->value,
                    $e->getMessage(),
                ));
            }
        }

        if ($sync) {
            $this->info(sprintf(
                'Готово: пользователей — %d, ошибок — %d.',
                count($users),
                $failed,
            ));
        } else {
            $this->info(sprintf(
                'Поставлено в очередь задач: %d.',
                count($users),
            ));
        }

        if ($sync && $failed > 0) {
            $this->warn('Курсор не сдвинут: при следующем запуске изменения будут обработаны повторно.');

            return self::FAILURE;
        }

        $this->rememberCursor($startedAt);

        return self::SUCCESS;
    }

    private function resolveSince(DateTimeImmutable $now): DateTimeImmutable
    {
        $option = $this->option('since');

        if (is_string($option) && trim($option) !== '') {
            return new DateTimeImmutable($option);
        }

        try {
            $cached = Cache::get(self::CURSOR_KEY);
        } catch (Throwable) {
            $cached = null;
        }

        if (is_string($cached) && trim($cached) !== '') {
            return new DateTimeImmutable($cached);
        }

        $lookback = max(1, (int) config(
            'scheduling.conflicts_scan.lookback_minutes',
            15,
        ));

        return $now->modify("-{$lookback} minutes");
    }

    private function rememberCursor(DateTimeImmutable $at): void
    {
        try {
            Cache::forever(self::CURSOR_KEY, $at->format(DATE_ATOM));
        } catch (Throwable) {
            $this->warn('Не удалось сохранить курсор сканирования в кэше.');
        }
    }
}
