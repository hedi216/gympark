<?php

use App\Services\BillingScheduler;
use App\Services\BootstrapService;
use App\Services\CourseService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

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

// Diagnoses a server (also usable as a one-off cron job). Reads only; never prints a secret or sends an e-mail.
Artisan::command('gym:check', function () {
    $failures = 0;
    $report = function (bool $ok, string $label) use (&$failures) {
        $failures += $ok ? 0 : 1;
        $this->line(($ok ? 'OK    ' : 'ERROR ').$label);
    };
    $report(version_compare(PHP_VERSION, '8.3', '>='), 'PHP '.PHP_VERSION.' ('.PHP_BINARY.')');
    foreach (['ctype', 'dom', 'fileinfo', 'filter', 'hash', 'iconv', 'json', 'libxml', 'mbstring', 'openssl', 'pcre', 'pdo_mysql', 'session', 'tokenizer'] as $extension) {
        if (! extension_loaded($extension)) {
            $report(false, "PHP extension missing: $extension");
        }
    }
    foreach (['APP_KEY' => config('app.key'), 'GYMPARK_JWT_KEY' => config('gym.jwt_key'),
        'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'),
        'MAIL_PASSWORD' => config('mail.mailers.smtp.password')] as $name => $value) {
        $report((string) $value !== '', "$name is set");
    }
    foreach ([storage_path('logs'), storage_path('framework/cache/data'), base_path('bootstrap/cache')] as $directory) {
        $report(is_writable($directory), "Writable: $directory");
    }
    try {
        $version = DB::selectOne('SELECT VERSION() AS v')->v;
        $report(true, "Database reached: $version");
        $this->line('      Tables present: '.count(DB::select('SHOW TABLES')));
    } catch (Throwable $e) {
        $report(false, 'Database: '.($e->getPrevious() ?? $e)->getMessage());
    }
    $host = (string) config('mail.mailers.smtp.host');
    if ($host !== '') {
        $port = (int) config('mail.mailers.smtp.port');
        $prefix = config('mail.mailers.smtp.scheme') === 'smtps' ? 'tls' : 'tcp';
        $socket = @stream_socket_client("$prefix://$host:$port", $code, $error, 10);
        $report($socket !== false, "Mail server $host:$port ".($socket === false ? "unreachable ($error)" : 'reached'));
    }

    return $failures === 0 ? 0 : 1;
})->purpose('Check PHP, secrets, folders, database and mail server of this installation');

// Provider module: reminders, suspensions, renewals and retries. The permanent Cron job (see docs/SUPER_ADMIN.md).
Artisan::command('gym:billing-run', function (BillingScheduler $scheduler) {
    $summary = $scheduler->run();
    $this->line(json_encode($summary, JSON_UNESCAPED_UNICODE));
})->purpose('Evaluate dues, queue and send reminders, apply due suspensions, renew yearly dues');

// Creates the provider account, or with --reset re-arms its password. Reads the password from the environment
// (GYMPARK_SUPER_ADMIN_TEMP_PASSWORD) or, in a terminal, from a hidden prompt: it is never an argument and never printed.
Artisan::command('gym:super-admin {email : Dedicated e-mail address of the Super Admin} {--reset : Set a new temporary password for the existing Super Admin}', function (BootstrapService $bootstrap) {
    $password = (string) config('gym.super_admin_password');
    if ($password === '') {
        $password = (string) $this->secret('Temporary password (12+ characters, upper, lower, digit, symbol)');
    }
    try {
        $result = $bootstrap->superAdministrator((string) $this->argument('email'), $password, (bool) $this->option('reset'));
    } catch (RuntimeException|\App\Support\ApiException $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info($result === 'created' ? 'Super Admin created. The password must be changed at the first sign-in.' : 'Password re-armed. It must be changed at the next sign-in.');
})->purpose('Create or recover the provider (Super Admin) account');
