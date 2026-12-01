<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * The provider failed on its own side (HTTP 5xx other than 504).
 * A good candidate for retry / fallback.
 */
final class ServerException extends ProviderException {}
