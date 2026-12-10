<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CredentialEmailTest extends TestCase
{
    public function test_delivery_reports_real_smtp_acceptance_and_rejection_without_storing_secrets(): void
    {
        $directory = sys_get_temp_dir().'/gympark-smtp-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $stub = proc_open([PHP_BINARY, __DIR__.'/../Support/smtp-stub.php', $directory], [], $pipes);
        try {
            for ($i = 0; $i < 100 && ! is_file("$directory/port"); $i++) {
                usleep(50000);
            }
            config(['mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => (int) file_get_contents("$directory/port"),
                'mail.mailers.smtp.require_tls' => false, 'mail.mailers.smtp.auto_tls' => false,
                'mail.from.address' => 'club@test.local', 'gym.public_url' => 'http://localhost:5190']);
            Mail::purge('smtp');
            $admin = $this->admin();
            $created = $admin->post('members', ['email' => 'recipient@test.local', 'firstName' => 'Hédi', 'username' => 'recipient'])->assertSuccessful()->json();
            [$id, $temporary] = [$created['account']['id'], $created['temporaryPassword']];

            $sent = $admin->post("members/$id/send-credentials", ['temporaryPassword' => $temporary])->assertOk();
            $this->assertStringContainsString('serveur SMTP', $sent->json('message'));
            $this->assertStringContainsString('recipient@test.local', file_get_contents("$directory/envelope"));
            $message = quoted_printable_decode(file_get_contents("$directory/message"));
            $this->assertStringContainsString('Subject:', $message);
            $this->assertStringContainsString($temporary, $message);
            $this->assertStringContainsString('http://localhost:5190/connexion', $message);

            touch("$directory/reject");
            Mail::purge('smtp');
            $admin->post("members/$id/send-credentials", ['temporaryPassword' => $temporary])->assertStatus(502);
            $audit = $admin->get('spinning/audit')->getContent();
            $this->assertStringNotContainsString($temporary, $audit);
            $this->assertStringContainsString('CredentialsEmailAccepted', $audit);
            $admin->post("members/$id/reset-password")->assertSuccessful();
            $admin->post("members/$id/send-credentials", ['temporaryPassword' => $temporary])->assertStatus(409);
        } finally {
            proc_terminate($stub);
            proc_close($stub);
            array_map('unlink', glob("$directory/*"));
            rmdir($directory);
        }
    }
}
