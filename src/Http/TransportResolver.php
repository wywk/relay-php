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
 *  - an options array        — a CurlTransport configured with network options
 *                              (proxy, ca_bundle, verify, follow_redirects,
 *                              timeout, connect_timeout, curl_options, ...)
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
     * @param  mixed  $http  Transport | array<string, mixed> (CurlTransport options)
     *                       | GuzzleHttp\ClientInterface | null
     */
    public static function resolve($http, float $timeout = 30.0): Transport
    {
        if ($http instanceof Transport) {
            return $http;
        }

        if (is_array($http)) {
            $options = $http;
            if (array_key_exists('timeout', $options)) {
                if (! is_numeric($options['timeout']) || (float) $options['timeout'] <= 0) {
                    throw new InvalidArgumentException('CurlTransport option "timeout" must be a positive number.');
                }
                $timeout = (float) $options['timeout'];
                unset($options['timeout']);
            }

            return new CurlTransport($timeout, 10.0, $options);
        }

        if (is_object($http) && $http instanceof \GuzzleHttp\ClientInterface) {
            return new GuzzleTransport($http, $timeout);
        }

        if ($http === null) {
            return new CurlTransport($timeout);
        }

        throw new InvalidArgumentException(
            'Expected a Relay\Http\Transport, a GuzzleHttp\ClientInterface, an array of CurlTransport options or null; got '
            .(is_object($http) ? get_class($http) : gettype($http)).'.'
        );
    }
}
