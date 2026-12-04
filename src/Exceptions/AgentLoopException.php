<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * Raised when an agent run is stopped by a guard rail rather than by the
 * model producing a final answer: repeated identical tool calls (loop
 * detection) or the maximum number of turns being reached.
 *
 * The partial result is attached so callers can still inspect what happened.
 */
final class AgentLoopException extends RelayException
{
    /** @var mixed the AgentResult accumulated so far */
    private $result;

    /** @var string 'loop' | 'max_turns' */
    private string $reason;

    /**
     * @param mixed $result
     */
    public function __construct(string $message, $result = null, string $reason = 'loop')
    {
        parent::__construct($message);
        $this->result = $result;
        $this->reason = $reason;
    }

    /**
     * @return mixed
     */
    public function result()
    {
        return $this->result;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
