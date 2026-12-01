<?php

declare(strict_types=1);

namespace Relay\DTO;

final class ChatResponse
{
    public readonly string $content;

    public readonly string $model;

    public readonly ?string $provider;

    public readonly ?Usage $usage;

    public readonly ?string $requestId;

    public function __construct(
        string $content,
        string $model,
        ?string $provider = null,
        ?Usage $usage = null,
        ?string $requestId = null,
    ) {
        $this->content = $content;
        $this->model = $model;
        $this->provider = $provider;
        $this->usage = $usage;
        $this->requestId = $requestId;
    }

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
