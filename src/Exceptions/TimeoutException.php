<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * A request timed out, either at the transport layer (cURL / Guzzle connect
 * or read timeout) or reported explicitly by the provider as HTTP 408 / 504.
 */
final class TimeoutException extends ProviderException {}
