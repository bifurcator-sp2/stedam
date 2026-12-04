<?php

declare(strict_types=1);

use App\Domain\Learn\Exceptions\InvalidAnswers;
use App\Domain\Learn\ValueObjects\LearnAnswers;

it('holds stroke answer blocks as-is', function () {
    $answers = LearnAnswers::fromArray([
        ['index' => 2, 'strokes' => [['points' => []]]],
        ['index' => 1, 'strokes' => [['points' => []]]],
    ]);

    // Блоки не сортируются и не переупаковываются — как пришли.
    expect($answers->toArray())->toBe([
        ['index' => 2, 'strokes' => [['points' => []]]],
        ['index' => 1, 'strokes' => [['points' => []]]],
    ])->and($answers->isEmpty())->toBeFalse();
});

it('exposes answered task indices', function () {
    $answers = LearnAnswers::fromArray([
        ['index' => 3, 'strokes' => []],
        ['strokes' => []],
        ['index' => 1, 'strokes' => []],
    ]);

    expect($answers->indices())->toBe([3, 1]);
});

it('can be empty', function () {
    expect(LearnAnswers::empty()->isEmpty())->toBeTrue()
        ->and(LearnAnswers::fromArray([]))->isEmpty()->toBeTrue();
});

it('drops non-array entries', function () {
    $answers = LearnAnswers::fromArray([
        'q1' => 'a1',
        ['index' => 2, 'strokes' => []],
        42,
    ]);

    expect($answers->toArray())->toBe([
        ['index' => 2, 'strokes' => []],
    ]);
});

it('rejects duplicate index', function () {
    expect(fn () => LearnAnswers::fromArray([
        ['index' => 1, 'strokes' => []],
        ['index' => 1, 'strokes' => []],
    ]))->toThrow(InvalidAnswers::class);
});

it('does not expose mutable internal storage', function () {
    $answers = LearnAnswers::fromArray([['index' => 1, 'strokes' => []]]);

    // $items — private: снаружи доступ только через items()/toArray().
    expect(property_exists($answers, 'items'))->toBeTrue()
        ->and((new ReflectionProperty(LearnAnswers::class, 'items'))->isPrivate())->toBeTrue();
});

it('compares by value', function () {
    $a = LearnAnswers::fromArray([['index' => 1, 'strokes' => []]]);
    $b = LearnAnswers::fromArray([['index' => 1, 'strokes' => []]]);
    $c = LearnAnswers::fromArray([['index' => 1, 'strokes' => [['points' => [[0, 0]]]]]]);

    expect($a->equals($b))->toBeTrue()
        ->and($a->equals($c))->toBeFalse();
});
