<?php

// Test-only SMTP server: php smtp-stub.php <directory> [certificate.pem]. Rejects recipients while <directory>/reject exists.
// With a certificate it speaks TLS from the first byte, as port 465 does.
$directory = $argv[1];
$context = stream_context_create(isset($argv[2]) ? ['ssl' => ['local_cert' => $argv[2]]] : []);
$scheme = isset($argv[2]) ? 'tls' : 'tcp';
$server = stream_socket_server("$scheme://127.0.0.1:0", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
file_put_contents("$directory/port", parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT));
while ($client = stream_socket_accept($server, 120)) {
    fwrite($client, "220 localhost test SMTP\r\n");
    while (($line = fgets($client)) !== false) {
        $verb = strtoupper(substr($line, 0, 4));
        if ($verb === 'EHLO' || $verb === 'HELO') {
            fwrite($client, "250 localhost\r\n");
        } elseif ($verb === 'MAIL' || $verb === 'RCPT') {
            file_put_contents("$directory/envelope", $line, FILE_APPEND);
            fwrite($client, file_exists("$directory/reject") ? "550 rejected for test\r\n" : "250 OK\r\n");
        } elseif ($verb === 'DATA') {
            fwrite($client, "354 Send message\r\n");
            $body = '';
            while (($part = fgets($client)) !== false && rtrim($part, "\r\n") !== '.') {
                $body .= $part;
            }
            file_put_contents("$directory/message", $body);
            fwrite($client, "250 accepted\r\n");
        } elseif ($verb === 'QUIT') {
            fwrite($client, "221 bye\r\n");
            break;
        } else {
            fwrite($client, "250 OK\r\n");
        }
    }
    fclose($client);
}
