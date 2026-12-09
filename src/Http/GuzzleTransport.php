<?php

declare(strict_types=1);

namespace Relay\Http;

use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Throwable;

/**
 * Adapter over a Guzzle client.
 *
 * This is how v1 code keeps working untouched: pass the same
 * `new Client([...])` you always did and every existing handler-stack feature
 * (MockHandler in tests, `Middleware::history`, custom retry middleware) keeps
 * working, because the adapter delegates to Guzzle rather than replacing it.
 *
 * Guzzle is **not** required to use Relay; this class is only loaded when you
 * hand it a Guzzle client.
 */
final class GuzzleTransport implements Transport
{
    /** @var \GuzzleHttp\ClientInterface */
    private $client;

    /** @var float */
    private float $timeout;

    /**
     * @param  mixed  $client  a GuzzleHttp\ClientInterface instance
     */
    public function __construct($client, float $timeout = 30.0)
    {
        if (! $client instanceof \GuzzleHttp\ClientInterface) {
            throw new \InvalidArgumentException(
                'GuzzleTransport expects a GuzzleHttp\ClientInterface; got '.(is_object($client) ? get_class($client) : gettype($client)).'.'
            );
        }

        $this->client = $client;
        $this->timeout = $timeout > 0 ? $timeout : 30.0;
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $response = $this->client->request($request->method(), $request->uri(), $this->options($request));

        $headers = $this->flattenHeaders($response->getHeaders());
        $body = (string) $response->getBody();

        if ($response->getStatusCode() >= 400) {
            throw TransportException::fromStatus($response->getStatusCode(), $headers, $body);
        }

        return new HttpResponse($response->getStatusCode(), $headers, $body);
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        $state = new \stdClass();
        $state->status = 0;
        $state->headers = [];

        $options = $this->options($request);
        $options['stream'] = true;
        $options['headers'] = array_merge($options['headers'], ['Accept' => 'text/event-stream']);

        $response = $this->client->request($request->method(), $request->uri(), $options);
        $state->status = $response->getStatusCode();
        $state->headers = $this->flattenHeaders($response->getHeaders());

        $body = $response->getBody();

        $factory = static function () use ($response, $body, $state): \Generator {
            if ($response->getStatusCode() >= 400) {
                throw TransportException::fromStatus(
                    $response->getStatusCode(),
                    $state->headers,
                    (string) $body
                );
            }

            while (! $body->eof()) {
                // readLine() keeps the trailing newline; the StreamingResponse
                // contract is that lines arrive without it.
                yield rtrim(\GuzzleHttp\Psr7\Utils::readLine($body), "\r\n");
            }
        };

        return new StreamingResponse($factory, $state);
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        $promise = new Promise();
        $guzzle = $this->client->requestAsync($request->method(), $request->uri(), $this->options($request));

        $guzzle->then(
            function ($response) use ($promise): void {
                $promise->resolve(new HttpResponse(
                    $response->getStatusCode(),
                    $this->flattenHeaders($response->getHeaders()),
                    (string) $response->getBody()
                ));
            },
            static function ($reason) use ($promise): void {
                $promise->reject($reason instanceof Throwable ? $reason : new TransportException((string) $reason));
            }
        );

        // Guzzle owns the actual concurrency; one wait() drives its own pool.
        $promise->setTick(static function () use ($guzzle): void {
            try {
                $guzzle->wait();
            } catch (Throwable $e) {
                // Rejection is delivered through the onRejected handler above.
            }
        });

        return $promise;
    }

    /**
     * @return array<string, mixed>
     */
    private function options(HttpRequest $request): array
    {
        $options = [
            'headers' => $request->headers(),
            // Relay classifies non-2xx itself (so Retry-After, request ids and
            // the body survive). Letting Guzzle throw would lose that context
            // and bypass TransportException.
            'http_errors' => false,
        ];

        if ($request->body() !== null) {
            $options['body'] = $request->body();
        }

        $options['timeout'] = $request->timeout() > 0 ? $request->timeout() : $this->timeout;

        if ($request->connectTimeout() > 0) {
            $options['connect_timeout'] = $request->connectTimeout();
        }

        return $options;
    }

    /**
     * @param  array<string, list<string>>  $headers
     * @return array<string, string>
     */
    private function flattenHeaders(array $headers): array
    {
        $flat = [];

        foreach ($headers as $name => $values) {
            $flat[strtolower($name)] = implode(', ', $values);
        }

        return $flat;
    }
}
