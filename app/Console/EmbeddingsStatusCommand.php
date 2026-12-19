<?php

declare(strict_types=1);

namespace Laraplate\AI\Console;

use Illuminate\Console\Command;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchState;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchStore;
use Override;

/**
 * Prints where an embedding model switch stands, the same information the settings page shows.
 */
final class EmbeddingsStatusCommand extends Command
{
    #[Override]
    protected $signature = 'ai:embeddings:status';

    #[Override]
    protected $description = 'Show the state of the embedding model switch and its counts <fg=magenta>(✨ Laraplate\AI)</fg=magenta>';

    public function handle(EmbeddingSwitchStore $store, EmbeddingModelRegistry $registry): int
    {
        $state = $store->get();

        $this->table(['', ''], [
            ['active model', $registry->activeKey()],
            ['status', $state->isInterrupted()
                ? 'running (interrupted: no progress for over ' . intdiv(EmbeddingSwitchState::INTERRUPTED_AFTER_SECONDS, 60) . ' minutes; run ai:embeddings:switch --resume or --abandon)'
                : $state->status],
            ['last progress', $state->updatedAt ?? '-'],
            ['phase', $state->phase ?? '-'],
            ['target', $state->target ?? '-'],
            ['previous', $state->previous ?? '-'],
            ['progress', "{$state->done}/{$state->total} records"],
            ['index chunks', $state->chunkPhase === null ? '-' : "{$state->chunksDone}/{$state->chunksTotal} written ({$state->chunkPhase} phase, " . count($state->pendingChunks) . ' pending, round ' . $state->rounds . ')'],
            ['started at', $state->startedAt ?? '-'],
            ['error', $state->error ?? '-'],
        ]);

        return self::SUCCESS;
    }
}
