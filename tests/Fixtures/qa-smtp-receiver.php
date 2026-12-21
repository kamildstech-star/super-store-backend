<?php

// Isolated one-message SMTP inbox for CI. Loopback only; no relay and no external delivery.
if (PHP_SAPI !== 'cli' || count($argv) !== 2) exit(2);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (! $server) exit(2);
fwrite(STDOUT, substr(strrchr(stream_socket_get_name($server, false), ':'), 1)."\n");
fflush(STDOUT);
$connection = stream_socket_accept($server, 20);
if (! $connection) exit(3);
stream_set_timeout($connection, 8);
fwrite($connection, "220 localhost QA SMTP\r\n");
$recipient = '';
while (($input = fgets($connection)) !== false) {
    if (preg_match('/\A(?:EHLO|HELO)\s/i', $input)) {
        fwrite($connection, "250 localhost\r\n");
    } elseif (preg_match('/\ARCPT TO:<([^>]+)>/i', $input, $match)) {
        $recipient = $match[1];
        fwrite($connection, "250 OK\r\n");
    } elseif (strtoupper(trim($input)) === 'DATA') {
        fwrite($connection, "354 Start mail input\r\n");
        $message = '';
        $finished = false;
        while (($line = fgets($connection)) !== false) {
            if (rtrim($line, "\r\n") === '.') {
                $finished = true;
                break;
            }
            $message .= str_starts_with($line, '..') ? substr($line, 1) : $line;
            if (strlen($message) > 1000000) exit(4);
        }
        if (! $finished || $recipient === '') exit(4);
        if (file_put_contents($argv[1], 'RECIPIENT:'.$recipient."\n".$message, LOCK_EX) === false) exit(5);
        fwrite($connection, "250 Message accepted\r\n");
    } elseif (strtoupper(trim($input)) === 'QUIT') {
        fwrite($connection, "221 Goodbye\r\n");
        break;
    } else {
        fwrite($connection, "250 OK\r\n");
    }
}
fclose($connection);
fclose($server);
