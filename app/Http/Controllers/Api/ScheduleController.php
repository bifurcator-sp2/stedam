<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\LearningDomains\Actions\GetLearnDomainAction;
use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\Learn\Context\ContextResolverInterface;
use App\Application\Scheduling\Actions\DetectScheduleConflictsAction;
use App\Application\Scheduling\DTOs\SandboxVirtualPlan;
use App\Application\Scheduling\Queries\GetScheduleCycleTemplateQuery;
use App\Application\Scheduling\Queries\GetScheduleMatrixQuery;
use App\Application\Scheduling\Queries\GetScheduleSandboxPreviewQuery;
use App\Application\Scheduling\Queries\GetScheduleSlotExplanationQuery;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Learn\ValueObjects\UserId as LearnUserId;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\ScheduleConflict;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Проекция расписания и предупреждения о пересечениях
 * (docs/scheduler.md §2.5.5, §2.6; docs/scheduler-api-spec.md).
 */
final class ScheduleController
{
    /**
     * GET /api/schedule/matrix?domain_ids[]=&date_from=&date_to=
     *
     * Матрица «домены × слоты» на период. Домены, невидимые смотрящему,
     * дают 403; даты трактуются как локальные даты каждого домена.
     */
    public function matrix(
        Request $request,
        GetScheduleMatrixQuery $matrixQuery,
        GetLearnDomainAction $getDomain,
    ): JsonResponse {
        $validated = $request->validate([
            'domain_ids' => ['required', 'array', 'min:1'],
            'domain_ids.*' => ['integer', 'min:1'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d'],
        ]);

        $actor = new UserId((int) $request->user()->id);

        $domainIds = [];
        foreach (array_values($validated['domain_ids']) as $domainId) {
            $domainId = new LearnDomainId((int) $domainId);
            $getDomain->execute($actor, $domainId);
            $domainIds[] = $domainId;
        }

        $matrix = $matrixQuery->execute(
            $domainIds,
            new LocalDate($validated['date_from']),
            new LocalDate($validated['date_to']),
        );

        return response()->json($matrix->toArray());
    }

    /**
     * POST /api/schedule/sandbox/preview — сухой прогон песочницы поверх
     * текущего домена (docs/scheduler-api-spec.md §4.4).
     *
     * Ничего не сохраняет: реальные планы идут фоном, виртуальные планы
     * рассчитываются после них в порядке массива и в БД не попадают.
     */
    public function sandboxPreview(
        Request $request,
        GetLearnDomainAction $getDomain,
        GetScheduleSandboxPreviewQuery $query,
    ): JsonResponse {
        $validated = $request->validate([
            'learn_domain_id' => ['required', 'integer', 'min:1'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'virtual_plans' => ['present', 'array', 'list', 'max:20'],
            'virtual_plans.*' => ['array:key,title,lessons_count,date_from,rules'],
            'virtual_plans.*.key' => ['required', 'string', 'max:64', 'distinct'],
            'virtual_plans.*.title' => ['required', 'string', 'max:120'],
            'virtual_plans.*.lessons_count' => ['required', 'integer', 'min:1', 'max:200'],
            'virtual_plans.*.date_from' => ['required', 'date'],
            'virtual_plans.*.rules' => ['present', 'array'],
        ]);

        $this->rejectUnknownFields($request, [
            'learn_domain_id',
            'date_from',
            'date_to',
            'virtual_plans',
        ]);

        $virtualPlans = $this->buildVirtualPlans($validated['virtual_plans']);

        $actor = new UserId((int) $request->user()->id);
        $domain = $getDomain->execute(
            $actor,
            new LearnDomainId((int) $validated['learn_domain_id']),
        );

        $preview = $query->execute(
            domain: $domain,
            dateFrom: new LocalDate($validated['date_from']),
            dateTo: new LocalDate($validated['date_to']),
            virtualPlans: $virtualPlans,
        );

        return response()->json($preview->toArray());
    }

    /**
     * GET/POST /api/schedule/cycle-template — образец «штампа» одного периода
     * периодичного домена: n недель с днями недели и слотами, без дат.
     */
    public function cycleTemplate(
        Request $request,
        GetLearnDomainAction $getDomain,
        GetScheduleCycleTemplateQuery $query,
    ): JsonResponse {
        $validated = $request->validate([
            'learn_domain_id' => ['required', 'integer', 'min:1'],
            'virtual_plans' => ['sometimes', 'array', 'list', 'max:20'],
            'virtual_plans.*' => ['array:key,title,lessons_count,date_from,rules'],
            'virtual_plans.*.key' => ['required', 'string', 'max:64', 'distinct'],
            'virtual_plans.*.title' => ['required', 'string', 'max:120'],
            'virtual_plans.*.lessons_count' => ['required', 'integer', 'min:1', 'max:200'],
            'virtual_plans.*.date_from' => ['required', 'date'],
            'virtual_plans.*.rules' => ['present', 'array'],
        ]);

        $this->rejectUnknownFields($request, [
            'learn_domain_id',
            'virtual_plans',
        ]);

        $virtualPlans = $this->buildVirtualPlans($validated['virtual_plans'] ?? []);

        $actor = new UserId((int) $request->user()->id);
        $domain = $getDomain->execute(
            $actor,
            new LearnDomainId((int) $validated['learn_domain_id']),
        );

        return response()->json(
            $query->execute($domain, $virtualPlans)->toArray()
        );
    }

    /**
     * POST /api/schedule/explain-slot — точная расшифровка планировщика для
     * конкретного слота. Без virtual_plans работает по боевому расписанию
     * домена; с virtual_plans — по сценарию песочницы.
     */
    public function explainSlot(
        Request $request,
        GetLearnDomainAction $getDomain,
        GetScheduleSlotExplanationQuery $query,
    ): JsonResponse {
        $validated = $request->validate([
            'learn_domain_id' => ['required', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
            'start_local' => ['required', 'date_format:H:i'],
            'virtual_plans' => ['sometimes', 'array', 'list', 'max:20'],
            'virtual_plans.*' => ['array:key,title,lessons_count,date_from,rules'],
            'virtual_plans.*.key' => ['required', 'string', 'max:64', 'distinct'],
            'virtual_plans.*.title' => ['required', 'string', 'max:120'],
            'virtual_plans.*.lessons_count' => ['required', 'integer', 'min:1', 'max:200'],
            'virtual_plans.*.date_from' => ['required', 'date'],
            'virtual_plans.*.rules' => ['present', 'array'],
        ]);

        $this->rejectUnknownFields($request, [
            'learn_domain_id',
            'date',
            'start_local',
            'virtual_plans',
        ]);

        $virtualPlans = $this->buildVirtualPlans($validated['virtual_plans'] ?? []);

        $actor = new UserId((int) $request->user()->id);
        $domain = $getDomain->execute(
            $actor,
            new LearnDomainId((int) $validated['learn_domain_id']),
        );

        $explanation = $query->execute(
            domain: $domain,
            date: new LocalDate($validated['date']),
            startLocal: (string) $validated['start_local'],
            virtualPlans: $virtualPlans,
        );

        return response()->json($explanation->toArray());
    }

    /**
     * @param list<array<string, mixed>> $rawPlans
     * @return list<SandboxVirtualPlan>
     */
    private function buildVirtualPlans(array $rawPlans): array
    {
        $totalLessons = 0;
        foreach ($rawPlans as $rawPlan) {
            $totalLessons += (int) $rawPlan['lessons_count'];
        }

        if ($totalLessons > 500) {
            throw ValidationException::withMessages([
                'virtual_plans' => ['The total number of lessons must not exceed 500.'],
            ]);
        }

        $virtualPlans = [];
        foreach ($rawPlans as $rawPlan) {
            $rules = $rawPlan['rules'];

            $virtualPlans[] = new SandboxVirtualPlan(
                key: (string) $rawPlan['key'],
                title: (string) $rawPlan['title'],
                lessonsCount: (int) $rawPlan['lessons_count'],
                dateFrom: Carbon::parse($rawPlan['date_from'])->utc()->toDateTimeImmutable(),
                rules: $rules === []
                    ? PlanRules::none()
                    : PlanRules::fromArray($rules),
            );
        }

        return $virtualPlans;
    }

    /**
     * GET /api/schedule/holiday-sets — наборы праздников по тематикам для
     * селекта в настройках домена.
     */
    public function holidaySets(): JsonResponse
    {
        /** @var array<string, array{title?: string, dates?: list<string>}> $sets */
        $sets = (array) config('scheduling.holiday_sets', []);

        $data = [];
        foreach ($sets as $key => $set) {
            $data[] = [
                'key' => (string) $key,
                'title' => (string) ($set['title'] ?? $key),
                'dates' => array_values((array) ($set['dates'] ?? [])),
            ];
        }

        return response()->json(['data' => $data]);
    }

    /**
     * GET /api/schedule/conflicts?user_id=
     *
     * Предупреждения о пересечениях занятости ученика/преподавателя.
     * Без user_id — текущий пользователь; другой пользователь — только
     * если он виден смотрящему по контексту (родитель/учитель/admin).
     */
    public function conflicts(
        Request $request,
        DetectScheduleConflictsAction $action,
        ContextResolverInterface $contextResolver,
        DomainAccessPortInterface $access,
    ): JsonResponse {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $actorId = (int) $request->user()->id;
        $targetId = (int) ($validated['user_id'] ?? $actorId);

        if ($targetId !== $actorId) {
            $visible = $contextResolver
                ->resolve(new LearnUserId($actorId))
                ->canSeeUser($targetId);

            if (!$visible && !$access->isAdmin($actorId)) {
                throw ScheduleAccessDenied::forAction('view_conflicts');
            }
        }

        $conflicts = $action->forUser(new UserId($targetId));

        return response()->json([
            'data' => array_map(
                static fn (ScheduleConflict $conflict): array => $conflict->toArray(),
                $conflicts,
            ),
        ]);
    }

    /**
     * GET /api/schedule/domains/{domainId}/conflicts — аномалии пересечения
     * слотов внутри домена. Требует видимости домена.
     */
    public function domainConflicts(
        Request $request,
        int $domainId,
        GetLearnDomainAction $getDomain,
        DetectScheduleConflictsAction $action,
    ): JsonResponse {
        $id = new LearnDomainId($domainId);
        $getDomain->execute(new UserId((int) $request->user()->id), $id);

        $conflicts = $action->forDomain($id);

        return response()->json([
            'data' => array_map(
                static fn (ScheduleConflict $conflict): array => $conflict->toArray(),
                $conflicts,
            ),
        ]);
    }

    /**
     * @param list<string> $allowed
     */
    private function rejectUnknownFields(Request $request, array $allowed): void
    {
        $unknown = array_values(array_diff(array_keys($request->all()), $allowed));

        if ($unknown === []) {
            return;
        }

        $field = (string) $unknown[0];

        throw ValidationException::withMessages([
            $field => ['The field is not supported.'],
        ]);
    }
}
