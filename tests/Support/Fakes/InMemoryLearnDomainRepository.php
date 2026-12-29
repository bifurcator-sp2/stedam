<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\Exceptions\DuplicateDomain;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use DateTimeImmutable;

/**
 * Репозиторий доменов в памяти для тестов Application-слоя.
 */
final class InMemoryLearnDomainRepository implements LearnDomainRepositoryInterface
{
    /** @var array<int, LearnDomain> */
    public array $domains = [];

    /** @var array<int, true> id домена => есть планы */
    public array $withPlaneSchedules = [];

    public int $nextId = 1;

    public int $saveCalls = 0;

    public int $deleteCalls = 0;

    /**
     * Тест гонки: первый поиск personal-домена притворяется «не нашёл»,
     * после чего save упирается в дубль.
     */
    public bool $hidePersonalOnNextFind = false;

    public function add(LearnDomain $domain): LearnDomain
    {
        $saved = $domain->id() === null
            ? $domain->withId(new LearnDomainId($this->nextId++))
            : $domain;

        $this->domains[$saved->id()->value] = $saved;

        return $saved;
    }

    public function findById(LearnDomainId $id): ?LearnDomain
    {
        return $this->domains[$id->value] ?? null;
    }

    public function findPersonalByUser(UserId $userId): ?LearnDomain
    {
        if ($this->hidePersonalOnNextFind) {
            $this->hidePersonalOnNextFind = false;

            return null;
        }

        return $this->findByOwnerAndType($userId, DomainType::Personal);
    }

    public function findTeacherGroupByUser(UserId $userId): ?LearnDomain
    {
        return $this->findByOwnerAndType($userId, DomainType::GroupTeacher);
    }

    public function listDueForDailyPlanning(DateTimeImmutable $now): array
    {
        $due = array_values(array_filter(
            $this->domains,
            static function (LearnDomain $domain) use ($now): bool {
                $marker = $domain->scheduledDate();

                if ($marker === null) {
                    return true;
                }

                $timezone = $domain->timezone()->toDateTimeZone();

                return LocalDate::fromDateTime($marker, $timezone)
                    ->isBefore(LocalDate::fromDateTime($now, $timezone));
            },
        ));

        usort($due, static fn (LearnDomain $a, LearnDomain $b): int => $a->id()->value <=> $b->id()->value);

        return $due;
    }

    public function listUpdatedSince(DateTimeImmutable $since): array
    {
        $domains = array_values(array_filter(
            $this->domains,
            static fn (LearnDomain $domain): bool =>
                $domain->updatedAt()->getTimestamp() > $since->getTimestamp(),
        ));

        usort($domains, static fn (LearnDomain $a, LearnDomain $b): int =>
            $a->id()?->value <=> $b->id()?->value
        );

        return $domains;
    }

    public function lockById(LearnDomainId $id): ?LearnDomain
    {
        return $this->findById($id);
    }

    public function save(LearnDomain $domain): LearnDomain
    {
        $this->saveCalls++;

        if ($domain->id() === null) {
            $existing = $this->findByOwnerAndType($domain->userId(), $domain->type());
            if ($existing !== null) {
                throw DuplicateDomain::forOwner($domain->userId()->value, $domain->type()->value);
            }

            return $this->add($domain);
        }

        if (!isset($this->domains[$domain->id()->value])) {
            throw LearnDomainNotFound::withId($domain->id()->value);
        }

        $this->domains[$domain->id()->value] = $domain;

        return $domain;
    }

    public function saveConflicts(LearnDomain $domain): LearnDomain
    {
        $id = $domain->id();

        if ($id === null || !isset($this->domains[$id->value])) {
            throw LearnDomainNotFound::withId($id?->value ?? 0);
        }

        $updated = $this->domains[$id->value]->withConflicts($domain->conflicts());
        $this->domains[$id->value] = $updated;

        return $updated;
    }

    public function delete(LearnDomainId $id): void
    {
        $this->deleteCalls++;
        unset($this->domains[$id->value]);
    }

    public function hasPlaneSchedules(LearnDomainId $id): bool
    {
        return isset($this->withPlaneSchedules[$id->value]);
    }

    public function paginateGroupDomains(
        bool $all,
        array $ownerIds,
        array $enrolledDomainIds,
        ?string $search,
        int $page,
        int $perPage,
    ): PaginatedResult {
        $term = $search === null ? '' : mb_strtolower(trim($search));

        $items = array_values(array_filter(
            $this->domains,
            static function (LearnDomain $domain) use ($all, $ownerIds, $enrolledDomainIds, $term): bool {
                if (!$domain->type()->isGroup()) {
                    return false;
                }

                if (!$all) {
                    $visible = in_array($domain->userId()->value, $ownerIds, true)
                        || in_array($domain->id()?->value, $enrolledDomainIds, true);

                    if (!$visible) {
                        return false;
                    }
                }

                if ($term !== '') {
                    $haystack = mb_strtolower(
                        $domain->title()->value . ' ' . ($domain->description() ?? ''),
                    );

                    if (!str_contains($haystack, $term)) {
                        return false;
                    }
                }

                return true;
            },
        ));

        usort($items, static fn (LearnDomain $a, LearnDomain $b): int => $a->id()->value <=> $b->id()->value);

        $total = count($items);
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);

        return new PaginatedResult($slice, $total, $page, $perPage);
    }

    private function findByOwnerAndType(UserId $userId, DomainType $type): ?LearnDomain
    {
        foreach ($this->domains as $domain) {
            if ($domain->userId()->value === $userId->value && $domain->type() === $type) {
                return $domain;
            }
        }

        return null;
    }
}
