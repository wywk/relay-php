<?php

declare(strict_types=1);

/**
 * Minimal concurrent HTTP server used to prove that CurlTransport::sendAsync()
 * really overlaps transfers.
 *
 * PHP's built-in server is single threaded (unless PHP_CLI_SERVER_WORKERS is
 * set, which forks children that are awkward to clean up), so it cannot show
 * concurrency. This script instead:
 *
 *   1. binds an ephemeral port and prints "READY <port>" on stdout
 *   2. accepts N connections *before* answering any of them
 *   3. waits one single delay, then answers every connection at once
 *
 * A serial client therefore deadlocks on step 2 (its second connection only
 * opens after the first response), while a concurrent client completes in one
 * delay. The client's own timeout turns the deadlock into a test failure
 * instead of a hang.
 *
 * Usage: php concurrent-server.php <delay-ms> <connections>
 */

$delayMs = (int) ($argv[1] ?? 300);
$expected = max(1, (int) ($argv[2] ?? 2));

$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

if ($server === false) {
    fwrite(STDERR, 'bind failed: '.$errstr."\n");
    exit(1);
}

$name = (string) stream_socket_get_name($server, false);
$port = (int) substr($name, strrpos($name, ':') + 1);
fwrite(STDOUT, 'READY '.$port."\n");
fflush(STDOUT);

stream_set_blocking($server, false);

$clients = [];
$deadline = microtime(true) + 10.0;

// ---- 1. accept every connection before responding to any ------------------
while (count($clients) < $expected && microtime(true) < $deadline) {
    $read = [$server];
    $write = null;
    $except = null;

    if (@stream_select($read, $write, $except, 0, 100000) < 1) {
        continue;
    }

    $client = @stream_socket_accept($server, 0);

    if ($client === false) {
        continue;
    }

    stream_set_blocking($client, false);
    $clients[] = ['socket' => $client, 'index' => count($clients)];
}

if (count($clients) < $expected) {
    fwrite(STDERR, 'only '.count($clients).' of '.$expected." connections arrived\n");
    exit(2);
}

// ---- 2. drain whatever the clients sent, then one shared delay ------------
foreach ($clients as $client) {
    while (true) {
        $chunk = @fread($client['socket'], 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
    }
}

usleep($delayMs * 1000);

// ---- 3. answer all of them at once ---------------------------------------
foreach ($clients as $client) {
    $body = json_encode([
        'accepted' => $client['index'],
        'answered_at' => microtime(true),
    ]);
    $response = "HTTP/1.1 200 OK\r\n"
        ."Content-Type: application/json\r\n"
        .'Content-Length: '.strlen($body)."\r\n"
        ."Connection: close\r\n\r\n"
        .$body;

    @fwrite($client['socket'], $response);
    @fclose($client['socket']);
}

@fclose($server);
exit(0);
