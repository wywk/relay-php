<?php

declare(strict_types=1);

/**
 * Minimal single-process, event-loop MCP-over-HTTP fixture server.
 *
 * Unlike PHP's built-in web server (one request at a time unless
 * PHP_CLI_SERVER_WORKERS distributes connections unpredictably), this server
 * accepts many TCP connections and schedules delayed responses independently
 * with stream_select(). It lets the concurrency test prove that concurrent
 * curl_multi requests really overlap: three 250ms tools/call requests finish
 * in ~250ms when sent together, but take >= 750ms when sent sequentially.
 *
 * Start as: php tests/fixtures/mcp-event-server.php <port>
 */

$port = isset($argv[1]) ? (int) $argv[1] : 0;
if ($port <= 0) {
    fwrite(STDERR, "usage: php mcp-event-server.php <port>\n");
    exit(1);
}

$server = @stream_socket_server('tcp://127.0.0.1:'.$port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, 'listen failed: '.$errstr."\n");
    exit(1);
}
stream_set_blocking($server, false);

/**
 * @param array<string, mixed> $request
 * @return array{status: int, body: string, delay_ms: int}
 */
function relay_event_handle(array $request): array
{
    $method = $request['method'] ?? '';
    $id = $request['id'] ?? null;
    if ($id === null) {
        return ['status' => 202, 'body' => '', 'delay_ms' => 0];
    }

    if ($method === 'initialize') {
        $result = [
            'protocolVersion' => '2025-06-18',
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => ['name' => 'relay-event-fixture', 'version' => '1.0'],
        ];
    } elseif ($method === 'tools/list') {
        $result = ['tools' => [
            ['name' => 'echo', 'description' => 'Echo', 'inputSchema' => ['type' => 'object']],
            ['name' => 'fail', 'description' => 'Fail', 'inputSchema' => ['type' => 'object']],
        ]];
    } elseif ($method === 'tools/call') {
        $arguments = $request['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $delay = isset($arguments['delay_ms']) ? max(0, min(2000, (int) $arguments['delay_ms'])) : 0;
        $text = isset($arguments['value']) ? (string) $arguments['value'] : '';
        $name = $request['params']['name'] ?? '';
        if ($name === 'fail') {
            $result = ['content' => [['type' => 'text', 'text' => 'boom']], 'isError' => true];
        } else {
            $result = ['content' => [['type' => 'text', 'text' => $text]]];
        }

        return [
            'status' => 200,
            'body' => (string) json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]),
            'delay_ms' => $delay,
        ];
    } else {
        return [
            'status' => 200,
            'body' => (string) json_encode([
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => ['code' => -32601, 'message' => 'Method not found'],
            ]),
            'delay_ms' => 0,
        ];
    }

    return [
        'status' => 200,
        'body' => (string) json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]),
        'delay_ms' => 0,
    ];
}

/**
 * @return array{status: int, body: string, delay_ms: int}|null null until the request is complete
 */
function relay_event_extract(string &$buffer): ?array
{
    $headerEnd = strpos($buffer, "\r\n\r\n");
    if ($headerEnd === false) {
        return null;
    }
    $head = substr($buffer, 0, $headerEnd);
    $lines = explode("\r\n", $head);
    $contentLength = 0;
    foreach (array_slice($lines, 1) as $line) {
        if (stripos($line, 'Content-Length:') === 0) {
            $contentLength = (int) trim(substr($line, 15));
        }
    }
    $body = substr($buffer, $headerEnd + 4);
    if (strlen($body) < $contentLength) {
        return null;
    }
    $buffer = substr($buffer, $headerEnd + 4 + $contentLength);
    $payload = json_decode(substr($body, 0, $contentLength), true);
    if (! is_array($payload)) {
        return ['status' => 400, 'body' => '{"error":"bad json"}', 'delay_ms' => 0];
    }

    return relay_event_handle($payload);
}

function relay_event_response(int $status, string $body): string
{
    $reason = $status === 200 ? 'OK' : ($status === 202 ? 'Accepted' : 'Error');

    return 'HTTP/1.1 '.$status.' '.$reason."\r\n"
        ."Content-Type: application/json\r\n"
        .'Content-Length: '.strlen($body)."\r\n"
        ."Mcp-Session-Id: conc-sess\r\n"
        ."Connection: close\r\n\r\n"
        .$body;
}

/** @var array<int, array{sock: resource, buf: string, out: ?string, due: ?float, pending: ?array}> $clients */
$clients = [];
$stopAt = microtime(true) + 120.0;

while (microtime(true) < $stopAt) {
    $read = [$server];
    $nearest = null;
    $now = microtime(true);
    foreach ($clients as $client) {
        if ($client['out'] === null && $client['pending'] === null) {
            $read[] = $client['sock'];
        }
        if ($client['out'] === null && $client['pending'] !== null && $client['due'] !== null) {
            if ($nearest === null || $client['due'] < $nearest) {
                $nearest = $client['due'];
            }
        }
    }

    $wait = 0.05;
    if ($nearest !== null) {
        $wait = max(0.001, min(0.05, $nearest - $now));
    }
    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, 0, (int) round($wait * 1000000));
    if ($ready === false) {
        break;
    }

    if (in_array($server, $read, true)) {
        while (($sock = @stream_socket_accept($server, 0)) !== false) {
            stream_set_blocking($sock, false);
            $clients[(int) $sock] = ['sock' => $sock, 'buf' => '', 'out' => null, 'due' => null, 'pending' => null];
        }
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            continue;
        }
        $id = (int) $stream;
        if (! isset($clients[$id])) {
            continue;
        }
        $chunk = @fread($stream, 8192);
        if ($chunk === '' || $chunk === false) {
            if (feof($stream)) {
                @fclose($stream);
                unset($clients[$id]);
            }
            continue;
        }
        $clients[$id]['buf'] .= $chunk;
        while ($clients[$id]['pending'] === null) {
            $result = relay_event_extract($clients[$id]['buf']);
            if ($result === null) {
                break;
            }
            $clients[$id]['pending'] = $result;
            $clients[$id]['due'] = microtime(true) + $result['delay_ms'] / 1000.0;
        }
    }

    $now = microtime(true);
    foreach ($clients as $id => $client) {
        if ($client['out'] === null && $client['pending'] !== null && $client['due'] !== null && $now >= $client['due']) {
            $clients[$id]['out'] = relay_event_response($client['pending']['status'], $client['pending']['body']);
            $clients[$id]['due'] = null;
        }
        if ($clients[$id]['out'] !== null) {
            $written = @fwrite($client['sock'], $clients[$id]['out']);
            if ($written === false) {
                @fclose($client['sock']);
                unset($clients[$id]);
                continue;
            }
            $clients[$id]['out'] = substr($clients[$id]['out'], $written);
            if ($clients[$id]['out'] === '') {
                @fclose($client['sock']);
                unset($clients[$id]);
            }
        }
    }
}

@fclose($server);
