<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * Invalid or missing credentials (HTTP 401 / 403).
 * Retrying will not help, but falling through to another provider may.
 */
final class AuthenticationException extends ProviderException {}
