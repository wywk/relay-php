<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Relay\DTO\EmbeddingResponse;

/**
 * Text embedding contract, shaped after the OpenAI /embeddings endpoint.
 *
 * Implement this to plug any embedding backend (OpenAI, Zhipu embedding-3,
 * SiliconFlow bge-m3, DashScope text-embedding-v3, Ollama, a local model,
 * ...) into semantic caching or vector retrieval without touching callers.
 */
interface EmbeddingProvider
{
    public function name(): string;

    /**
     * Embed a batch of texts. The returned vectors are guaranteed to follow
     * the input order, even if the upstream returns them out of order.
     *
     * @param list<string> $texts
     */
    public function embed(array $texts): EmbeddingResponse;
}
