<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\LearningDomains\Actions\GetLearnDomainAction;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Actions\ChangeCycleOverridesAction;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\CycleSlot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Ручные перестановки уроков в n-недельном штампе периодичного домена
 * (learn_domains.rules.cycleOverrides).
 *
 * Маршруты:
 *  GET    /api/learn-domains/{id}/cycle-overrides
 *  PUT    /api/learn-domains/{id}/cycle-overrides
 *  DELETE /api/learn-domains/{id}/cycle-overrides
 *  POST   /api/learn-domains/{id}/cycle-overrides/move
 *  POST   /api/learn-domains/{id}/cycle-overrides/remove
 *  POST   /api/learn-domains/{id}/cycle-overrides/add
 *  POST   /api/learn-domains/{id}/cycle-overrides/swap
 */
final class CycleOverridesController
{
    /**
     * GET /api/learn-domains/{id}/cycle-overrides
     */
    public function index(
        Request $request,
        int $id,
        GetLearnDomainAction $getDomain,
    ): JsonResponse {
        $domain = $getDomain->execute($this->actor($request), new LearnDomainId($id));

        return response()->json($this->payload($domain));
    }

    /**
     * PUT /api/learn-domains/{id}/cycle-overrides
     * Полная замена списка правок: {"overrides": [...]} или {"overrides": []}.
     */
    public function replace(
        Request $request,
        int $id,
        ChangeCycleOverridesAction $action,
        LearnDomainRepositoryInterface $domains,
    ): JsonResponse {
        $this->rejectUnknownFields($request, ['overrides']);

        $validated = $request->validate([
            'overrides' => ['present', 'array', 'list'],
            'overrides.*' => ['array'],
        ]);

        $domainId = new LearnDomainId($id);
        $changed = $action->replace(
            $this->actor($request),
            $domainId,
            $validated['overrides'],
        );

        $domain = $domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($id);

        return response()->json($this->payload($domain, $changed));
    }

    /**
     * DELETE /api/learn-domains/{id}/cycle-overrides
     * Убрать все ручные правки штампа.
     */
    public function clear(
        Request $request,
        int $id,
        ChangeCycleOverridesAction $action,
        LearnDomainRepositoryInterface $domains,
    ): JsonResponse {
        $domainId = new LearnDomainId($id);
        $changed = $action->clear($this->actor($request), $domainId);

        $domain = $domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($id);

        return response()->json($this->payload($domain, $changed));
    }

    /**
     * POST /api/learn-domains/{id}/cycle-overrides/move
     * {plane_schedule_id|course_id, lesson_number, from?, to}
     */
    public function move(
        Request $request,
        int $id,
        ChangeCycleOverridesAction $action,
        LearnDomainRepositoryInterface $domains,
    ): JsonResponse {
        $this->rejectUnknownFields($request, [
            'plane_schedule_id',
            'course_id',
            'lesson_number',
            'from',
            'to',
        ]);

        $validated = $request->validate([
            ...$this->referenceRules(),
            'lesson_number' => ['required', 'integer', 'min:1'],
            'from' => ['sometimes', 'nullable', 'array:week,weekday,slot'],
            ...$this->slotRules('from'),
            'to' => ['required', 'array:week,weekday,slot'],
            ...$this->slotRules('to'),
        ]);

        $domainId = new LearnDomainId($id);
        $changed = $action->move(
            $this->actor($request),
            $domainId,
            $this->nullableInt($validated, 'plane_schedule_id'),
            $this->nullableInt($validated, 'course_id'),
            (int) $validated['lesson_number'],
            $this->slotOrNull($validated, 'from'),
            CycleSlot::fromArray($validated['to']),
        );

        $domain = $domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($id);

        return response()->json($this->payload($domain, $changed));
    }

    /**
     * POST /api/learn-domains/{id}/cycle-overrides/remove
     * {plane_schedule_id|course_id, lesson_number, from?}
     */
    public function remove(
        Request $request,
        int $id,
        ChangeCycleOverridesAction $action,
        LearnDomainRepositoryInterface $domains,
    ): JsonResponse {
        $this->rejectUnknownFields($request, [
            'plane_schedule_id',
            'course_id',
            'lesson_number',
            'from',
        ]);

        $validated = $request->validate([
            ...$this->referenceRules(),
            'lesson_number' => ['required', 'integer', 'min:1'],
            'from' => ['sometimes', 'nullable', 'array:week,weekday,slot'],
            ...$this->slotRules('from'),
            'to' => ['prohibited'],
        ]);

        $domainId = new LearnDomainId($id);
        $changed = $action->remove(
            $this->actor($request),
            $domainId,
            $this->nullableInt($validated, 'plane_schedule_id'),
            $this->nullableInt($validated, 'course_id'),
            (int) $validated['lesson_number'],
            $this->slotOrNull($validated, 'from'),
        );

        $domain = $domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($id);

        return response()->json($this->payload($domain, $changed));
    }

    /**
     * POST /api/learn-domains/{id}/cycle-overrides/add
     * {plane_schedule_id|course_id, lesson_number, to}
     */
    public function add(
        Request $request,
        int $id,
        ChangeCycleOverridesAction $action,
        LearnDomainRepositoryInterface $domains,
    ): JsonResponse {
        $this->rejectUnknownFields($request, [
            'plane_schedule_id',
            'course_id',
            'lesson_number',
            'to',
        ]);

        $validated = $request->validate([
            ...$this->referenceRules(),
            'lesson_number' => ['required', 'integer', 'min:1'],
            'from' => ['prohibited'],
            'to' => ['required', 'array:week,weekday,slot'],
            ...$this->slotRules('to'),
        ]);

        $domainId = new LearnDomainId($id);
        $changed = $action->add(
            $this->actor($request),
            $domainId,
            $this->nullableInt($validated, 'plane_schedule_id'),
            $this->nullableInt($validated, 'course_id'),
            (int) $validated['lesson_number'],
            CycleSlot::fromArray($validated['to']),
        );

        $domain = $domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($id);

        return response()->json($this->payload($domain, $changed));
    }

    /**
     * POST /api/learn-domains/{id}/cycle-overrides/swap
     *
     * {
     *   "first":  {plane_schedule_id|course_id, lesson_number, slot?},
     *   "second": {plane_schedule_id|course_id, lesson_number, slot?}
     * }
     */
    public function swap(
        Request $request,
        int $id,
        ChangeCycleOverridesAction $action,
        LearnDomainRepositoryInterface $domains,
    ): JsonResponse {
        $this->rejectUnknownFields($request, ['first', 'second']);

        $validated = $request->validate([
            'first' => ['required', 'array:plane_schedule_id,course_id,lesson_number,slot'],
            'second' => ['required', 'array:plane_schedule_id,course_id,lesson_number,slot'],
            ...$this->swapItemRules('first'),
            ...$this->swapItemRules('second'),
        ]);

        $domainId = new LearnDomainId($id);
        $first = $validated['first'];
        $second = $validated['second'];

        $changed = $action->swap(
            $this->actor($request),
            $domainId,
            $this->nullableInt($first, 'plane_schedule_id'),
            $this->nullableInt($first, 'course_id'),
            (int) $first['lesson_number'],
            $this->slotOrNull($first, 'slot'),
            $this->nullableInt($second, 'plane_schedule_id'),
            $this->nullableInt($second, 'course_id'),
            (int) $second['lesson_number'],
            $this->slotOrNull($second, 'slot'),
        );

        $domain = $domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($id);

        return response()->json($this->payload($domain, $changed));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(LearnDomain $domain, array $changedPlanIds = []): array
    {
        return [
            'learn_domain_id' => $domain->id()?->value,
            'period' => $domain->rules()->periodical()->period->value,
            'period_length' => $domain->rules()->periodical()->periodLength,
            'overrides' => $domain->rules()->cycleOverrides()->toArray(),
            'changed_plan_ids' => $changedPlanIds,
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function referenceRules(): array
    {
        return [
            'plane_schedule_id' => [
                'integer',
                'min:1',
                'required_without:course_id',
            ],
            'course_id' => [
                'integer',
                'min:1',
                'required_without:plane_schedule_id',
            ],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function slotRules(string $prefix): array
    {
        return [
            $prefix.'.week' => ['required_with:'.$prefix, 'integer', 'min:1'],
            $prefix.'.weekday' => [
                'required_with:'.$prefix,
                'string',
                'in:MO,TU,WE,TH,FR,SA,SU',
            ],
            $prefix.'.slot' => ['required_with:'.$prefix, 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function swapItemRules(string $prefix): array
    {
        return [
            $prefix.'.plane_schedule_id' => [
                'integer',
                'min:1',
                'required_without:'.$prefix.'.course_id',
            ],
            $prefix.'.course_id' => [
                'integer',
                'min:1',
                'required_without:'.$prefix.'.plane_schedule_id',
            ],
            $prefix.'.lesson_number' => ['required', 'integer', 'min:1'],
            $prefix.'.slot' => ['sometimes', 'nullable', 'array:week,weekday,slot'],
            ...$this->slotRules($prefix.'.slot'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function nullableInt(array $data, string $key): ?int
    {
        return isset($data[$key]) ? (int) $data[$key] : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function slotOrNull(array $data, string $key): ?CycleSlot
    {
        if (! array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        return CycleSlot::fromArray($data[$key]);
    }

    /**
     * @param  list<string>  $allowed
     */
    private function rejectUnknownFields(Request $request, array $allowed): void
    {
        $unknown = array_diff(array_keys($request->all()), $allowed);

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'request' => ['Unknown fields: '.implode(', ', $unknown)],
            ]);
        }
    }

    private function actor(Request $request): UserId
    {
        return new UserId((int) $request->user()->id);
    }
}
