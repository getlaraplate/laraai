<?php

declare(strict_types=1);

namespace Laraplate\AI\Services;

use Laraplate\Core\Search\Contracts\ITextEmbedder;

/**
 * Bridge between the search pipeline and the AI module's EmbeddingService.
 *
 * Adapts the existing EmbeddingService to the ITextEmbedder contract
 * expected by the Core search infrastructure. The query prefix of the active model is added by
 * the embeddings provider itself.
 */
final readonly class SearchEmbedder implements ITextEmbedder
{
    public function __construct(
        private EmbeddingService $embeddingService,
    ) {}

    /**
     * @return list<float>
     */
    public function embed(string $text): array
    {
        return $this->embeddingService->embedText($text);
    }
}
