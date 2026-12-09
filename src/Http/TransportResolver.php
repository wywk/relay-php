<?php

declare(strict_types=1);

namespace Relay\Http;

use InvalidArgumentException;

/**
 * Turns whatever the caller passed as "the HTTP client" into a Transport.
 *
 * Accepted inputs, in priority order:
 *
 *  - a {@see Transport}      — used as is (in-house proxy, signing, mTLS…)
 *  - a GuzzleHttp client     — wrapped in GuzzleTransport, so existing code and
 *                              handler-stack based tests keep working
 *  - null                    — a fresh CurlTransport
 *
 * Guzzle classes are only referenced when an object is actually passed, so a
 * project without Guzzle installed never triggers an autoload for it.
 */
final class TransportResolver
{
    /**
     * @param  mixed  $http  Transport | GuzzleHttp\ClientInterface | null
     */
    public static function resolve($http, float $timeout = 30.0): Transport
    {
        if ($http instanceof Transport) {
            return $http;
        }

        if (is_object($http) && $http instanceof \GuzzleHttp\ClientInterface) {
            return new GuzzleTransport($http, $timeout);
        }

        if ($http === null) {
            return new CurlTransport($timeout);
        }

        throw new InvalidArgumentException(
            'Expected a Relay\Http\Transport, a GuzzleHttp\ClientInterface or null; got '
            .(is_object($http) ? get_class($http) : gettype($http)).'.'
        );
    }
}
