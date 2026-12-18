<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/** production.env completes the server's own settings and never replaces them. Boots the application in clean processes. */
class ProductionSettingsTest extends TestCase
{
    private function settings(array $environment): array
    {
        $code = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            echo json_encode([config("app.env"), config("database.default"), config("database.connections.mysql.database"),
                config("database.connections.mysql.username"), config("database.connections.mysql.password"),
                config("mail.mailers.smtp.scheme"), config("mail.mailers.smtp.port"), config("gym.origins")]);';
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $environment + ['PATH' => (string) getenv('PATH')]);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        proc_close($process);

        return json_decode($output, true) ?? $this->fail($output);
    }

    public function test_versioned_settings_apply_and_server_values_win(): void
    {
        if (is_file(dirname(__DIR__, 2).'/.env')) {
            $this->markTestSkipped('A local .env would take precedence.');
        }
        [$env, $driver, $database, $user, $password, $scheme, $port, $origins] = $this->settings(['DB_PASSWORD' => 'server secret', 'DB_USERNAME' => 'override']);
        $this->assertSame(['production', 'mysql', 'gymparkt_gymparkt_gympark'], [$env, $driver, $database]);
        $this->assertSame(['override', 'server secret'], [$user, $password]);
        $this->assertSame(['smtps', '465', ['https://app.gympark.tn']], [$scheme, (string) $port, $origins]);

        [$env, , $database] = $this->settings(['APP_ENV' => 'local']);
        $this->assertSame('local', $env);
        $this->assertNotSame('gymparkt_gymparkt_gympark', $database);
    }
}
