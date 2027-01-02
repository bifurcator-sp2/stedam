<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Ports;

use App\Domain\CourseImport\Entities\CourseImport;

interface CourseImportRepositoryInterface
{
    public function find(int $userId, string $importId): ?CourseImport;

    /**
     * @return list<CourseImport>
     */
    public function listForUser(int $userId): array;

    public function create(CourseImport $import): void;

    public function save(CourseImport $import): void;

    /**
     * Атомарно читает, меняет и сохраняет манифест под блокировкой.
     *
     * @param  callable(CourseImport): CourseImport  $mutator
     */
    public function update(int $userId, string $importId, callable $mutator): CourseImport;

    public function delete(int $userId, string $importId): void;
}
