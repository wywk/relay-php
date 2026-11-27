<?php

declare(strict_types=1);

namespace Relay\DTO;

final readonly class ChatResponse
{
    public function __construct(
        public string $content,
        public string $model,
        public ?string $provider = null,
        public ?Usage $usage = null,
        public ?string $requestId = null,
    ) {}

    public static function fromOpenAIArray(array $data, string $provider): self
    {
        return new self(
            content: (string) ($data['choices'][0]['message']['content'] ?? ''),
            model: (string) ($data['model'] ?? ''),
            provider: $provider,
            usage: isset($data['usage']) ? Usage::fromArray($data['usage']) : null,
            requestId: isset($data['id']) ? (string) $data['id'] : null,
        );
    }
}
