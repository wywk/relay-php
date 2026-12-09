<?php

declare(strict_types=1);

namespace Relay\Http;

use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Throwable;

/**
 * Adapter over any PSR-18 client.
 *
 * Useful when your stack already has an HTTP client (Symfony HttpClient,
 * a signing client, an mTLS client) and you want Relay to go through it.
 *
 * Two honest limitations, both stemming from PSR-18 itself:
 *
 *  1. **No streaming.** PSR-18 has no notion of a partially received body, so
 *     stream() buffers the whole response and then splits it into lines. SSE
 *     still parses correctly, but tokens arrive in one batch at the end.
 *  2. **No concurrency.** Promise::wait() performs the call synchronously;
 *     batch() still returns correct results, just sequentially.
 *
 * For real streaming and concurrency, use CurlTransport (default) or
 * GuzzleTransport.
 */
final class Psr18Transport implements Transport
{
    /** @var \Psr\Http\Client\ClientInterface */
    private $client;

    /** @var callable|null fn(HttpRequest): \Psr\Http\Message\RequestInterface */
    private $requestFactory;

    /**
     * @param  mixed  $client  a Psr\Http\Client\ClientInterface instance
     * @param  callable|null  $requestFactory  builds a PSR-7 request from an HttpRequest
     */
    public function __construct($client, ?callable $requestFactory = null)
    {
        if (! $client instanceof \Psr\Http\Client\ClientInterface) {
            throw new \InvalidArgumentException(
                'Psr18Transport expects a Psr\Http\Client\ClientInterface; got '.(is_object($client) ? get_class($client) : gettype($client)).'.'
            );
        }

        $this->client = $client;
        $this->requestFactory = $requestFactory;
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $response = $this->sendRaw($request);

        if (! $response->isSuccessful()) {
            throw TransportException::fromStatus($response->status(), $response->headers(), $response->body());
        }

        return $response;
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        $transport = $this;
        $state = new \stdClass();
        $state->status = 0;
        $state->headers = [];

        $factory = function () use ($transport, $request, $state): \Generator {
            // PSR-18 has no partial-body concept: take the whole response,
            // then hand it out line by line so SSE parsing still works.
            $response = $transport->sendRaw($request);

            $state->status = $response->status();
            $state->headers = $response->headers();

            if (! $response->isSuccessful()) {
                throw TransportException::fromStatus($response->status(), $response->headers(), $response->body());
            }

            foreach (preg_split('/\r?\n/', $response->body()) ?: [] as $line) {
                yield $line;
            }
        };

        return new StreamingResponse($factory, $state);
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        $promise = new Promise();
        $performed = false;

        // PSR-18 is synchronous: the work happens on the first tick (or on
        // wait()), which keeps batch() correct but sequential.
        $promise->setTick(function () use ($promise, $request, &$performed): void {
            if ($performed) {
                return;
            }
            $performed = true;

            try {
                $promise->resolve($this->send($request));
            } catch (Throwable $e) {
                $promise->reject($e);
            }
        });

        return $promise;
    }

    /**
     * Perform the request without interpreting the status code.
     */
    private function sendRaw(HttpRequest $request): HttpResponse
    {
        $psrResponse = $this->client->sendRequest($this->buildRequest($request));

        $headers = [];
        foreach ($psrResponse->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = implode(', ', $values);
        }

        return new HttpResponse(
            $psrResponse->getStatusCode(),
            $headers,
            (string) $psrResponse->getBody()
        );
    }

    /**
     * @return \Psr\Http\Message\RequestInterface
     */
    private function buildRequest(HttpRequest $request)
    {
        if ($this->requestFactory !== null) {
            return ($this->requestFactory)($request);
        }

        if (class_exists(\GuzzleHttp\Psr7\Request::class)) {
            return new \GuzzleHttp\Psr7\Request(
                $request->method(),
                $request->uri(),
                $request->headers(),
                $request->body()
            );
        }

        if (class_exists(\Nyholm\Psr7\Request::class)) {
            return new \Nyholm\Psr7\Request(
                $request->method(),
                $request->uri(),
                $request->headers(),
                $request->body()
            );
        }

        throw new TransportException(
            'Psr18Transport needs a PSR-7 implementation to build requests. '
            .'Install guzzlehttp/psr7 or nyholm/psr7, or pass a request factory as the second argument.'
        );
    }
}
