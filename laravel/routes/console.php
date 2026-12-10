<?php

use App\Services\BootstrapService;
use App\Services\CourseService;
use Illuminate\Support\Facades\Artisan;

// Replaces the start-up work of the former always-running API (run once after each deployment).
Artisan::command('gym:install', function (BootstrapService $bootstrap, CourseService $courses) {
    $this->call('migrate', ['--force' => true]);
    $imported = $bootstrap->initialize();
    $courses->ensureHorizon();
    if ($imported > 0) {
        $this->info("Imported $imported legacy account identities. Member accounts require staff password reset.");
    }
    $this->info('Gym Park is initialized.');
})->purpose('Apply migrations, create the first administrator and extend the schedule');

// Replaces the six-hourly background worker: schedule it with a cPanel cron job.
Artisan::command('gym:extend-schedule', function (CourseService $courses) {
    $courses->ensureHorizon();
})->purpose('Materialize recurring course sessions for the next 84 days');
