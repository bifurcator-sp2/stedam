<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\LearningDomains\Services\DomainAccessService;
use App\Application\Scheduling\Actions\ChangePlanRulesAction;
use App\Application\Scheduling\Actions\CreatePlaneScheduleAction;
use App\Application\Scheduling\Actions\DeletePlaneScheduleAction;
use App\Application\Scheduling\Actions\EnrollStudentAction;
use App\Application\Scheduling\Actions\RecalculatePlanProgressAction;
use App\Application\Scheduling\Actions\RemoveStudentAction;
use App\Application\Scheduling\Actions\SelfEnrollCourseAction;
use App\Application\Scheduling\Actions\ShiftPlaneStartAction;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Queries\GetPlaneScheduleQuery;
use App\Application\Scheduling\Queries\GetPlanProgressQuery;
use App\Application\Scheduling\Queries\ListPlaneSchedulesQuery;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\PlaneScheduleUserNotFound;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Http\Controllers\Api\Concerns\RespondsWithPagination;
use App\Http\Resources\Scheduling\PlaneScheduleResource;
use App\Http\Resources\Scheduling\PlaneScheduleUserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * HTTP-контракт учебных планов и записей учеников
 * (docs/scheduler.md §2.6; docs/scheduler-api-spec.md).
 */
final class PlaneSchedulesController
{
    use RespondsWithPagination;

    /**
     * GET /api/plane-schedules?learn_domain_id=&page=&per_page=
     */
    public function index(
        Request $request,
        ListPlaneSchedulesQuery $query,
    ): JsonResponse {
        $validated = $request->validate([
            'learn_domain_id' => ['required', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $query->execute(
            actorId: $this->actor($request),
            domainId: new LearnDomainId((int) $validated['learn_domain_id']),
            page: (int) ($validated['page'] ?? $request->integer('page', 1)),
            perPage: (int) ($validated['per_page'] ?? $request->integer('per_page', 20)),
        );

        $items = array_map(
            static fn (PlaneSchedule $plan): array => (new PlaneScheduleResource($plan))
                ->resolve($request),
            $result->items,
        );

        return response()->json($this->paginatedResponse($result, $items));
    }

    /**
     * POST /api/plane-schedules — создать план в доступном домене.
     */
    public function store(
        Request $request,
        CreatePlaneScheduleAction $action,
    ): JsonResponse {
        $validated = $request->validate([
            'learn_domain_id' => ['required', 'integer', 'min:1'],
            'object' => ['sometimes', 'string', 'in:course'],
            'object_id' => ['required', 'integer', 'min:1'],
            'date_from' => ['required', 'date'],
            'rules' => ['sometimes', 'nullable', 'array'],
            'teacher_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $plan = $action->execute(
            actorId: $this->actor($request),
            domainId: new LearnDomainId((int) $validated['learn_domain_id']),
            object: new PlanObject(
                $validated['object'] ?? 'course',
                (int) $validated['object_id'],
            ),
            dateFrom: Carbon::parse($validated['date_from'])->utc()->toDateTimeImmutable(),
            rules: $this->rulesFrom($validated['rules'] ?? []),
            teacherId: isset($validated['teacher_id'])
                ? new UserId((int) $validated['teacher_id'])
                : null,
        );

        return response()->json(new PlaneScheduleResource($plan), 201);
    }

    /**
     * POST /api/plane-schedules/self-enroll — самостоятельная запись на курс
     * в personal-домене (создаёт план и запись владельца). Курс не обязан
     * стоять в расписании; для платформенного курса дата — не раньше сегодня.
     */
    public function selfEnroll(
        Request $request,
        SelfEnrollCourseAction $action,
    ): JsonResponse {
        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'min:1'],
            'date_from' => ['required', 'date'],
            'rules' => ['sometimes', 'nullable', 'array'],
        ]);

        $plan = $action->execute(
            userId: $this->actor($request),
            courseId: (int) $validated['course_id'],
            // Дату разбирает SelfEnrollCourseAction: дата без времени —
            // в часовом поясе personal-домена ученика.
            dateFrom: $validated['date_from'],
            rules: $this->rulesFrom($validated['rules'] ?? []),
        );

        return response()->json(new PlaneScheduleResource($plan), 201);
    }

    /**
     * GET /api/plane-schedules/{id}
     */
    public function show(
        Request $request,
        int $id,
        GetPlaneScheduleQuery $query,
    ): JsonResponse {
        $plan = $query->execute($this->actor($request), new PlaneScheduleId($id));

        return response()->json(new PlaneScheduleResource($plan));
    }

    /**
     * DELETE /api/plane-schedules/{id} — мягкое удаление плана; не начатые
     * scheduled-learns удаляются физически.
     */
    public function destroy(
        Request $request,
        int $id,
        DeletePlaneScheduleAction $action,
    ): JsonResponse {
        $deletedLearns = $action->execute($this->actor($request), new PlaneScheduleId($id));

        return response()->json(['deleted_learns' => $deletedLearns]);
    }

    /**
     * PATCH /api/plane-schedules/{id}/rules — сменить правила плана.
     */
    public function changeRules(
        Request $request,
        int $id,
        ChangePlanRulesAction $action,
    ): JsonResponse {
        $validated = $request->validate([
            'rules' => ['required', 'array'],
        ]);

        $plan = $action->execute(
            actorId: $this->actor($request),
            planId: new PlaneScheduleId($id),
            rules: $this->rulesFrom($validated['rules']),
        );

        return response()->json(new PlaneScheduleResource($plan));
    }

    /**
     * PATCH /api/plane-schedules/{id}/start — сдвинуть date_from
     * (пока нет начатых learns).
     */
    public function shiftStart(
        Request $request,
        int $id,
        ShiftPlaneStartAction $action,
    ): JsonResponse {
        $validated = $request->validate([
            'date_from' => ['required', 'date'],
        ]);

        $plan = $action->execute(
            actorId: $this->actor($request),
            planId: new PlaneScheduleId($id),
            newDateFrom: Carbon::parse($validated['date_from'])->utc()->toDateTimeImmutable(),
        );

        return response()->json(new PlaneScheduleResource($plan));
    }

    /**
     * GET /api/plane-schedules/{id}/students — активные записи учеников.
     */
    public function students(
        Request $request,
        int $id,
        GetPlaneScheduleQuery $query,
        PlaneScheduleUserRepositoryInterface $enrollments,
        LearnDomainRepositoryInterface $domains,
        DomainAccessService $domainAccess,
        DomainAccessPortInterface $access,
    ): JsonResponse {
        $actor = $this->actor($request);
        $planId = new PlaneScheduleId($id);
        $plan = $query->execute($actor, $planId);

        $domain = $domains->findById($plan->learnDomainId());

        // Управляющим (владелец дома/цепочка, admin) — весь состав.
        // Ученику/родителю — только себя и своих детей: чужие записи не их данные.
        $allowedStudentIds = null;

        if ($domain === null || !$domainAccess->canManage($domain, $actor)) {
            $allowedStudentIds = [$actor->value => $actor->value];

            foreach ($access->childIdsOf($actor->value) as $childId) {
                $allowedStudentIds[$childId] = $childId;
            }
        }

        $items = [];

        foreach ($enrollments->listActiveByPlan($planId) as $enrollment) {
            if ($allowedStudentIds !== null
                && !isset($allowedStudentIds[$enrollment->userId()->value])
            ) {
                continue;
            }

            $items[] = (new PlaneScheduleUserResource($enrollment))->resolve($request);
        }

        return response()->json(['data' => $items]);
    }

    /**
     * POST /api/plane-schedules/{id}/students — записать ученика.
     */
    public function enroll(
        Request $request,
        int $id,
        EnrollStudentAction $action,
    ): JsonResponse {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
        ]);

        $enrollment = $action->execute(
            actorId: $this->actor($request),
            planId: new PlaneScheduleId($id),
            studentId: new UserId((int) $validated['user_id']),
        );

        return response()->json(new PlaneScheduleUserResource($enrollment), 201);
    }

    /**
     * DELETE /api/plane-schedules/{id}/students/{userId} — снять ученика;
     * будущие не начатые scheduled-learns архивируются.
     */
    public function removeStudent(
        Request $request,
        int $id,
        int $userId,
        RemoveStudentAction $action,
    ): JsonResponse {
        $archived = $action->execute(
            actorId: $this->actor($request),
            planId: new PlaneScheduleId($id),
            studentId: new UserId($userId),
        );

        return response()->json(['archived_learns' => $archived]);
    }

    /**
     * GET /api/plane-schedules/{id}/students/{userId}/progress — пересчитать
     * и вернуть прогресс ученика по плану.
     */
    public function progress(
        Request $request,
        int $id,
        int $userId,
        GetPlanProgressQuery $progressQuery,
    ): JsonResponse {
        $progress = $progressQuery->execute(
            $this->actor($request),
            new PlaneScheduleId($id),
            new UserId($userId),
        ) ?? throw PlaneScheduleUserNotFound::withId($userId);

        return response()->json(new PlaneScheduleUserResource($progress));
    }

    /**
     * POST /api/plane-schedules/{id}/recalculate — пересчитать прогресс всех
     * активных учеников плана (управляющий/владелец плана).
     */
    public function recalculate(
        Request $request,
        int $id,
        GetPlaneScheduleQuery $query,
        PlaneScheduleUserRepositoryInterface $enrollments,
        RecalculatePlanProgressAction $recalculate,
        LearnDomainRepositoryInterface $domains,
        DomainAccessService $domainAccess,
    ): JsonResponse {
        $actor = $this->actor($request);
        $planId = new PlaneScheduleId($id);
        $plan = $query->execute($actor, $planId);

        $domain = $domains->findById($plan->learnDomainId());

        if ($domain === null || !$domainAccess->canManage($domain, $actor)) {
            throw ScheduleAccessDenied::forPlan($id);
        }

        $processed = 0;

        foreach ($enrollments->listActiveByPlan($planId) as $enrollment) {
            $recalculate->execute($planId, $enrollment->userId());

            $processed++;
        }

        return response()->json(['processed' => $processed]);
    }

    /**
     * @param array<mixed>|null $rules
     */
    private function rulesFrom(?array $rules): PlanRules
    {
        return $rules === null || $rules === []
            ? PlanRules::none()
            : PlanRules::fromArray($rules);
    }

    private function actor(Request $request): UserId
    {
        return new UserId((int) $request->user()->id);
    }
}
