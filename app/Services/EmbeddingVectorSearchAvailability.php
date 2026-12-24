<?php

declare(strict_types=1);

namespace Laraplate\AI\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchStore;
use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Search\Contracts\IVectorSearchAvailability;
use Laraplate\Core\Search\DTOs\VectorAvailability;
use Override;

/**
 * Decorates Core's guard: while an embedding model switch keeps vector search suspended
 * ({@see EmbeddingSwitchStore::isSwitching()}, read from the runtime config) the answer is
 * `suspended` at once; otherwise Core's checks run, and once they pass vector search is only
 * available when at least one embedding stamped with the active profile exists. Only a positive lookup is cached
 * for {@see self::TTL_SECONDS} seconds per model key (a negative one runs again on the next call, so the first embedding written is seen at once); the switch activation flushes it with {@see self::forget()}.
 */
final readonly class EmbeddingVectorSearchAvailability implements IVectorSearchAvailability
{
    private const string CACHE_PREFIX = 'ai:vector:available:';

    private const int TTL_SECONDS = 300;

    public function __construct(
        private IVectorSearchAvailability $inner,
        private EmbeddingModelRegistry $registry,
        private EmbeddingSwitchStore $switch = new EmbeddingSwitchStore(),
    ) {}

    /**
     * Drops the cached answer of `$modelKey`, so the next check looks the embeddings up again.
     */
    public static function forget(string $modelKey): void
    {
        Cache::forget(self::CACHE_PREFIX . $modelKey);
    }

    #[Override]
    public function check(Model $model): VectorAvailability
    {
        if ($this->switch->isSwitching()) {
            return VectorAvailability::no('suspended');
        }

        $answer = $this->inner->check($model);

        if (! $answer->available) {
            return $answer;
        }

        try {
            $key = $this->registry->active()->key;
        } catch (InvalidArgumentException) {
            return VectorAvailability::no('no_vectors');
        }

        $cacheKey = self::CACHE_PREFIX . $key;

        if (Cache::get($cacheKey) === true) {
            return $answer;
        }

        if (! ModelEmbedding::query()->where('model_key', $key)->exists()) {
            return VectorAvailability::no('no_vectors');
        }

        Cache::put($cacheKey, true, self::TTL_SECONDS);

        return $answer;
    }
}
