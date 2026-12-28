<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\LearningDomains\Actions\CreateGroupDomainAction;
use App\Application\LearningDomains\Actions\DeleteGroupDomainAction;
use App\Application\LearningDomains\Actions\EnsurePersonalDomainAction;
use App\Application\LearningDomains\Actions\GetLearnDomainAction;
use App\Application\LearningDomains\Actions\GetPersonalDomainAction;
use App\Application\LearningDomains\Actions\GetTeacherGroupDomainAction;
use App\Application\LearningDomains\Actions\GetUserDomainsAction;
use App\Application\LearningDomains\Actions\ListGroupDomainsAction;
use App\Application\LearningDomains\Actions\UpdateGroupDomainAction;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Actions\UpdateScheduleRuleAction;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\DomainDescription;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Application\Scheduling\Support\ScheduleRulesInfo;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Http\Controllers\Api\Concerns\RespondsWithPagination;
use App\Http\Resources\Scheduling\LearnDomainResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP-контракт доменов обучения (docs/scheduler.md §2.3.1, §2.6;
 * docs/scheduler-api-spec.md).
 */
final class LearnDomainsController
{
    use RespondsWithPagination;

    /**
     * GET /api/learn-domains?search=&page=&per_page=
     * — групповые домены, видимые смотрящему (цепочка + записи учеников).
     */
    public function index(
        Request $request,
        ListGroupDomainsAction $action,
    ): JsonResponse {
        $page = max(1, $request->integer('page', 1));
        $perPage = max(1, min($request->integer('per_page', 20), 100));
        $search = $request->query('search');
        $search = is_string($search) ? $search : null;

        $result = $action->execute(
            actorId: $this->actor($request),
            search: $search,
            page: $page,
            perPage: $perPage,
        );

        $items = array_map(
            static fn (LearnDomain $domain): array => (new LearnDomainResource($domain))
                ->resolve($request),
            $result->items,
        );

        return response()->json($this->paginatedResponse($result, $items));
    }

    /**
     * GET /api/learn-domains/my — все домены текущего пользователя:
     * personal, его group.teacher и домены активных записей на курсы.
     */
    public function my(
        Request $request,
        GetUserDomainsAction $action,
    ): JsonResponse {
        $domains = $action->execute($this->actor($request));

        $serialize = static function (
            LearnDomain $domain,
            ?string $title = null,
        ) use ($request): array {
            $data = (new LearnDomainResource($domain))->resolve($request);

            if ($title !== null) {
                $data['title'] = $title;
            }

            return $data;
        };

        return response()->json([
            'personal' => $serialize($domains->personal),
            'teacher' => $domains->teacher === null
                ? null
                : $serialize($domains->teacher),
            'enrolled' => array_map(
                static fn (LearnDomain $domain): array
                    => $serialize($domain, $domains->titleFor($domain)),
                $domains->enrolled,
            ),
        ]);
    }

    /**
     * POST /api/learn-domains — создать (или идемпотентно обеспечить)
     * групповой домен. В MVP доступен group.teacher.
     */
    public function store(
        Request $request,
        CreateGroupDomainAction $action,
    ): JsonResponse {
        $validated = $request->validate([
            'type' => ['sometimes', 'string', 'in:' . implode(',', DomainType::values())],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $type = DomainType::from($validated['type'] ?? DomainType::GroupTeacher->value);

        $domain = $action->execute(
            actorId: $this->actor($request),
            type: $type,
            title: isset($validated['title']) ? new DomainTitle($validated['title']) : null,
            description: array_key_exists('description', $validated)
                ? new DomainDescription($validated['description'])
                : null,
            timezone: isset($validated['timezone']) ? new Timezone($validated['timezone']) : null,
        );

        return response()->json(new LearnDomainResource($domain), 201);
    }

    /**
     * GET /api/learn-domains/personal — personal-домен текущего пользователя.
     */
    public function personal(
        Request $request,
        GetPersonalDomainAction $getPersonal,
        EnsurePersonalDomainAction $ensurePersonal,
    ): JsonResponse {
        $actor = $this->actor($request);
        $domain = $getPersonal->execute($actor, $actor)
            ?? $ensurePersonal->execute($actor);

        return response()->json(new LearnDomainResource($domain));
    }

    /**
     * GET /api/learn-domains/teacher — собственный group.teacher-домен
     * текущего учителя. Отсутствующий домен создаётся с дефолтами; поля и
     * правила существующего домена не перезаписываются.
     */
    public function teacher(
        Request $request,
        GetTeacherGroupDomainAction $action,
    ): JsonResponse {
        $domain = $action->execute($this->actor($request));

        return response()->json(new LearnDomainResource($domain));
    }

    /**
     * GET /api/learn-domains/personal/{userId} — personal-домен ребёнка
     * (родитель) или свой; admin также допускается.
     */
    public function personalForUser(
        Request $request,
        int $userId,
        GetPersonalDomainAction $getPersonal,
        EnsurePersonalDomainAction $ensurePersonal,
    ): JsonResponse {
        $actor = $this->actor($request);
        $owner = new UserId($userId);

        $domain = $getPersonal->execute($actor, $owner);

        if ($domain === null) {
            if ($actor->equals($owner)) {
                $domain = $ensurePersonal->execute($owner);
            } else {
                throw LearnDomainNotFound::withId($userId);
            }
        }

        return response()->json(new LearnDomainResource($domain));
    }

    /**
     * GET /api/learn-domains/{id} — один домен, видимый смотрящему.
     */
    public function show(
        Request $request,
        int $id,
        GetLearnDomainAction $action,
    ): JsonResponse {
        $domain = $action->execute($this->actor($request), new LearnDomainId($id));

        return response()->json(new LearnDomainResource($domain));
    }

    /**
     * PUT|PATCH /api/learn-domains/{id} — редактирование title/description/timezone
     * домена: personal — только владельцем, групповой — владельцем/начальником
     * по цепочке.
     */
    public function update(
        Request $request,
        int $id,
        UpdateGroupDomainAction $action,
    ): JsonResponse {
        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'timezone' => ['sometimes', 'required', 'string', 'max:255'],
        ]);

        $changesDescription = array_key_exists('description', $validated);

        $domain = $action->execute(
            actorId: $this->actor($request),
            domainId: new LearnDomainId($id),
            title: array_key_exists('title', $validated)
                ? new DomainTitle($validated['title'])
                : null,
            description: $changesDescription
                ? new DomainDescription($validated['description'])
                : null,
            changeDescription: $changesDescription,
            timezone: array_key_exists('timezone', $validated)
                ? new Timezone($validated['timezone'])
                : null,
        );

        return response()->json(new LearnDomainResource($domain));
    }

    /**
     * DELETE /api/learn-domains/{id} — только групповой домен без планов.
     */
    public function destroy(
        Request $request,
        int $id,
        DeleteGroupDomainAction $action,
    ): JsonResponse {
        $action->execute($this->actor($request), new LearnDomainId($id));

        return response()->json(null, 204);
    }

    /**
     * GET /api/learn-domains/{id}/rule — действующие правила расписания домена.
     */
    public function rule(
        Request $request,
        int $id,
        GetLearnDomainAction $getDomain,
    ): JsonResponse {
        $domain = $getDomain->execute($this->actor($request), new LearnDomainId($id));

        return response()->json([
            'rules' => $domain->rules()->toArray(),
            'info' => ScheduleRulesInfo::toArray(),
        ]);
    }

    /**
     * PUT /api/learn-domains/{id}/rule — заменить правила домена.
     * Возвращает обновлённые правила и id планов, чьё расписание изменилось.
     */
    public function updateRule(
        Request $request,
        int $id,
        UpdateScheduleRuleAction $action,
        LearnDomainRepositoryInterface $domains,
    ): JsonResponse {
        $validated = $request->validate([
            'rules' => ['required', 'array'],
        ]);

        $domainId = new LearnDomainId($id);
        $scheduleRules = ScheduleRules::fromArray($validated['rules']);

        $changedPlanIds = $action->execute(
            actorId: $this->actor($request),
            domainId: $domainId,
            rules: $scheduleRules,
        );

        $domain = $domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($id);

        return response()->json([
            'rules' => $domain->rules()->toArray(),
            'info' => ScheduleRulesInfo::toArray(),
            'changed_plan_ids' => $changedPlanIds,
        ]);
    }

    private function actor(Request $request): UserId
    {
        return new UserId((int) $request->user()->id);
    }
}
