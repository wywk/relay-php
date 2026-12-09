<?php

declare(strict_types=1);

namespace Relay\Http;

/**
 * A streaming (incremental) HTTP response.
 *
 * status() and header() only become meaningful once the transport has received
 * the response headers, which always happens before the first body line. The
 * shared state object lets the transport fill them in from inside the line
 * producer without exposing setters on this class.
 */
final class StreamingResponse
{
    /** @var \Closure(): \Generator */
    private \Closure $factory;

    /** @var \stdClass{status:int, headers:array<string,string>} */
    private \stdClass $state;

    /**
     * @param  \Closure(): \Generator  $factory  yields body lines without the trailing newline
     */
    public function __construct(\Closure $factory, \stdClass $state)
    {
        $this->factory = $factory;
        $this->state = $state;
    }

    public function status(): int
    {
        return (int) $this->state->status;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return (array) $this->state->headers;
    }

    public function header(string $name): ?string
    {
        return $this->state->headers[strtolower($name)] ?? null;
    }

    public function isSuccessful(): bool
    {
        $status = $this->status();

        return $status >= 200 && $status < 300;
    }

    /**
     * Iterate the body line by line as it arrives.
     *
     * The transport throws {@see TransportException} (with status, headers and
     * the buffered error body) after the stream ends, if the response was not
     * 2xx. Callers should therefore wrap the loop in try/catch rather than
     * checking status() first.
     *
     * @return \Generator<int, string>
     */
    public function lines(): \Generator
    {
        yield from ($this->factory)();
    }
}
