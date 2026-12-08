<?php

declare(strict_types=1);

namespace Relay\Observability;

use Relay\Contracts\TraceSink;
use Relay\Middleware\PiiRules;

/**
 * Decorator that masks PII in a trace before handing it to an inner sink.
 *
 * RedactionMiddleware scrubs message text before it leaves the process, but a
 * trace (and its events) can still carry the same phone numbers / emails in
 * error messages. Wrapping the sink with this decorator keeps the two in sync:
 * both draw their patterns from {@see PiiRules}.
 *
 * The original CallTrace is not mutated — a redacted copy is passed downstream,
 * so callers inspecting the live trace still see the real values.
 */
final class RedactingTraceSink implements TraceSink
{
    /** @var callable fn(CallTrace): void */
    private $inner;

    /** @var array<string, string> regex => replacement */
    private array $rules;

    /**
     * @param TraceSink|callable $inner destination to forward redacted traces to
     * @param array<string, string>|null $rules null = PiiRules::piiRules()
     */
    public function __construct($inner, ?array $rules = null)
    {
        if ($inner instanceof TraceSink) {
            $this->inner = static function (CallTrace $trace) use ($inner): void {
                $inner->write($trace);
            };
        } elseif (is_callable($inner)) {
            $this->inner = $inner;
        } else {
            throw new \InvalidArgumentException('RedactingTraceSink expects a TraceSink or a callable.');
        }

        $this->rules = $rules ?? PiiRules::piiRules();
    }

    public function write(CallTrace $trace): void
    {
        ($this->inner)($this->redactTrace(clone $trace));
    }

    /**
     * Redact the string fields that can carry user data: the terminal error
     * and each event's `error`. Provider/model ids are left intact.
     */
    private function redactTrace(CallTrace $trace): CallTrace
    {
        if ($trace->error !== null) {
            $trace->error = PiiRules::redact($trace->error, $this->rules);
        }

        foreach ($trace->events as $i => $event) {
            if (isset($event['error']) && is_string($event['error'])) {
                $trace->events[$i]['error'] = PiiRules::redact($event['error'], $this->rules);
            }
        }

        return $trace;
    }
}
