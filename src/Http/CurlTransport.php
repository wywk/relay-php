<?php

declare(strict_types=1);

namespace Relay\Http;

use Relay\Async\Promise;
use Relay\Async\PromiseInterface;

/**
 * Default transport: plain cURL, no third-party dependencies.
 *
 * - send()      one blocking transfer
 * - stream()    curl_multi pumped by hand so lines can be yielded as they
 *               arrive (curl_exec would block until the body is complete)
 * - sendAsync() several transfers on a shared multi handle; the returned
 *               promise carries a tick that advances the shared handle, which
 *               is what makes Relay::batch() genuinely concurrent
 *
 * Timeouts are in seconds. A request-level value of 0 falls back to the
 * transport default, so providers can leave it unset.
 *
 * Network options (third constructor argument, also accepted as an array in
 * place of a client via TransportResolver):
 *   proxy (string URL), proxy_auth (string "user:pass"), verify (bool, default
 *   true), ca_bundle (path to a PEM file), follow_redirects (bool, default
 *   false), max_redirects (int, default 5), user_agent (string),
 *   connect_timeout (seconds), curl_options (array<int, mixed> raw CURLOPT_*
 *   values merged underneath Relay's own options).
 */
final class CurlTransport implements Transport
{
    /** @var float */
    private float $timeout;

    /** @var float */
    private float $connectTimeout;

    /** @var ?string */
    private ?string $proxy = null;

    /** @var ?string */
    private ?string $proxyAuth = null;

    /** @var bool */
    private bool $verify = true;

    /** @var ?string */
    private ?string $caBundle = null;

    /** @var bool */
    private bool $followRedirects = false;

    /** @var int */
    private int $maxRedirects = 5;

    /** @var ?string */
    private ?string $userAgent = null;

    /** @var array<int, mixed> raw cURL options merged underneath Relay's own */
    private array $rawCurlOptions = [];

    /** @var resource|\CurlMultiHandle|null shared handle for concurrent requests */
    private $multi;

    /** @var array<int, \stdClass> pending transfers keyed by CURLOPT_PRIVATE id */
    private array $pending = [];

    /** @var int */
    private int $sequence = 0;

    /**
     * @param array<string, mixed> $options network options, see the class docblock
     */
    public function __construct(float $timeout = 30.0, float $connectTimeout = 10.0, array $options = [])
    {
        if (! function_exists('curl_init')) {
            throw new TransportException('The curl extension is required by CurlTransport.');
        }

        $this->timeout = $timeout > 0 ? $timeout : 30.0;
        $this->connectTimeout = $connectTimeout > 0 ? $connectTimeout : 10.0;
        $this->applyOptions($options);
    }

    /**
     * Normalized network options in effect (for diagnostics / tests).
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        $out = [
            'timeout' => $this->timeout,
            'connect_timeout' => $this->connectTimeout,
            'verify' => $this->verify,
            'follow_redirects' => $this->followRedirects,
            'max_redirects' => $this->maxRedirects,
        ];
        if ($this->proxy !== null) {
            $out['proxy'] = $this->proxy;
        }
        if ($this->proxyAuth !== null) {
            $out['proxy_auth'] = $this->proxyAuth;
        }
        if ($this->caBundle !== null) {
            $out['ca_bundle'] = $this->caBundle;
        }
        if ($this->userAgent !== null) {
            $out['user_agent'] = $this->userAgent;
        }
        if ($this->rawCurlOptions !== []) {
            $out['curl_options'] = $this->rawCurlOptions;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function applyOptions(array $options): void
    {
        $allowed = [
            'proxy', 'proxy_auth', 'verify', 'ca_bundle', 'follow_redirects',
            'max_redirects', 'user_agent', 'connect_timeout', 'curl_options',
        ];
        $unknown = array_values(array_diff(array_keys($options), $allowed));
        if ($unknown !== []) {
            throw new \InvalidArgumentException(sprintf(
                'CurlTransport: unknown option(s) "%s" (allowed: %s).',
                implode('", "', $unknown),
                implode(', ', $allowed)
            ));
        }

        if (array_key_exists('proxy', $options)) {
            if (! is_string($options['proxy']) || trim($options['proxy']) === '') {
                throw new \InvalidArgumentException('CurlTransport option "proxy" must be a non-empty URL string.');
            }
            $this->proxy = trim($options['proxy']);
        }
        if (array_key_exists('proxy_auth', $options)) {
            if (! is_string($options['proxy_auth']) || $options['proxy_auth'] === '') {
                throw new \InvalidArgumentException('CurlTransport option "proxy_auth" must be a non-empty "user:pass" string.');
            }
            $this->proxyAuth = $options['proxy_auth'];
        }
        if (array_key_exists('verify', $options)) {
            if (! is_bool($options['verify'])) {
                throw new \InvalidArgumentException('CurlTransport option "verify" must be a boolean.');
            }
            $this->verify = $options['verify'];
        }
        if (array_key_exists('ca_bundle', $options)) {
            if (! is_string($options['ca_bundle']) || $options['ca_bundle'] === '') {
                throw new \InvalidArgumentException('CurlTransport option "ca_bundle" must be a path to a PEM file.');
            }
            if (! is_file($options['ca_bundle'])) {
                throw new \InvalidArgumentException(sprintf('CurlTransport option "ca_bundle" file not found: %s', $options['ca_bundle']));
            }
            $this->caBundle = $options['ca_bundle'];
        }
        if (array_key_exists('follow_redirects', $options)) {
            if (! is_bool($options['follow_redirects'])) {
                throw new \InvalidArgumentException('CurlTransport option "follow_redirects" must be a boolean.');
            }
            $this->followRedirects = $options['follow_redirects'];
        }
        if (array_key_exists('max_redirects', $options)) {
            if (! is_int($options['max_redirects']) || $options['max_redirects'] < 0) {
                throw new \InvalidArgumentException('CurlTransport option "max_redirects" must be a non-negative integer.');
            }
            $this->maxRedirects = $options['max_redirects'];
        }
        if (array_key_exists('user_agent', $options)) {
            if (! is_string($options['user_agent']) || trim($options['user_agent']) === '') {
                throw new \InvalidArgumentException('CurlTransport option "user_agent" must be a non-empty string.');
            }
            $this->userAgent = $options['user_agent'];
        }
        if (array_key_exists('connect_timeout', $options)) {
            if (! is_numeric($options['connect_timeout']) || (float) $options['connect_timeout'] <= 0) {
                throw new \InvalidArgumentException('CurlTransport option "connect_timeout" must be a positive number of seconds.');
            }
            $this->connectTimeout = (float) $options['connect_timeout'];
        }
        if (array_key_exists('curl_options', $options)) {
            if (! is_array($options['curl_options'])) {
                throw new \InvalidArgumentException('CurlTransport option "curl_options" must be an array of CURLOPT_* => value.');
            }
            foreach ($options['curl_options'] as $key => $value) {
                if (! is_int($key)) {
                    throw new \InvalidArgumentException('CurlTransport option "curl_options" keys must be integer CURLOPT_* constants.');
                }
            }
            $this->rawCurlOptions = $options['curl_options'];
        }
    }

    public function __destruct()
    {
        $this->closeMulti();
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $headerRaw = '';
        $ch = $this->createHandle($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headerRaw): int {
                $headerRaw .= $line;

                return strlen($line);
            },
        ]);

        try {
            $body = curl_exec($ch);

            if ($body === false) {
                throw new TransportException(
                    sprintf('cURL error %d: %s', curl_errno($ch), curl_error($ch)),
                    (int) curl_errno($ch)
                );
            }

            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $headers = $this->parseHeaders($headerRaw);

            if ($status >= 400) {
                throw TransportException::fromStatus($status, $headers, (string) $body);
            }

            return new HttpResponse($status, $headers, (string) $body);
        } finally {
            curl_close($ch);
        }
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        $transport = $this;
        $state = new \stdClass();
        $state->status = 0;
        $state->headers = [];
        $state->buffer = '';
        $state->done = false;
        $state->error = null;

        $factory = function () use ($transport, $request, $state): \Generator {
            $ch = $transport->createHandle($request, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use ($state): int {
                    $trimmed = rtrim($line, "\r\n");

                    if ($trimmed === '') {
                        return strlen($line);
                    }

                    // A new status line resets the header block (1xx, redirects).
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $m) === 1) {
                        $state->status = (int) $m[1];
                        $state->headers = [];

                        return strlen($line);
                    }

                    $colon = strpos($trimmed, ':');
                    if ($colon !== false) {
                        $name = strtolower(trim(substr($trimmed, 0, $colon)));
                        $state->headers[$name] = trim(substr($trimmed, $colon + 1));
                    }

                    return strlen($line);
                },
                // Accumulate instead of echoing: the generator below decides
                // when to hand a line to the caller.
                CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use ($state): int {
                    $state->buffer .= $data;

                    return strlen($data);
                },
            ]);

            $multi = curl_multi_init();
            curl_multi_add_handle($multi, $ch);
            $errorBody = '';
            $running = 0;

            try {
                while (true) {
                    // 1. Emit every complete line currently buffered.
                    while (($pos = strpos($state->buffer, "\n")) !== false) {
                        $line = rtrim(substr($state->buffer, 0, $pos), "\r");
                        $state->buffer = (string) substr($state->buffer, $pos + 1);

                        if ($state->status >= 400) {
                            $errorBody .= $line."\n";
                            continue;
                        }

                        yield $line;
                    }

                    if ($state->done) {
                        break;
                    }

                    // 2. Advance the transfer.
                    do {
                        $mrc = curl_multi_exec($multi, $running);
                    } while ($mrc === CURLM_CALL_MULTI_PERFORM);

                    while (curl_multi_info_read($multi) !== false) {
                        if (curl_errno($ch) !== 0) {
                            $state->error = new TransportException(
                                sprintf('cURL error %d while streaming: %s', curl_errno($ch), curl_error($ch)),
                                (int) curl_errno($ch)
                            );
                        }
                        $state->done = true;
                    }

                    if ($state->done) {
                        continue;
                    }

                    // 3. Wait for more data. curl_multi_select returns -1 if
                    // there is nothing to wait on yet; sleep briefly to avoid
                    // a busy loop.
                    if (curl_multi_select($multi, 0.5) === -1) {
                        usleep(1000);
                    }
                }

                // Trailing data without a final newline.
                if ($state->buffer !== '') {
                    $line = rtrim($state->buffer, "\r");
                    $state->buffer = '';

                    if ($state->status >= 400) {
                        $errorBody .= $line;
                    } else {
                        yield $line;
                    }
                }

                if ($state->error !== null) {
                    throw $state->error;
                }

                if ($state->status >= 400) {
                    throw TransportException::fromStatus($state->status, $state->headers, $errorBody);
                }
            } finally {
                curl_multi_remove_handle($multi, $ch);
                curl_multi_close($multi);
                curl_close($ch);
            }
        };

        return new StreamingResponse($factory, $state);
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        if ($this->multi === null) {
            $this->multi = curl_multi_init();
        }

        $id = ++$this->sequence;
        $deferred = new Promise();
        $state = new \stdClass();
        $state->promise = $deferred;
        $state->status = 0;
        $state->headers = [];
        $state->buffer = '';

        $ch = $this->createHandle($request, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_PRIVATE => (string) $id,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use ($state): int {
                $trimmed = rtrim($line, "\r\n");

                if ($trimmed === '') {
                    return strlen($line);
                }

                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $m) === 1) {
                    $state->status = (int) $m[1];
                    $state->headers = [];

                    return strlen($line);
                }

                $colon = strpos($trimmed, ':');
                if ($colon !== false) {
                    $state->headers[strtolower(trim(substr($trimmed, 0, $colon)))] = trim(substr($trimmed, $colon + 1));
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use ($state): int {
                $state->buffer .= $data;

                return strlen($data);
            },
        ]);

        $state->handle = $ch;
        $this->pending[$id] = $state;
        curl_multi_add_handle($this->multi, $ch);

        $transport = $this;
        $deferred->setTick(static function () use ($transport): void {
            $transport->pump();
        });

        return $deferred;
    }

    /**
     * Advance every in-flight async transfer by one step and settle whatever
     * finished. Exposed because the promise tick needs to reach it.
     *
     * @internal
     */
    public function pump(): void
    {
        if ($this->multi === null || $this->pending === []) {
            return;
        }

        do {
            $mrc = curl_multi_exec($this->multi, $running);
        } while ($mrc === CURLM_CALL_MULTI_PERFORM);

        while (($info = curl_multi_info_read($this->multi)) !== false) {
            $ch = $info['handle'];
            $id = (int) curl_getinfo($ch, CURLINFO_PRIVATE);

            if (! isset($this->pending[$id])) {
                continue;
            }

            /** @var \stdClass $state */
            $state = $this->pending[$id];
            unset($this->pending[$id]);

            try {
                if ((int) $info['result'] !== CURLE_OK) {
                    $state->promise->reject(new TransportException(
                        sprintf('cURL error %d: %s', (int) $info['result'], curl_error($ch)),
                        (int) $info['result']
                    ));
                    continue;
                }

                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

                if ($status >= 400) {
                    $state->promise->reject(TransportException::fromStatus($status, $state->headers, $state->buffer));
                } else {
                    $state->promise->resolve(new HttpResponse($status, $state->headers, $state->buffer));
                }
            } finally {
                curl_multi_remove_handle($this->multi, $ch);
                curl_close($ch);
            }
        }

        if ($this->pending !== [] && $running > 0 && curl_multi_select($this->multi, 0.1) === -1) {
            usleep(1000);
        }

        if ($this->pending === []) {
            $this->closeMulti();
        }
    }

    /**
     * @param  array<int, mixed>  $extraOptions
     * @return resource|\CurlHandle
     */
    private function createHandle(HttpRequest $request, array $extraOptions = [])
    {
        $headers = [];

        foreach ($request->headers() as $name => $value) {
            foreach ((array) $value as $item) {
                $headers[] = $name.': '.$item;
            }
        }

        $timeout = $request->timeout() > 0 ? $request->timeout() : $this->timeout;
        $connectTimeout = $request->connectTimeout() > 0 ? $request->connectTimeout() : $this->connectTimeout;

        $options = [
            CURLOPT_URL => $request->uri(),
            CURLOPT_CUSTOMREQUEST => $request->method(),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => $this->followRedirects,
            CURLOPT_TIMEOUT_MS => (int) round($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) round($connectTimeout * 1000),
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => $this->verify,
            CURLOPT_SSL_VERIFYHOST => $this->verify ? 2 : 0,
        ];

        if ($this->followRedirects) {
            $options[CURLOPT_MAXREDIRS] = $this->maxRedirects;
        }
        if ($this->proxy !== null) {
            $options[CURLOPT_PROXY] = $this->proxy;
        }
        if ($this->proxyAuth !== null) {
            $options[CURLOPT_PROXYUSERPWD] = $this->proxyAuth;
        }
        if ($this->caBundle !== null) {
            $options[CURLOPT_CAINFO] = $this->caBundle;
        }
        if ($this->userAgent !== null) {
            $options[CURLOPT_USERAGENT] = $this->userAgent;
        }

        $body = $request->body();
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        $ch = curl_init();
        // Raw escape-hatch options go first: anything Relay sets above (URL,
        // method, headers, callbacks, timeouts) still wins.
        curl_setopt_array($ch, array_replace($this->rawCurlOptions, $options, $extraOptions));

        return $ch;
    }

    /**
     * @return array<string, string>
     */
    private function parseHeaders(string $raw): array
    {
        $headers = [];

        foreach (preg_split('/\r?\n/', trim($raw)) ?: [] as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            // Keep only the last header block (handles 100-continue).
            $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
        }

        return $headers;
    }

    private function closeMulti(): void
    {
        if ($this->multi !== null) {
            curl_multi_close($this->multi);
            $this->multi = null;
        }

        $this->pending = [];
    }
}
