<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Audit retention: archive rows past the configured age to a file, then remove them (needs `schedule:work`
// in the container; see docker/supervisord.conf).
Schedule::command('audit:archive')->dailyAt('02:30')->withoutOverlapping();
