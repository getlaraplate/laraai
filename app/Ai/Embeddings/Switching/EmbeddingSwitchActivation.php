<?php

declare(strict_types=1);

namespace Laraplate\AI\Ai\Embeddings\Switching;

use Illuminate\Support\Facades\Log;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelProfile;
use Laraplate\AI\Jobs\DeleteRetiredEmbeddingsJob;
use Laraplate\AI\Services\EmbeddingVectorSearchAvailability;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Search\Services\VectorSearchAvailability;
use Throwable;

/**
 * The `activate` phase of an embedding model switch, in one step: the target becomes the model
 * that serves search (`features.embeddings.serving_model`, and the chosen model
 * `features.embeddings.model`), the switch is idle again, which resumes vector search, and the delete
 * of the rows of every other model is handed to {@see DeleteRetiredEmbeddingsJob} on the switch queue,
 * which deletes them in chunks within a time budget, dispatches itself again until none is left and
 * then drops their pgvector indexes. Nothing is written under Core's settings: the vector profile is
 * the serving model's. Repeating it after a failure halfway is harmless: the settings are written in
 * one transaction with the same values, and the delete is idempotent. The state stays `running`
 * until the settings are written, so jobs that run meanwhile still embed with the target and vector
 * search stays suspended.
 */
final readonly class EmbeddingSwitchActivation
{
    private const string SERVING_MODEL_SETTING = 'features.embeddings.serving_model';

    /**
     * The settings written together.
     */
    private const array SETTINGS = [
        self::SERVING_MODEL_SETTING,
        'features.embeddings.model',
    ];

    public function __construct(private EmbeddingSwitchStore $store) {}

    public function activate(EmbeddingModelProfile $target): EmbeddingSwitchState
    {
        $this->writeSettings($target);

        $idle = EmbeddingSwitchState::idle()->with(updatedAt: now()->toIso8601String());
        $this->store->put($idle);

        app(VectorSearchAvailability::class)->forget();
        EmbeddingVectorSearchAvailability::forget($target->key);

        $this->retire(RetiredEmbeddings::keysIn(RetiredEmbeddings::notOf($target->key)));

        return $idle;
    }

    /**
     * Hands the rows of `$modelKeys` (and those with no key) to the delete job. Search never reads
     * them meanwhile: the settings written first name the target as the serving model, and every
     * vector query filters on the serving model's `model_key`. A job that cannot be queued is logged
     * with the command that does the same work: the activation is done.
     *
     * @param  list<string>  $modelKeys
     */
    private function retire(array $modelKeys): void
    {
        try {
            DeleteRetiredEmbeddingsJob::dispatch($modelKeys);
        } catch (Throwable $exception) {
            Log::warning('Could not queue the delete of the embeddings of the previous model after the embedding model switch; run ai:embeddings:prune --retired to delete them: ' . $exception->getMessage());
        }
    }

    /**
     * Writes the target into the settings in one transaction; the cache and runtime config are
     * flushed after the commit, and resynchronised from the database when the transaction rolls
     * back (the observer has already pushed the values that were not kept).
     */
    private function writeSettings(EmbeddingModelProfile $target): void
    {
        $connection = new Setting()->getConnection();

        try {
            $connection->transaction(function () use ($target): void {
                Setting::writeManaged(self::SERVING_MODEL_SETTING, $target->key);
                $this->store->recordTarget($target->key);
                $this->store->flushAfterCommit(self::SETTINGS);
            });
        } catch (Throwable $exception) {
            $this->store->resync(self::SETTINGS);

            throw $exception;
        }
    }
}
