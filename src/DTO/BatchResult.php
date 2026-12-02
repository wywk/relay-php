<?php

declare(strict_types=1);

namespace Relay\DTO;

/**
 * The outcome of one request in Relay::batch().
 *
 * batch() never lets one failed item abort the whole fan-out: each item gets a
 * BatchResult carrying either the response or the error, so callers decide how
 * to handle partial failure.
 */
final class BatchResult
{
    /** @var bool */
    public bool $ok;

    /** @var ChatResponse|null */
    public ?ChatResponse $response;

    /** @var \Throwable|null */
    public ?\Throwable $error;

    /** @var int|string the original input key, for correlation */
    public $key;

    public function __construct(bool $ok, ?ChatResponse $response, ?\Throwable $error, $key)
    {
        $this->ok = $ok;
        $this->response = $response;
        $this->error = $error;
        $this->key = $key;
    }

    public static function success(ChatResponse $response, $key): self
    {
        return new self(true, $response, null, $key);
    }

    public static function failure(\Throwable $error, $key): self
    {
        return new self(false, null, $error, $key);
    }
}
