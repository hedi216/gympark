<?php

// Test-only SMTP server: php smtp-stub.php <directory>. Rejects recipients while <directory>/reject exists.
$directory = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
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
