<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\Enums;

/**
 * Тип домена обучения (docs/scheduler.md §2.2, §2.3.1).
 *
 * Устаревшие значения §1 (`personal.teacher`, `personal.single`, `group`)
 * не поддерживаются: используем только перечисленные ниже.
 */
enum DomainType: string
{
    case Personal = 'personal';
    case GroupTeacher = 'group.teacher';
    case GroupOrganization = 'group.organization';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $case): string => $case->value,
            self::cases(),
        );
    }

    public function isPersonal(): bool
    {
        return $this === self::Personal;
    }

    public function isGroup(): bool
    {
        return !$this->isPersonal();
    }

    public function isTeacherGroup(): bool
    {
        return $this === self::GroupTeacher;
    }

    public function isOrganizationGroup(): bool
    {
        return $this === self::GroupOrganization;
    }

    /**
     * Может ли владелец редактировать поля домена (title/description/timezone).
     * Personal-домен тоже доступен владельцу для редактирования этих полей;
     * запрет касается только удаления personal-домена.
     */
    public function isEditableByOwner(): bool
    {
        return true;
    }
}
