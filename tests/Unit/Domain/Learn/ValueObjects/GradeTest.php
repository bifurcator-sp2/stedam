<?php

declare(strict_types=1);

use App\Domain\Learn\Exceptions\InvalidGrade;
use App\Domain\Learn\ValueObjects\Grade;

it('accepts values in range 0..1', function (float $value) {
    expect((new Grade($value))->value)->toBe($value);
})->with([0.0, 0.5, 0.85, 0.9999, 1.0]);

it('rejects out-of-range values', function (float $invalid) {
    expect(fn () => new Grade($invalid))->toThrow(InvalidGrade::class);
})->with([-0.01, -1.0, 1.01, 100.0]);

it('compares by value with float tolerance', function () {
    expect((new Grade(0.85))->equals(new Grade(0.85)))->toBeTrue()
        ->and((new Grade(0.85))->equals(new Grade(0.850001)))->toBeTrue()
        ->and((new Grade(0.85))->equals(new Grade(0.86)))->toBeFalse();
});

it('formats as string with 2 decimals', function () {
    expect((string) new Grade(0.855))->toBe('0.86')
        ->and((string) new Grade(1.0))->toBe('1.00');
});
