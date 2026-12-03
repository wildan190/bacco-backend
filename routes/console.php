<?php

use App\Jobs\PushStagedPhotosJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Gradually forward locally staged photos to object storage (≈5 files/minute).
Schedule::job(new PushStagedPhotosJob)
    ->everyMinute()
    ->withoutOverlapping(10);
