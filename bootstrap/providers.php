<?php

use App\Providers\AppServiceProvider;
use App\Providers\CourseServiceProvider;
use App\Providers\Filament\StedamPanelProvider;
use App\Providers\HealthServiceProvider;
use App\Providers\LearningDomainsServiceProvider;
use App\Providers\RequestedActionServiceProvider;
use App\Providers\SchedulingServiceProvider;
use App\Providers\TestGeneratorServiceProvider;
use App\Providers\WebPushServiceProvider;

return [
    AppServiceProvider::class,
    CourseServiceProvider::class,
    LearningDomainsServiceProvider::class,
    SchedulingServiceProvider::class,
    StedamPanelProvider::class,
    HealthServiceProvider::class,
    RequestedActionServiceProvider::class,
    TestGeneratorServiceProvider::class,
    WebPushServiceProvider::class,
];
