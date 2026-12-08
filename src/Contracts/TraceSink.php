<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Relay\Observability\CallTrace;

/**
 * Destination for a finished CallTrace. Registered via Relay::onTrace() (or
 * the "trace_sinks" config key). write() must never throw into the request
 * path — Relay swallows sink exceptions so observability cannot break calls.
 */
interface TraceSink
{
    public function write(CallTrace $trace): void;
}
