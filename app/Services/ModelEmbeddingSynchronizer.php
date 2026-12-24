<?php

declare(strict_types=1);

namespace Laraplate\AI\Services;

use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Laraplate\AI\Ai\Embeddings\EmbeddingDimensionMismatch;
use Laraplate\AI\Ai\Embeddings\EmbeddingDimensionProbe;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Contracts\IEmbeddingService;
use Laraplate\Core\Events\ModelPreProcessingCompleted;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Search\Contracts\IProfileVectorIndex;
use NeuronAI\RAG\Document;

/**
 * Generates and stores per-(model, locale) embeddings with skip-if-fresh
 * semantics: a locale whose text (content hash) and embedding model (model_key)
 * are both unchanged is kept, only changed or model-stale locales are replaced,
 * and locales that no longer exist are dropped. Extracted from
 * {@see \Laraplate\AI\Jobs\GenerateEmbeddingsJob} so the single-model job and the
 * bulk indexing path share one store implementation and cannot diverge.
 *
 * @phpstan-type StaleItem array{row_locale: string|null, content_hash: string, text_index: int, vectors: null}|array{row_locale: string|null, content_hash: string, text_index: null, vectors: list<mixed>}
 * @phpstan-type Plan array{model: Model, locale: string|null, stale: list<StaleItem>, processed_locales: list<string|null>, existing: \Illuminate\Support\Collection<int, ModelEmbedding>}
 */
final readonly class ModelEmbeddingSynchronizer
{
    /**
     * Characters of a context header kept: it is prepended to every chunk, so it must stay a short line.
     */
    public const int HEADER_LIMIT = 300;

    public function __construct(
        private IEmbeddingService $embeddingService,
        private EmbeddingModelRegistry $registry,
    ) {}

    /**
     * The `content_hash` stored with the rows of an embedded text: a row whose hash and model key
     * match the current text is fresh. The context header is part of it, so a header that changes or
     * goes away re-embeds the locale; a text without header hashes as it always did.
     */
    public static function contentHash(string $text, ?string $header = null): string
    {
        if ($header === null || $header === '') {
            return hash('sha256', $text);
        }

        return hash('sha256', $header . "\0" . $text);
    }

    /**
     * The context header a model declares for the text of a locale
     * ({@see \Laraplate\Core\Search\Traits\Searchable::embedHeader()}), as one line of at most
     * {@see HEADER_LIMIT} characters; null when the model declares none.
     */
    public static function headerFor(Model $model, string $locale): ?string
    {
        if (! method_exists($model, 'embedHeader')) {
            return null;
        }

        $header = $model->embedHeader($locale);

        if (! is_string($header)) {
            return null;
        }

        $header = mb_trim(mb_substr((string) preg_replace('/\s+/u', ' ', $header), 0, self::HEADER_LIMIT));

        return $header === '' ? null : $header;
    }

    /**
     * The `locale` stored with the rows of a locale's text: null for the default locale of a model
     * that is not translated, the locale otherwise.
     */
    public static function rowLocale(string $locale, string $defaultLocale, bool $isTranslated): ?string
    {
        return ($locale === $defaultLocale && ! $isTranslated) ? null : $locale;
    }

    /**
     * Whether syncing `$model` would embed nothing: every locale to embed already has rows of the
     * active embedding model with the current content hash. One model reload and one embeddings
     * query, the same freshness test {@see sync()} applies; false when the model has no text.
     */
    public function isUpToDate(Model $model, ?string $locale = null): bool
    {
        $fresh = $model->fresh() ?? $model;

        if (! $this->isEmbeddable($fresh) || ! method_exists($fresh, 'prepareDataToEmbedByLocale')) {
            return false;
        }

        $by_locale = $fresh->prepareDataToEmbedByLocale($locale);

        if ($by_locale === []) {
            return false;
        }

        $model_key = $this->registry->active()->key;
        $default_locale = LocaleContext::getDefault();
        $is_translated = class_uses_trait($fresh, HasTranslations::class);

        /** @phpstan-ignore method.notFound */
        $existing = ($locale === null ? $fresh->embeddings() : $fresh->embeddings()->forLocale($locale))->get();

        foreach ($by_locale as $loc => $text) {
            if (! is_string($text)) {
                continue;
            }

            $content_hash = self::contentHash($text, self::headerFor($fresh, (string) $loc));

            if (! self::hasFreshRow($existing, self::rowLocale((string) $loc, $default_locale, $is_translated), $model_key, $content_hash)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  iterable<Model>  $models
     * @param  bool  $announceCompletion  When true (per-model path) each stored
     *                                    model emits {@see ModelPreProcessingCompleted}
     *                                    so the finalize listener indexes it.
     *                                    The bulk path passes false because it
     *                                    writes the engine itself in one batch,
     *                                    and the completion event would trigger
     *                                    a redundant per-model index.
     * @param  bool  $reload  When true (per-model path) each model is reloaded with
     *                        fresh(), because a queued job may carry a stale snapshot.
     *                        The bulk path passes false: its models come straight from
     *                        the import query with embeddings (and translations)
     *                        eager-loaded, so reloading would re-query per model and
     *                        discard those eager loads.
     */
    public function sync(iterable $models, ?string $locale = null, bool $announceCompletion = true, bool $reload = true): void
    {
        $model_key = $this->registry->active()->key;
        $default_locale = LocaleContext::getDefault();

        // Pass 1: plan the stale (model, locale) work and collect every text
        // that must be embedded across all models.
        $plans = [];
        $texts = [];
        $headers = [];
        $text_index_by_hash = [];

        foreach ($models as $model) {
            $fresh = $reload ? ($model->fresh() ?? $model) : $model;

            if (! $this->isEmbeddable($fresh)) {
                continue;
            }

            $plan = $this->planModel($fresh, $locale, $model_key, $default_locale, $texts, $headers, $text_index_by_hash);

            if ($plan !== null) {
                $plans[] = $plan;
            }
        }

        // Pass 2: one batched (adaptive) embedding call for all stale texts. Headers are passed
        // only when a model declares one, so a run without any calls the service as it always did.
        $embedded = match (true) {
            $texts === [] => [],
            $headers === [] => $this->embeddingService->embedDocumentsBatch($texts),
            default => $this->embeddingService->embedDocumentsBatch($texts, $headers),
        };

        $this->ensureProfileIndex($plans);

        // Pass 3: persist per model, from the shared batch result.
        foreach ($plans as $plan) {
            $this->writePlan($plan, $model_key, $embedded, $announceCompletion);
        }
    }

    /**
     * @param  Collection<int, ModelEmbedding>  $existing
     */
    private static function hasFreshRow(Collection $existing, ?string $row_locale, string $model_key, string $content_hash): bool
    {
        return $existing->first(static fn (ModelEmbedding $row): bool => $row->locale === $row_locale
            && $row->model_key === $model_key
            && $row->content_hash === $content_hash) !== null;
    }

    /**
     * On pgvector the rows of a profile are searched through its own partial index, so it exists
     * before the first row of the profile is written (once per process and key). This is the writer
     * path ({@see IProfileVectorIndex::ensureOnce()}): it only creates a missing index, and never
     * drops one, also an invalid one that a parallel worker may still be building.
     *
     * @param  list<Plan>  $plans
     */
    private function ensureProfileIndex(array $plans): void
    {
        if (array_filter($plans, static fn (array $plan): bool => $plan['stale'] !== []) === []) {
            return;
        }

        $indexes = app(IProfileVectorIndex::class);
        $connection = new ModelEmbedding()->getConnection();

        if (! $indexes->supports($connection)) {
            return;
        }

        $profile = $this->registry->active();
        $indexes->ensureOnce($connection, $profile->key, $profile->dimensions, $profile->similarity);
    }

    /**
     * A stale text is embedded at most once: its vectors are copied from any other model
     * already embedded with the same text and embedding model (a duplicated media file, the
     * same caption twice), or shared with an identical text queued earlier in this run. Each
     * model still gets its own rows, so every copy stays an autonomous search result.
     *
     * @param  list<string>  $texts
     * @param  array<int, string>  $headers  Context header per index of `$texts`, for the texts that have one
     * @param  array<string, int>  $text_index_by_hash
     * @return Plan|null
     */
    private function planModel(Model $model, ?string $locale, string $model_key, string $default_locale, array &$texts, array &$headers, array &$text_index_by_hash): ?array
    {
        /** @phpstan-ignore method.notFound */
        $by_locale = $model->prepareDataToEmbedByLocale($locale);

        if ($by_locale === []) {
            return null;
        }

        $is_translated = class_uses_trait($model, HasTranslations::class);

        // Reuse the eager-loaded embeddings relation (bulk path) when present,
        // filtering in memory; only query per model when it is not loaded
        // (per-model path). The bulk path always passes $locale === null.
        if ($locale === null && $model->relationLoaded('embeddings')) {
            /** @var Collection<int, ModelEmbedding> $existing */
            $existing = $model->getRelation('embeddings');
        } else {
            $existing = ($locale === null
                /** @phpstan-ignore method.notFound */
                ? $model->embeddings()
                /** @phpstan-ignore method.notFound */
                : $model->embeddings()->forLocale($locale)
            )->get();
        }

        $stale = [];
        $processed_locales = [];

        foreach ($by_locale as $loc => $text) {
            if (! is_string($text)) {
                continue;
            }

            $row_locale = self::rowLocale((string) $loc, $default_locale, $is_translated);
            $processed_locales[] = $row_locale;
            $header = self::headerFor($model, (string) $loc);
            $content_hash = self::contentHash($text, $header);

            if (self::hasFreshRow($existing, $row_locale, $model_key, $content_hash)) {
                continue;
            }

            $vectors = $this->reusableVectors($model, $content_hash, $model_key);

            if ($vectors !== null) {
                $stale[] = ['row_locale' => $row_locale, 'content_hash' => $content_hash, 'text_index' => null, 'vectors' => $vectors];

                continue;
            }

            if (! array_key_exists($content_hash, $text_index_by_hash)) {
                $text_index_by_hash[$content_hash] = count($texts);

                if ($header !== null) {
                    $headers[count($texts)] = $header;
                }

                $texts[] = $text;
            }

            $stale[] = ['row_locale' => $row_locale, 'content_hash' => $content_hash, 'text_index' => $text_index_by_hash[$content_hash], 'vectors' => null];
        }

        return ['model' => $model, 'locale' => $locale, 'stale' => $stale, 'processed_locales' => $processed_locales, 'existing' => $existing];
    }

    /**
     * @param  Plan  $plan
     * @param  list<Document[]>  $embedded
     *
     * @throws EmbeddingDimensionMismatch when a vector's length differs from the active profile's dimensions
     */
    private function writePlan(array $plan, string $model_key, array $embedded, bool $announceCompletion): void
    {
        $model = $plan['model'];

        try {
            $profile = $this->registry->active();

            foreach ($plan['stale'] as $item) {
                $vectors = $item['text_index'] === null ? $item['vectors'] : array_map(
                    static fn (Document $document): mixed => $document->getEmbedding(),
                    $embedded[$item['text_index']],
                );

                // Checked before anything is deleted: a vector of the wrong length would be
                // rejected by the vector column or, worse, stored and never matched.
                foreach ($vectors as $vector) {
                    EmbeddingDimensionProbe::assertDimensions($profile, $vector);
                }

                /** @phpstan-ignore method.notFound */
                $model->embeddings()->forLocale($item['row_locale'])
                    ->where(function (Builder $query) use ($model_key): void {
                        $this->scopeToOwnedRows($query, $model_key);
                    })
                    ->delete();

                foreach ($vectors as $vector) {
                    /** @phpstan-ignore method.notFound */
                    $model->embeddings()->create([
                        'embedding' => $vector,
                        'locale' => $item['row_locale'],
                        'model_key' => $model_key,
                        'content_hash' => $item['content_hash'],
                    ]);
                }
            }

            if ($plan['locale'] === null) {
                // Orphan locales (present in DB but no longer in the plan) are found
                // from the pre-write snapshot: rows for stale locales are in
                // processed_locales and were already replaced above, so rejecting
                // processed locales leaves exactly the orphans to drop.
                $plan['existing']
                    ->reject(fn (ModelEmbedding $row): bool => in_array($row->locale, $plan['processed_locales'], true)
                        || ! $this->ownsRow($row, $model_key))
                    ->each(static fn (ModelEmbedding $row) => $row->delete());
            }

            // The bulk path serializes each model right after this via
            // toSearchableArray(), which prefers the loaded relation: refresh it so
            // a re-embedded model is indexed with its new vectors, not the stale
            // snapshot planModel() read.
            if ($plan['stale'] !== [] && $model->relationLoaded('embeddings')) {
                /** @phpstan-ignore method.notFound */
                $model->load('embeddings');
            }

            if ($announceCompletion) {
                event(new ModelPreProcessingCompleted($model, 'embeddings'));
            }
        } catch (Exception $exception) {
            Log::error('Embedding generation failed for model: ' . $model::class, [
                'model_id' => $model->getKey(),
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            throw $exception;
        }
    }

    /**
     * Rows a run for `$model_key` may replace or drop: its own, and those of a model that is
     * no longer a profile. The rows of another configured profile are left alone, so a run for
     * one profile does not remove the vectors another profile is still serving.
     */
    private function ownsRow(ModelEmbedding $row, string $model_key): bool
    {
        return $row->model_key === $model_key || ! in_array($row->model_key, $this->registry->keys(), true);
    }

    /**
     * @param  Builder<ModelEmbedding>|\Illuminate\Database\Eloquent\Relations\Relation<ModelEmbedding, *, *>  $query
     */
    private function scopeToOwnedRows(Builder|\Illuminate\Database\Eloquent\Relations\Relation $query, string $model_key): void
    {
        $query->where('model_key', $model_key)
            ->orWhereNull('model_key')
            ->orWhereNotIn('model_key', $this->registry->keys());
    }

    private function isEmbeddable(Model $model): bool
    {
        return is_callable([$model, 'prepareDataToEmbed'])
            && is_callable([$model, 'embeddings']);
    }

    /**
     * Vectors of the same text embedded by the same embedding model for another model, taken
     * from one source (model and locale) in chunk order; null when there is none.
     *
     * @return list<mixed>|null
     */
    private function reusableVectors(Model $model, string $content_hash, string $model_key): ?array
    {
        $source = ModelEmbedding::query()
            ->where('content_hash', $content_hash)
            ->where('model_key', $model_key)
            ->where(static function (Builder $query) use ($model): void {
                $query->where('model_type', '!=', $model->getMorphClass())
                    ->orWhere('model_id', '!=', $model->getKey());
            })
            ->orderBy('id')
            ->first();

        if (! $source instanceof ModelEmbedding) {
            return null;
        }

        return array_values(ModelEmbedding::query()
            ->where('model_type', $source->model_type)
            ->where('model_id', $source->model_id)
            ->where('locale', $source->locale)
            ->where('content_hash', $content_hash)
            ->where('model_key', $model_key)
            ->orderBy('id')
            ->get()
            ->map(static fn (ModelEmbedding $row): mixed => $row->embedding)
            ->all());
    }
}
