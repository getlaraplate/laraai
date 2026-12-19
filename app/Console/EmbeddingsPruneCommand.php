<?php

declare(strict_types=1);

namespace Laraplate\AI\Console;

use Illuminate\Console\Command;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchStore;
use Laraplate\AI\Ai\Embeddings\Switching\RetiredEmbeddings;
use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Search\Contracts\IProfileVectorIndex;
use Override;

/**
 * Deletes stored embeddings nobody uses, in chunks ({@see RetiredEmbeddings}): the rows of one model
 * key (`--model-key`: a model removed from config, an abandoned switch), or with `--retired` every row
 * that is not of the serving model, rows with no key included, which is what the activation of a
 * switch hands to `DeleteRetiredEmbeddingsJob` and what recovers a delete cut short. On pgvector the
 * index of every deleted key is dropped. It refuses the active model and any key while a switch is
 * running; `--retired` also refuses while a switch is failed, since its target's rows are not of the
 * serving model yet.
 */
final class EmbeddingsPruneCommand extends Command
{
    #[Override]
    protected $signature = 'ai:embeddings:prune
                            {--model-key= : The model key whose embedding rows are deleted, e.g. openai_compatible:intfloat/multilingual-e5-small}
                            {--retired : Delete every row that is not of the serving model, rows with no model key included}';

    #[Override]
    protected $description = 'Delete the stored embeddings of a model key nobody uses, or with --retired of every model but the serving one; refuses the active model and a running switch <fg=magenta>(✨ Laraplate\AI)</fg=magenta>';

    public function handle(EmbeddingModelRegistry $registry, EmbeddingSwitchStore $store, RetiredEmbeddings $retired): int
    {
        $option = $this->option('model-key');
        $modelKey = is_string($option) ? mb_trim($option) : '';
        $allRetired = (bool) $this->option('retired');

        if ($allRetired && $modelKey !== '') {
            $this->error('Pass either --model-key or --retired, not both. Nothing was deleted.');

            return self::FAILURE;
        }

        if (! $allRetired && $modelKey === '') {
            $this->error('Pass the model key to prune with --model-key, or --retired for every model but the serving one.');

            return self::FAILURE;
        }

        $active = $registry->activeKey();

        if ($modelKey === $active) {
            $this->error("\"{$modelKey}\" is the active embedding model: its rows serve vector search. Nothing was deleted.");

            return self::FAILURE;
        }

        $state = $store->get();

        if ($allRetired && $state->status !== 'idle') {
            $this->error("An embedding model switch is {$state->status} (phase {$state->phase}, target {$state->target}): its target's rows are not served yet, so --retired would delete them. Finish it with ai:embeddings:switch --resume, or give it up with --abandon, then prune. Nothing was deleted.");

            return self::FAILURE;
        }

        if ($state->status === 'running') {
            $this->error("An embedding model switch is running (phase {$state->phase}, target {$state->target}): prune once it ends. Nothing was deleted.");

            return self::FAILURE;
        }

        if ($allRetired) {
            $keys = RetiredEmbeddings::keysIn(RetiredEmbeddings::notOf($active));
            $deleted = $retired->delete(RetiredEmbeddings::notOf($active))['deleted'];
            $what = 'every model but "' . $active . '"';
        } else {
            $keys = [$modelKey];
            $deleted = $retired->delete(ModelEmbedding::query()->producedBy($modelKey))['deleted'];
            $what = "\"{$modelKey}\"";
        }

        $indexes = app(IProfileVectorIndex::class);
        $connection = new ModelEmbedding()->getConnection();

        if ($indexes->supports($connection)) {
            foreach ($keys as $key) {
                $indexes->drop($connection, $key);
            }
        }

        $this->info("Deleted {$deleted} embedding row(s) of {$what}.");

        return self::SUCCESS;
    }
}
