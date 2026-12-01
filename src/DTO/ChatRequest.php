<?php

declare(strict_types=1);

namespace Relay\DTO;

final class ChatRequest
{
    /** @var string */
    public string $model;

    /** @var list<Message> */
    public array $messages;

    /** @var float|null */
    public ?float $temperature;

    /** @var int|null */
    public ?int $maxTokens;

    /** @var array<string, mixed>|null */
    public ?array $extra;

    /** @var JsonSchema|null */
    public ?JsonSchema $jsonSchema;

    /** @var list<Tool>|null */
    public ?array $tools;

    /** @var string|array<string, mixed>|null "auto" / "none" / "required" / ["type"=>"function",...] */
    public $toolChoice;

    /**
     * @param list<Message> $messages
     * @param array<string, mixed>|null $extra
     * @param list<Tool>|null $tools
     * @param string|array<string, mixed>|null $toolChoice
     */
    public function __construct(
        string $model,
        array $messages,
        ?float $temperature = null,
        ?int $maxTokens = null,
        ?array $extra = null,
        ?JsonSchema $jsonSchema = null,
        ?array $tools = null,
        $toolChoice = null
    ) {
        $this->model = $model;
        $this->messages = $messages;
        $this->temperature = $temperature;
        $this->maxTokens = $maxTokens;
        $this->extra = $extra;
        $this->jsonSchema = $jsonSchema;
        $this->tools = $tools;
        $this->toolChoice = $toolChoice;
    }

    /**
     * Return a copy of this request with a different message list.
     * Useful together with MessageWindow trimming, keeping the request immutable.
     *
     * @param list<Message> $messages
     */
    public function withMessages(array $messages): self
    {
        return new self(
            $this->model,
            $messages,
            $this->temperature,
            $this->maxTokens,
            $this->extra,
            $this->jsonSchema,
            $this->tools,
            $this->toolChoice
        );
    }

    public function toArray(): array
    {
        $payload = [
            'model' => $this->model,
            'messages' => array_map(static function (Message $m): array {
                return $m->toArray();
            }, $this->messages),
        ];

        if ($this->temperature !== null) {
            $payload['temperature'] = $this->temperature;
        }
        if ($this->maxTokens !== null) {
            $payload['max_tokens'] = $this->maxTokens;
        }
        if ($this->jsonSchema !== null) {
            $payload['response_format'] = $this->jsonSchema->toResponseFormat();
        }
        if ($this->tools !== null && $this->tools !== []) {
            $tools = [];
            foreach ($this->tools as $tool) {
                $tools[] = $tool->toOpenAIArray();
            }
            $payload['tools'] = $tools;
            if ($this->toolChoice !== null) {
                $payload['tool_choice'] = $this->toolChoice;
            }
        }

        return array_replace($payload, $this->extra ?? []);
    }
}
