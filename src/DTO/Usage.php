<?php

declare(strict_types=1);

namespace Relay\DTO;

final class Usage
{
    /** @var int */
    public int $promptTokens;

    /** @var int */
    public int $completionTokens;

    /** @var int */
    public int $totalTokens;

    public function __construct(int $promptTokens, int $completionTokens, int $totalTokens)
    {
        $this->promptTokens = $promptTokens;
        $this->completionTokens = $completionTokens;
        $this->totalTokens = $totalTokens;
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['prompt_tokens'] ?? 0),
            (int) ($data['completion_tokens'] ?? 0),
            (int) ($data['total_tokens'] ?? 0)
        );
    }
}
