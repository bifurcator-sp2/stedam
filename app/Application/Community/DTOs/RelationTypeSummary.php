<?php

declare(strict_types=1);

namespace App\Application\Community\DTOs;

/**
 * Строка списка связей текущего пользователя — один функциональный взгляд.
 *
 *   - relation    — значение для GET /users?relation=... (RelationView::value),
 *                   например `studentsOfTeacher`;
 *   - label       — заголовок раздела профиля: «Ученики», «Мои методисты»…;
 *   - description — пояснение: кого видит пользователь в этом разделе;
 *   - count       — сколько человек в разделе (0, если роли участия нет);
 *   - available   — есть ли хотя бы одна связь (count > 0);
 *   - counterpart_role — роль человека на другом конце связи.
 */
final readonly class RelationTypeSummary
{
    public function __construct(
        public string $relation,
        public string $label,
        public string $description,
        public int $count,
        public bool $available,
        public string $counterpartRole,
    ) {}

    /**
     * @return array{
     *     relation: string,
     *     label: string,
     *     description: string,
     *     count: int,
     *     available: bool,
     *     counterpart_role: string
     * }
     */
    public function toArray(): array
    {
        return [
            'relation' => $this->relation,
            'label' => $this->label,
            'description' => $this->description,
            'count' => $this->count,
            'available' => $this->available,
            'counterpart_role' => $this->counterpartRole,
        ];
    }
}
