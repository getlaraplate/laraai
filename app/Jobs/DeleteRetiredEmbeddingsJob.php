<?php

declare(strict_types=1);

namespace Laraplate\AI\Jobs;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchStore;
use Laraplate\AI\Ai\Embeddings\Switching\RetiredEmbeddings;
use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Search\Contracts\IProfileVectorIndex;
use Throwable;

/**
 * Deletes the rows of retired embedding model keys, and the rows with no key, after the activation
 * of an embedding model switch; on pgvector it then drops the retired keys' indexes. Each run deletes
 * in chunks for at most {@see self::BUDGET_SECONDS} (inside its {@see self::TIMEOUT_SECONDS} timeout)
 * and dispatches itself again until no row is left, so the delete survives a worker restart and
 * never holds one run for the size of the corpus. The first run fixes the highest embedding id as a
 * ceiling and every follow-up carries it, so rows written after the delete started are never touched.
 * It runs on the switch queue
 * ({@see SwitchEmbeddingModelJob::QUEUE}). A key that serves search again, or that a running or failed
 * switch targets, is never deleted: a later switch back to it keeps its rows.
 *
 * Unique until processing, by its set of keys: a run dispatched while another is queued is dropped,
 * and the run being processed can still queue its follow-up. A delete cut short for good (its tries
 * spent) leaves rows no query reads; `ai:embeddings:prune --retired` removes them.
 */
final class DeleteRetiredEmbeddingsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * The seconds one run deletes for before it hands over to the next.
     */
    public const int BUDGET_SECONDS = 600;

    public const int TIMEOUT_SECONDS = 900;

    /**
     * How long a run may be retried after it is queued.
     */
    private const int RETRY_FOR_SECONDS = 3600;

    public int $timeout = self::TIMEOUT_SECONDS;

    public bool $failOnTimeout = true;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120];

    /**
     * A queued run lost before it was processed frees its uniqueness after this long.
     */
    public int $uniqueFor = 3600;

    /**
     * @param  list<string>  $modelKeys  The retired model keys whose rows are deleted
     * @param  int|null  $ceilingId  The highest embedding id when the first run started; null on the first run,
     *                               which captures it. Every follow-up carries it, so rows a later switch writes
     *                               during the delete (same key, or no key) are never deleted.
     */
    public function __construct(
        public readonly array $modelKeys,
        public readonly int $budgetSeconds = self::BUDGET_SECONDS,
        public readonly ?int $ceilingId = null,
    ) {
        $this->onQueue(SwitchEmbeddingModelJob::QUEUE);
    }

    public function uniqueId(): string
    {
        $keys = $this->modelKeys;
        sort($keys);

        return sha1(implode("\n", $keys));
    }

    public function retryUntil(): CarbonInterface
    {
        return now()->addSeconds(self::RETRY_FOR_SECONDS);
    }

    public function handle(RetiredEmbeddings $retired, EmbeddingModelRegistry $registry, EmbeddingSwitchStore $store): void
    {
        $keys = $this->stillRetired($registry, $store);
        $ceiling = $this->ceilingId ?? RetiredEmbeddings::ceiling();

        if (! $retired->delete(RetiredEmbeddings::ofKeys($keys)->where('id', '<=', $ceiling), $this->budgetSeconds)['finished']) {
            self::dispatch($this->modelKeys, $this->budgetSeconds, $ceiling);

            return;
        }

        $this->dropIndexes($keys);
    }

    /**
     * The keys of this run that no one needs: not the serving model, not the target of a switch
     * that is running or failed.
     *
     * @return list<string>
     */
    private function stillRetired(EmbeddingModelRegistry $registry, EmbeddingSwitchStore $store): array
    {
        $state = $store->get();
        $kept = [$registry->activeKey()];

        if ($state->status !== 'idle' && $state->target !== null) {
            $kept[] = $state->target;
        }

        return array_values(array_diff($this->modelKeys, $kept));
    }

    /**
     * On pgvector the index of every key whose rows are gone goes with them. A failed drop leaves an
     * unused index and is logged with the command that retries it.
     *
     * @param  list<string>  $modelKeys
     */
    private function dropIndexes(array $modelKeys): void
    {
        $indexes = app(IProfileVectorIndex::class);
        $connection = new ModelEmbedding()->getConnection();

        if ($modelKeys === [] || ! $indexes->supports($connection)) {
            return;
        }

        foreach ($modelKeys as $modelKey) {
            try {
                $indexes->drop($connection, $modelKey);
            } catch (Throwable $exception) {
                Log::warning("Could not drop the vector index of \"{$modelKey}\" after the embedding model switch; run ai:embeddings:prune --model-key={$modelKey} to retry: {$exception->getMessage()}");
            }
        }
    }
}
