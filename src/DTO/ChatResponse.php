<?php

declare(strict_types=1);

namespace Relay\DTO;

final class ChatResponse
{
    /** @var string */
    public string $content;

    /** @var string */
    public string $model;

    /** @var string|null */
    public ?string $provider;

    /** @var Usage|null */
    public ?Usage $usage;

    /** @var string|null */
    public ?string $requestId;

    public function __construct(
        string $content,
        string $model,
        ?string $provider = null,
        ?Usage $usage = null,
        ?string $requestId = null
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
            (string) ($data['choices'][0]['message']['content'] ?? ''),
            (string) ($data['model'] ?? ''),
            $provider,
            isset($data['usage']) ? Usage::fromArray($data['usage']) : null,
            isset($data['id']) ? (string) $data['id'] : null
        );
    }
}
