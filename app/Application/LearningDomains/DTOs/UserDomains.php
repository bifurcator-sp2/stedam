<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\DTOs;

use App\Domain\LearningDomains\Entities\LearnDomain;

/**
 * Домены, к которым относится пользователь.
 *
 * personal всегда заполнен; teacher — только у пользователя с ролью teacher;
 * enrolled — домены активных планов, на которые он записан.
 */
final readonly class UserDomains
{
    /**
     * @param list<LearnDomain> $enrolled
     * @param array<int, string> $enrolledTitles id домена => отображаемое название
     */
    public function __construct(
        public LearnDomain $personal,
        public ?LearnDomain $teacher,
        public array $enrolled,
        public array $enrolledTitles = [],
    ) {}

    /**
     * Название для ответа: у домена из enrolled оно может быть подменено
     * данными профиля преподавателя (ФИО, город, страна).
     */
    public function titleFor(LearnDomain $domain): string
    {
        $id = $domain->id()?->value;

        if ($id !== null && array_key_exists($id, $this->enrolledTitles)) {
            return $this->enrolledTitles[$id];
        }

        return $domain->title()->value;
    }
}
