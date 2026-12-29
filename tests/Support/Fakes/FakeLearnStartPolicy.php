<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Learn\Ports\LearnStartPolicyInterface;
use App\Domain\Learn\Entities\Learn;

final class FakeLearnStartPolicy implements LearnStartPolicyInterface
{
    /** @var list<Learn> */
    public array $checked = [];

    /** @var (callable(Learn): void)|null */
    public $assert = null;

    public function assertCanStart(Learn $learn): void
    {
        $this->checked[] = $learn;

        if ($this->assert !== null) {
            ($this->assert)($learn);
        }
    }
}
