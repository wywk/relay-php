<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * Thrown when a model response fails JSON Schema validation.
 * Counts as a normal failure for retry / fallback purposes.
 */
class SchemaViolationException extends RelayException
{
    /** @var string JSON pointer-ish path of the first violation, e.g. $.user.email */
    public string $path;

    public function __construct(string $message, string $path = '$')
    {
        parent::__construct($message);
        $this->path = $path;
    }
}
