<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\LearningDomains\Actions\GetLearnDomainAction;
use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\Learn\Context\ContextResolverInterface;
use App\Application\Learn\DTOs\TodayLearn;
use App\Application\Learn\Ports\TodayLearnsQueryInterface;
use App\Application\Scheduling\Actions\AnalyzeUserScheduleConflictsAction;
use App\Application\Scheduling\Actions\DetectScheduleConflictsAction;
use App\Application\Scheduling\DTOs\SandboxCycleOverrides;
use App\Application\Scheduling\DTOs\SandboxVirtualPlan;
use App\Application\Scheduling\Queries\GetScheduleCycleTemplateQuery;
use App\Application\Scheduling\Queries\GetScheduleGoalReportQuery;
use App\Application\Scheduling\Queries\GetScheduleMatrixQuery;
use App\Application\Scheduling\Queries\GetScheduleSandboxPreviewQuery;
use App\Application\Scheduling\Queries\GetScheduleSlotExplanationQuery;
use App\Application\Scheduling\Support\ScheduleRulesValidator;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Learn\ValueObjects\UserId as LearnUserId;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\ScheduleConflict;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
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
     * GET /api/schedule/today — занятия текущего ученика на сегодня.
     *
     * Возвращает learns с плановой датой (занятия) по всем доменам
     * пользователя в одном списке: отсортированы по времени начала
     * (schedule_date) — сначала более ранние. «Сегодня» определяется в
     * timezone домена каждого занятия; неархивные записи.
     */
    public function today(
        Request $request,
        TodayLearnsQueryInterface $query,
    ): JsonResponse {
        $learns = $query->forUser(new LearnUserId((int) $request->user()->id));

        return response()->json([
            'data' => array_map(
                static fn (TodayLearn $learn): array => $learn->toArray(),
                $learns,
            ),
        ]);
    }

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
            'domain_rules' => ['sometimes', 'nullable', 'array'],
            'virtual_plans' => ['present', 'array', 'list', 'max:20'],
            ...$this->virtualCycleOverrideRules(),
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
            'domain_rules',
            'virtual_cycle_overrides',
            'virtual_plans',
        ]);

        $virtualPlans = $this->buildVirtualPlans($validated['virtual_plans']);
        $virtualCycleOverrides = SandboxCycleOverrides::fromArray(
            $validated['virtual_cycle_overrides'] ?? [],
        );

        $actor = new UserId((int) $request->user()->id);
        $domain = $getDomain->execute(
            $actor,
            new LearnDomainId((int) $validated['learn_domain_id']),
        );
        $domain = $this->applyDraftDomainRules($domain, $validated);

        $preview = $query->execute(
            domain: $domain,
            dateFrom: new LocalDate($validated['date_from']),
            dateTo: new LocalDate($validated['date_to']),
            virtualPlans: $virtualPlans,
            virtualCycleOverrides: $virtualCycleOverrides,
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
            'domain_rules' => ['sometimes', 'nullable', 'array'],
            'virtual_plans' => ['sometimes', 'array', 'list', 'max:20'],
            ...$this->virtualCycleOverrideRules(),
            'virtual_plans.*' => ['array:key,title,lessons_count,date_from,rules'],
            'virtual_plans.*.key' => ['required', 'string', 'max:64', 'distinct'],
            'virtual_plans.*.title' => ['required', 'string', 'max:120'],
            'virtual_plans.*.lessons_count' => ['required', 'integer', 'min:1', 'max:200'],
            'virtual_plans.*.date_from' => ['required', 'date'],
            'virtual_plans.*.rules' => ['present', 'array'],
        ]);

        $this->rejectUnknownFields($request, [
            'learn_domain_id',
            'domain_rules',
            'virtual_cycle_overrides',
            'virtual_plans',
        ]);

        $virtualPlans = $this->buildVirtualPlans($validated['virtual_plans'] ?? []);
        $virtualCycleOverrides = SandboxCycleOverrides::fromArray(
            $validated['virtual_cycle_overrides'] ?? [],
        );

        $actor = new UserId((int) $request->user()->id);
        $domain = $getDomain->execute(
            $actor,
            new LearnDomainId((int) $validated['learn_domain_id']),
        );
        $domain = $this->applyDraftDomainRules($domain, $validated);

        return response()->json(
            $query->execute(
                domain: $domain,
                virtualPlans: $virtualPlans,
                virtualCycleOverrides: $virtualCycleOverrides,
            )->toArray()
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
            'domain_rules' => ['sometimes', 'nullable', 'array'],
            'virtual_plans' => ['sometimes', 'array', 'list', 'max:20'],
            ...$this->virtualCycleOverrideRules(),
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
            'domain_rules',
            'virtual_cycle_overrides',
            'virtual_plans',
        ]);

        $virtualPlans = $this->buildVirtualPlans($validated['virtual_plans'] ?? []);
        $virtualCycleOverrides = SandboxCycleOverrides::fromArray(
            $validated['virtual_cycle_overrides'] ?? [],
        );

        $actor = new UserId((int) $request->user()->id);
        $domain = $getDomain->execute(
            $actor,
            new LearnDomainId((int) $validated['learn_domain_id']),
        );
        $domain = $this->applyDraftDomainRules($domain, $validated);

        $explanation = $query->execute(
            domain: $domain,
            date: new LocalDate($validated['date']),
            startLocal: (string) $validated['start_local'],
            virtualPlans: $virtualPlans,
            virtualCycleOverrides: $virtualCycleOverrides,
        );

        return response()->json($explanation->toArray());
    }

    /**
     * @return array<string, list<string>>
     */
    private function virtualCycleOverrideRules(): array
    {
        return [
            'virtual_cycle_overrides' => ['sometimes', 'array', 'list', 'max:500'],
            'virtual_cycle_overrides.*' => ['array:plan_key,lesson_number,action,from,to'],
            'virtual_cycle_overrides.*.plan_key' => ['required', 'string', 'max:64'],
            'virtual_cycle_overrides.*.lesson_number' => ['required', 'integer', 'min:1'],
            'virtual_cycle_overrides.*.action' => ['required', 'string', 'in:move,remove,add'],
            'virtual_cycle_overrides.*.from' => ['sometimes', 'nullable', 'array'],
            'virtual_cycle_overrides.*.to' => ['sometimes', 'nullable', 'array'],
        ];
    }

    /**
     * Отсоединённая копия домена с черновыми правилами для расчёта в
     * песочнице. Ничего не сохраняет: правила применяются только к
     * переданному объекту LearnDomain.
     *
     * @param array<string, mixed> $validated
     */
    private function applyDraftDomainRules(LearnDomain $domain, array $validated): LearnDomain
    {
        if (!array_key_exists('domain_rules', $validated) || $validated['domain_rules'] === null) {
            return $domain;
        }

        $rules = ScheduleRules::fromArray($validated['domain_rules']);
        ScheduleRulesValidator::assertAllowed($rules);

        return $domain->changeRules($rules, $domain->updatedAt());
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
     * GET /api/schedule/domain-templates — сохранённые шаблоны настроек домена для
     * фронтенда (docs/scheduler-api-spec.md §4.7).
     */
    public function domainTemplates(): JsonResponse
    {
        return response()->json(['data' => $this->templatePayload()]);
    }

    /**
     * GET /api/schedule/domain-templates/{key} — один шаблон настроек.
     */
    public function domainTemplate(string $key): JsonResponse
    {
        foreach ($this->templatePayload() as $template) {
            if ($template['key'] === $key) {
                return response()->json(['data' => $template]);
            }
        }

        return response()->json(['message' => 'Template not found'], 404);
    }

    /**
     * @return list<array{key: string, title: string, description: string, rules: array<string, mixed>}>
     */
    private function templatePayload(): array
    {
        /** @var array<string, array{title?: string, description?: string, rules?: array<string, mixed>}> $templates */
        $templates = (array) config('scheduling.domain_templates', []);

        $data = [];
        foreach ($templates as $key => $template) {
            $rules = (array) ($template['rules'] ?? []);
            if ($rules === []) {
                continue;
            }

            $data[] = [
                'key' => (string) $key,
                'title' => (string) ($template['title'] ?? $key),
                'description' => (string) ($template['description'] ?? ''),
                'rules' => ScheduleRules::fromArray($rules)->toArray(),
            ];
        }

        return $data;
    }

    /**
     * GET /api/schedule/domains/{domainId}/planning-report?date_from=&date_to=
     *
     * Отчёт о недостигнутых целях домена: минимум уроков в день и полное
     * заполнение (docs/scheduler-api-spec.md §4.6). Жёсткие ограничения
     * проверяются планировщиком и при невозможности дают ошибку.
     */
    public function planningReport(
        Request $request,
        int $domainId,
        GetLearnDomainAction $getDomain,
        GetScheduleGoalReportQuery $query,
    ): JsonResponse {
        $validated = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $domain = $getDomain->execute(
            new UserId((int) $request->user()->id),
            new LearnDomainId($domainId),
        );

        return response()->json(
            $query->execute(
                $domain,
                new LocalDate($validated['date_from']),
                new LocalDate($validated['date_to']),
            )->toArray()
        );
    }

    /**
     * GET /api/schedule/conflicts?user_id=
     *
     * Предупреждения о пересечениях по всем расписаниям, к которым
     * пользователь имеет отношение (ученик, преподаватель, владелец
     * personal-домена). Вхождения ученических и преподавательских планов
     * сравниваются между собой. Без user_id — текущий пользователь; другой
     * пользователь — только если он виден смотрящему по контексту
     * (родитель/учитель/admin).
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
     * POST /api/schedule/conflicts/analyze — доступно любому пользователю.
     *
     * Пересчитывает пересечения его расписаний, возвращает локализованный
     * отчёт и запекает детализацию в personal-домен (поле conflicts).
     * Если пересечения есть — отправляет отдельное уведомление с деталями.
     */
    public function analyzeConflicts(
        Request $request,
        AnalyzeUserScheduleConflictsAction $action,
    ): JsonResponse {
        $report = $action->execute(new UserId((int) $request->user()->id));

        return response()->json($report->toArray());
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
