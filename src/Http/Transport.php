<?php

declare(strict_types=1);

namespace Relay\Http;

use Relay\Async\PromiseInterface;

/**
 * The HTTP seam.
 *
 * Three implementations ship with Relay:
 *
 *  - CurlTransport   — default, zero third-party dependencies, real streaming
 *                      (CURLOPT_WRITEFUNCTION) and real concurrency (curl_multi)
 *  - GuzzleTransport — wraps a Guzzle client; keeps its handler stack, so
 *                      MockHandler-based tests and custom middleware still work
 *  - Psr18Transport  — wraps any PSR-18 client; synchronous only, streaming
 *                      degrades to "receive everything, then split lines"
 *
 * Implement this to plug in an in-house HTTP layer (proxy, signing, mTLS).
 */
interface Transport
{
    /**
     * Perform a request and buffer the whole response.
     *
     * @throws TransportException on network failure
     */
    public function send(HttpRequest $request): HttpResponse;

    /**
     * Perform a request and expose the body incrementally.
     *
     * Must not buffer the whole body before the first line: callers use this
     * for SSE and expect tokens as they arrive. Transports that cannot stream
     * (PSR-18) may buffer, but must document it.
     */
    public function stream(HttpRequest $request): StreamingResponse;

    /**
     * Start a request without blocking.
     *
     * Transports that cannot do real concurrency may perform the call
     * synchronously and return an already-fulfilled promise; callers still get
     * correct results, just without the speed-up.
     */
    public function sendAsync(HttpRequest $request): PromiseInterface;
}
