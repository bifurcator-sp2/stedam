<?php

declare(strict_types=1);

use App\Application\LearningDomains\Actions\GetPersonalDomainAction;
use App\Domain\LearningDomains\Exceptions\DomainAccessDenied;
use App\Domain\LearningDomains\ValueObjects\UserId;
use Tests\Support\DomainScene;

it('владелец читает свой personal-домен', function () {
    $scene = new DomainScene();
    $domain = $scene->addPersonalDomain(1);

    $result = (new GetPersonalDomainAction($scene->domains, $scene->access))
        ->execute(new UserId(1), new UserId(1));

    expect($result?->id()->value)->toBe($domain->id()->value);
});

it('родитель читает personal-домен ребёнка', function () {
    $scene = new DomainScene();
    $scene->access->parents = [1 => [30]];
    $domain = $scene->addPersonalDomain(1);

    $result = (new GetPersonalDomainAction($scene->domains, $scene->access))
        ->execute(new UserId(30), new UserId(1));

    expect($result?->id()->value)->toBe($domain->id()->value);
});

it('посторонний не читает personal-домен', function () {
    $scene = new DomainScene();
    $scene->addPersonalDomain(1);

    expect(fn () => (new GetPersonalDomainAction($scene->domains, $scene->access))
        ->execute(new UserId(99), new UserId(1)))
        ->toThrow(DomainAccessDenied::class);
});

it('возвращает null, если personal-домен ещё не создан', function () {
    $scene = new DomainScene();

    $result = (new GetPersonalDomainAction($scene->domains, $scene->access))
        ->execute(new UserId(1), new UserId(1));

    expect($result)->toBeNull();
});
