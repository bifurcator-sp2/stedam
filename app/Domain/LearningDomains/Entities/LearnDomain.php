<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\Entities;

use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\ValueObjects\DomainDescription;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use DateTimeImmutable;

/**
 * Домен обучения — реализуемый способ обучения (docs/scheduler.md §2.3.1).
 *
 * Инварианты:
 *  - personal — один на пользователя, создаётся системой; владелец может менять
 *    title/description/timezone и правила, но не удаляет домен;
 *  - group.teacher — один на учителя, создаётся системой/при назначении роли;
 *  - timezone обязателен и всегда IANA;
 *  - scheduled_date — UTC-метка последнего полностью спланированного
 *    локального дня, её выставляет только планировщик.
 *
 * Иммутабельна: мутации возвращают новый экземпляр.
 */
final class LearnDomain
{
    private function __construct(
        private ?LearnDomainId $id,
        private UserId $userId,
        private DomainType $type,
        private DomainTitle $title,
        private ?DomainDescription $description,
        private Timezone $timezone,
        private ScheduleRules $rules,
        private ?array $conflicts,
        private ?DateTimeImmutable $scheduledDate,
        private DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
    ) {}

    public static function createPersonal(
        UserId $userId,
        DomainTitle $title,
        Timezone $timezone,
        DateTimeImmutable $now,
        ?ScheduleRules $rules = null,
    ): self {
        return new self(
            id: null,
            userId: $userId,
            type: DomainType::Personal,
            title: $title,
            description: null,
            timezone: $timezone,
            rules: $rules ?? ScheduleRules::defaultForDomain(),
            conflicts: null,
            scheduledDate: null,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public static function createTeacherGroup(
        UserId $userId,
        DomainTitle $title,
        Timezone $timezone,
        DateTimeImmutable $now,
        ?ScheduleRules $rules = null,
    ): self {
        return new self(
            id: null,
            userId: $userId,
            type: DomainType::GroupTeacher,
            title: $title,
            description: null,
            timezone: $timezone,
            rules: $rules ?? ScheduleRules::defaultForDomain(),
            conflicts: null,
            scheduledDate: null,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public static function restore(
        LearnDomainId $id,
        UserId $userId,
        DomainType $type,
        DomainTitle $title,
        ?DomainDescription $description,
        Timezone $timezone,
        ?DateTimeImmutable $scheduledDate,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
        ?ScheduleRules $rules = null,
        ?array $conflicts = null,
    ): self {
        return new self(
            id: $id,
            userId: $userId,
            type: $type,
            title: $title,
            description: $description,
            timezone: $timezone,
            rules: $rules ?? ScheduleRules::defaultForDomain(),
            conflicts: $conflicts,
            scheduledDate: $scheduledDate,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
    }

    public function id(): ?LearnDomainId
    {
        return $this->id;
    }

    public function userId(): UserId
    {
        return $this->userId;
    }

    public function type(): DomainType
    {
        return $this->type;
    }

    public function title(): DomainTitle
    {
        return $this->title;
    }

    /**
     * Расшифровка токена `$domain` для фронта: {id, title}.
     *
     * В текстах уведомлений домен вставляется плейсхолдером `$domain`,
     * как курс — `$course` (Course::token()). Пара к `$course`, чтобы
     * фронт мог построить ссылки на достижение в контексте домена.
     *
     * @return array{id: int|null, title: string}
     */
    public function token(): array
    {
        return [
            'id' => $this->id?->value,
            'title' => $this->title->value,
        ];
    }

    public function description(): ?string
    {
        return $this->description?->value;
    }

    public function timezone(): Timezone
    {
        return $this->timezone;
    }

    /**
     * Единственный набор правил расписания домена (learn_domains.rules).
     */
    public function rules(): ScheduleRules
    {
        return $this->rules;
    }

    /**
     * Последний рассчитанный отчёт о пересечениях (только для personal-домена).
     *
     * @return list<array<string, mixed>>|null null — расчёт ещё не выполнялся
     */
    public function conflicts(): ?array
    {
        return $this->conflicts;
    }

    public function scheduledDate(): ?DateTimeImmutable
    {
        return $this->scheduledDate;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function isPersonal(): bool
    {
        return $this->type->isPersonal();
    }

    public function isTeacherGroup(): bool
    {
        return $this->type->isTeacherGroup();
    }

    public function withId(LearnDomainId $id): self
    {
        return new self(
            $id,
            $this->userId,
            $this->type,
            $this->title,
            $this->description,
            $this->timezone,
            $this->rules,
            $this->conflicts,
            $this->scheduledDate,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * Заменить правила расписания домена. Доступно и для personal-домена:
     * владелец может настраивать правила своего личного домена (§2.3.4).
     */
    public function changeRules(ScheduleRules $rules, DateTimeImmutable $now): self
    {
        return $this->copy(rules: $rules, updatedAt: $now);
    }

    public function rename(DomainTitle $title, DateTimeImmutable $now): self
    {
        if ($title->equals($this->title)) {
            return $this;
        }

        return $this->copy(title: $title, updatedAt: $now);
    }

    public function changeDescription(DomainDescription $description, DateTimeImmutable $now): self
    {
        if ($this->description !== null && $description->equals($this->description)) {
            return $this;
        }
        if ($this->description === null && $description->value === null) {
            return $this;
        }

        return $this->copy(
            description: $description,
            descriptionIsSet: true,
            updatedAt: $now,
        );
    }

    public function changeTimezone(Timezone $timezone, DateTimeImmutable $now): self
    {
        if ($timezone->equals($this->timezone)) {
            return $this;
        }

        return $this->copy(timezone: $timezone, updatedAt: $now);
    }

    /**
     * Отметить последний полностью спланированный локальный день (UTC-момент).
     * Вызывает только дневной планировщик (этап 3).
     */
    public function markScheduledDate(DateTimeImmutable $scheduledDate): self
    {
        return $this->copy(
            scheduledDate: $scheduledDate,
            scheduledDateIsSet: true,
            updatedAt: $scheduledDate,
        );
    }

    /**
     * Запечь последний рассчитанный отчёт о пересечениях расписания.
     *
     * updated_at не меняет: запись conflicts не должна выглядеть как изменение
     * самого расписания для сканера изменений.
     *
     * @param list<array<string, mixed>>|null $conflicts
     */
    public function withConflicts(?array $conflicts): self
    {
        return $this->copy(
            conflicts: $conflicts,
            conflictsIsSet: true,
        );
    }

    /**
     * То же, что withConflicts(), но с явным updated_at — для админских
     * сценариев/тестов.
     *
     * @param list<array<string, mixed>>|null $conflicts
     */
    public function changeConflicts(?array $conflicts, DateTimeImmutable $now): self
    {
        return $this->copy(
            conflicts: $conflicts,
            conflictsIsSet: true,
            updatedAt: $now,
        );
    }

    public function equals(self $other): bool
    {
        return $this->id !== null
            && $other->id !== null
            && $this->id->equals($other->id);
    }

    private function copy(
        ?DomainTitle $title = null,
        ?DomainDescription $description = null,
        bool $descriptionIsSet = false,
        ?Timezone $timezone = null,
        ?ScheduleRules $rules = null,
        ?array $conflicts = null,
        bool $conflictsIsSet = false,
        ?DateTimeImmutable $scheduledDate = null,
        bool $scheduledDateIsSet = false,
        ?DateTimeImmutable $updatedAt = null,
    ): self {
        return new self(
            $this->id,
            $this->userId,
            $this->type,
            $title ?? $this->title,
            $descriptionIsSet ? $description : $this->description,
            $timezone ?? $this->timezone,
            $rules ?? $this->rules,
            $conflictsIsSet ? $conflicts : $this->conflicts,
            $scheduledDateIsSet ? $scheduledDate : $this->scheduledDate,
            $this->createdAt,
            $updatedAt ?? $this->updatedAt,
        );
    }
}
