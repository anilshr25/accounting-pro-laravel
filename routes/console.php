<?php

use App\Services\BusinessApplicationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('business:recover-stalled', function (BusinessApplicationService $service) {
    $service->recoverStalled();
})->purpose('Recover interrupted business approvals')->everyFiveMinutes()->withoutOverlapping(10);
