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
            $created = $admin->post('members', ['email' => 'recipient@test.local', 'firstName' => 'Hédi', 'username' => 'gym.recipient'])->assertSuccessful()->json();
            [$id, $temporary] = [$created['account']['id'], $created['temporaryPassword']];

            $sent = $admin->post("members/$id/send-credentials", ['temporaryPassword' => $temporary])->assertOk();
            $this->assertStringContainsString('serveur SMTP', $sent->json('message'));
            $this->assertStringContainsString('recipient@test.local', file_get_contents("$directory/envelope"));
            $message = quoted_printable_decode(file_get_contents("$directory/message"));
            $this->assertStringContainsString('Subject:', $message);
            $this->assertStringContainsString($temporary, $message);
            $this->assertStringContainsString('http://localhost:5190/connexion', $message);
            // A branded HTML version and its plain text alternative carry the same access details.
            $this->assertStringContainsString('multipart/alternative', $message);
            $this->assertStringContainsString('text/plain', $message);
            $this->assertStringContainsString('text/html', $message);
            $this->assertStringContainsString('http://localhost:5190/brand/gym-park-logo-dark.png', $message);
            $this->assertStringContainsString('Se connecter à Gym Park', $message);
            $this->assertStringContainsString('(heure de Tunis)', $message);
            $this->assertSame(2, substr_count($message, $temporary));

            touch("$directory/reject");
            Mail::purge('smtp');
            $admin->post("members/$id/send-credentials", ['temporaryPassword' => $temporary])->assertStatus(502);
            $audit = $admin->get('spinning/audit')->getContent();
            $this->assertStringNotContainsString($temporary, $audit);
            $this->assertStringContainsString('CredentialsEmailAccepted', $audit);
            $admin->post("members/$id/change-password", ['newPassword' => 'GymPark-SetByAdmin-2026!'])->assertSuccessful();
            $admin->post("members/$id/send-credentials", ['temporaryPassword' => $temporary])->assertStatus(409);
        } finally {
            proc_terminate($stub);
            proc_close($stub);
            array_map('unlink', glob("$directory/*"));
            rmdir($directory);
        }
    }

    public function test_implicit_tls_as_on_port_465_delivers_the_message(): void
    {
        $directory = sys_get_temp_dir().'/gympark-smtps-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 1);
        openssl_x509_export($certificate, $public);
        openssl_pkey_export($key, $private);
        file_put_contents("$directory/certificate.pem", $public.$private);
        $stub = proc_open([PHP_BINARY, __DIR__.'/../Support/smtp-stub.php', $directory, "$directory/certificate.pem"], [], $pipes);
        try {
            for ($i = 0; $i < 100 && ! is_file("$directory/port"); $i++) {
                usleep(50000);
            }
            // The self-signed certificate of this test is the only reason to skip verification.
            config(['mail.mailers.smtp.scheme' => 'smtps', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => (int) file_get_contents("$directory/port"),
                'mail.mailers.smtp.require_tls' => true, 'mail.mailers.smtp.verify_peer' => false,
                'mail.from.address' => 'no-reply@test.local', 'gym.public_url' => 'https://app.test.local']);
            Mail::purge('smtp');
            $admin = $this->admin();
            $created = $admin->post('members', ['email' => 'tls@test.local', 'username' => 'gym.tls'])->assertSuccessful()->json();
            $admin->post("members/{$created['account']['id']}/send-credentials", ['temporaryPassword' => $created['temporaryPassword']])->assertOk();
            $this->assertStringContainsString('https://app.test.local/connexion', quoted_printable_decode(file_get_contents("$directory/message")));
        } finally {
            proc_terminate($stub);
            proc_close($stub);
            array_map('unlink', glob("$directory/*"));
            rmdir($directory);
        }
    }
}
