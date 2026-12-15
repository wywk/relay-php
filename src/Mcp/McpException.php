<?php

declare(strict_types=1);

namespace Relay\Mcp;

use Relay\Exceptions\RelayException;

/**
 * Raised when an MCP interaction fails: the server process cannot start or
 * dies, a request times out, the server writes something that is not a JSON-RPC
 * message, or the server answers with a JSON-RPC error object.
 *
 * Carries the JSON-RPC error code / data when the failure originated from the
 * server's `error` member.
 */
final class McpException extends RelayException
{
    /** @var int|null JSON-RPC error code, when the server answered with an error object */
    private ?int $rpcCode;

    /** @var mixed JSON-RPC error `data` member, when present */
    private $rpcData;

    /**
     * @param mixed $rpcData
     */
    public function __construct(string $message, ?int $rpcCode = null, $rpcData = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $rpcCode ?? 0, $previous);
        $this->rpcCode = $rpcCode;
        $this->rpcData = $rpcData;
    }

    public function rpcCode(): ?int
    {
        return $this->rpcCode;
    }

    /**
     * @return mixed
     */
    public function rpcData()
    {
        return $this->rpcData;
    }
}
