<?php

declare(strict_types=1);

namespace App\Application\CourseImportHarness\DTO;

final readonly class HarnessPageResult
{
    /**
     * @param  list<HarnessAsset>  $assets
     * @param  list<string>  $warnings
     */
    public function __construct(
        public bool $isTitlePage,
        public array $assets,
        public array $warnings = [],
    ) {}
}
