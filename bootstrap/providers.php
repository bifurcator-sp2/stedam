<?php

use App\Providers\AiServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\CourseImportServiceProvider;
use App\Providers\CourseServiceProvider;
use App\Providers\CurrencyServiceProvider;
use App\Providers\Filament\StedamPanelProvider;
use App\Providers\HealthServiceProvider;
use App\Providers\LearningDomainsServiceProvider;
use App\Providers\RequestedActionServiceProvider;
use App\Providers\SchedulingServiceProvider;
use App\Providers\TestGeneratorServiceProvider;
use App\Providers\WebPushServiceProvider;

return [
    AppServiceProvider::class,
    AiServiceProvider::class,
    CurrencyServiceProvider::class,
    CourseServiceProvider::class,
    CourseImportServiceProvider::class,
    LearningDomainsServiceProvider::class,
    SchedulingServiceProvider::class,
    StedamPanelProvider::class,
    HealthServiceProvider::class,
    RequestedActionServiceProvider::class,
    TestGeneratorServiceProvider::class,
    WebPushServiceProvider::class,
];
