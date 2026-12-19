<?php

declare(strict_types=1);

namespace Laraplate\AI\Search;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Laraplate\AI\Ai\SelfHosted\AiServers;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Search\Contracts\IReranker;
use Laraplate\Core\Search\Contracts\IVariantAnchorScorer;
use Laraplate\Core\Search\Support\RerankerTexts;
use Override;
use Throwable;

/**
 * Rates how pertinent the hits found by a query variant are to the original query with the cross-encoder.
 * With no rerank server configured it is unavailable, and so no variant runs; a reranker that fails while
 * scoring leaves the search with the original result alone.
 */
final readonly class RerankerVariantAnchorScorer implements IVariantAnchorScorer
{
    /**
     * Pairs the cross-encoder scores per request.
     */
    private const int BATCH_SIZE = 64;

    public function __construct(private IReranker $reranker) {}

    /**
     * An empty `$hits` is the availability probe: `[]` when a rerank server is configured, null when not,
     * and the reranker is not called.
     *
     * @param  list<array{id: string|int, source: array<string, mixed>, ...}>  $hits
     * @return array<string, float>|null
     */
    #[Override]
    public function score(Model $model, string $query, array $hits): ?array
    {
        if ($hits === []) {
            return new AiServers()->rerank()->isConfigured() ? [] : null;
        }

        $texts = RerankerTexts::forHits($model, $hits, LocaleContext::get());
        $scores = [];

        try {
            foreach (array_chunk($texts, self::BATCH_SIZE, true) as $batch) {
                $ids = array_map(strval(...), array_keys($batch));
                $pairs = array_map(static fn (string $text): array => ['query' => $query, 'text' => $text], array_values($batch));

                foreach ($this->reranker->score($pairs) as $position => $score) {
                    $scores[$ids[$position]] = $score;
                }
            }
        } catch (Throwable $exception) {
            Log::notice('Query variant anchor scoring failed; the variants are not used', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }

        return $scores;
    }
}
