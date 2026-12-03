<?php

declare(strict_types=1);

namespace Relay\DTO;

use Relay\Exceptions\ProviderException;

/**
 * Result of an embedding call. Vectors are real-number lists, indexed to
 * match the input texts one-to-one.
 */
final class EmbeddingResponse
{
    /** @var list<list<float>> */
    public array $vectors;

    public string $model;

    public ?string $provider;

    public ?Usage $usage;

    /**
     * @param list<list<float>> $vectors
     */
    public function __construct(array $vectors, string $model, ?string $provider = null, ?Usage $usage = null)
    {
        $this->vectors = $vectors;
        $this->model = $model;
        $this->provider = $provider;
        $this->usage = $usage;
    }

    public function count(): int
    {
        return count($this->vectors);
    }

    /**
     * Single-vector convenience for one-text calls.
     *
     * @return list<float>|null
     */
    public function first(): ?array
    {
        return $this->vectors[0] ?? null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromOpenAIArray(array $data, string $provider): self
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            throw new ProviderException(sprintf('[%s] embeddings response missing "data".', $provider));
        }

        $vectors = [];
        foreach ($data['data'] as $item) {
            if (! is_array($item) || ! isset($item['embedding']) || ! is_array($item['embedding'])) {
                throw new ProviderException(sprintf('[%s] embeddings response has an invalid item.', $provider));
            }

            $vector = [];
            foreach ($item['embedding'] as $value) {
                $vector[] = (float) $value;
            }

            // Preserve upstream index order: some providers return items reordered.
            $index = isset($item['index']) ? (int) $item['index'] : count($vectors);
            $vectors[$index] = $vector;
        }

        ksort($vectors);

        return new self(
            array_values($vectors),
            (string) ($data['model'] ?? ''),
            $provider,
            isset($data['usage']) && is_array($data['usage']) ? Usage::fromArray($data['usage']) : null
        );
    }
}
