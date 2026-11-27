<?php

declare(strict_types=1);

namespace Relay\DTO;

final class ChatRequest
{
    /** @param list<Message> $messages */
    public function __construct(
        public string $model,
        public array $messages,
        public ?float $temperature = null,
        public ?int $maxTokens = null,
        public ?array $extra = null,
    ) {}

    public function toArray(): array
    {
        $payload = [
            'model' => $this->model,
            'messages' => array_map(static fn (Message $m): array => $m->toArray(), $this->messages),
        ];

        if ($this->temperature !== null) {
            $payload['temperature'] = $this->temperature;
        }
        if ($this->maxTokens !== null) {
            $payload['max_tokens'] = $this->maxTokens;
        }

        return array_replace($payload, $this->extra ?? []);
    }
}
