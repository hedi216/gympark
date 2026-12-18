<?php

namespace Database\Seeders;

use App\Services\BootstrapService;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Only the first administrator, from the environment. No sample business data. */
    public function run(BootstrapService $bootstrap): void
    {
        $bootstrap->initialize();
    }
}
