<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * The provider rejected the request as malformed or unsupported (4xx other
 * than 401/403/429/408). Usually a bug in the caller's payload, not something
 * retrying will fix — but it still participates in the fallback chain.
 */
final class InvalidRequestException extends ProviderException {}
