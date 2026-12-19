<?php

declare(strict_types=1);

namespace Laraplate\AI\Ai\Embeddings\Switching;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelProfile;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Jobs\GenerateEmbeddingsJob;
use Laraplate\AI\Jobs\IndexDocumentsChunkJob;
use Laraplate\Core\Search\Support\VectorProfileContext;
use Throwable;

/**
 * Advances a running embedding model switch one phase at a time, in order: `preflight`,
 * `embeddings`, `indexes`, `verify`, `activate`. The persisted state is the only memory between
 * steps, so a worker restart loses nothing: `SwitchEmbeddingModelJob` calls {@see self::advance()}
 * and dispatches itself again while {@see self::canAdvance()} holds. Every step writes the state,
 * which is also the heartbeat {@see EmbeddingSwitchState::isInterrupted()} reads. The write goes
 * through {@see EmbeddingSwitchStore::update()} and keeps the chunks completed while the step ran.
 *
 * Three phases wait on queued work. `embeddings` dispatches `GenerateEmbeddingsJob` with the target
 * for the records still missing a row of it, a batch per round, then stays in the phase until none
 * with embeddable text is missing one. `indexes` prepares the indexes in one step and stores a chunk
 * plan (model documents and, when a switch rebuilds them, documentation documents), then dispatches
 * one `IndexDocumentsChunkJob` per pending chunk and stays in the phase until none is pending;
 * `verify` plans, dispatches and waits for its refresh the same way, then checks. While the queue of
 * the phase's jobs holds work the phase waits; when it is empty and work is still missing, it
 * dispatches what is missing again: `embeddings` fails after {@see self::MAX_EMBEDDING_ROUNDS} idle
 * rounds in a row or past its round cap ({@see self::embed()}), a chunked phase after
 * {@see self::MAX_CHUNK_ROUNDS} rounds, naming what is missing. A chunked phase also fails
 * when its queue holds jobs and no chunk was written for {@see self::chunkStallSeconds()}: a missing
 * or dead `embeddings-index` worker would otherwise keep the switch waiting, and since every waiting
 * pass writes the state, the switch would never count as interrupted. The waiting passes keep
 * writing `updatedAt`, so {@see EmbeddingSwitchState::isInterrupted()} still means that the switch
 * job itself is lost; the stall is a failure of the phase, which `--resume` and `--abandon` accept.
 *
 * Every phase runs with the target's vector profile pinned ({@see VectorProfileContext::using()}),
 * so the embeddable models are discovered, counted and indexed for the target whether or not the
 * embeddings feature is on: a model is embeddable only while a vector profile is in force.
 *
 * A check that does not hold fails the switch in its phase ({@see EmbeddingSwitchPhaseFailed}).
 * Any other error propagates, so the job retries it and records it once its tries are spent.
 * The serving model and the previous model's rows are left as they are, and vector search stays
 * suspended while the state is `failed` ({@see EmbeddingSwitchStore::isSwitching()}).
 */
final readonly class EmbeddingSwitchOrchestrator
{
    /**
     * The phases this orchestrator knows how to complete.
     */
    public const array HANDLED_PHASES = ['preflight', 'embeddings', 'indexes', 'verify', 'activate'];

    public const int MAX_EMBEDDING_ROUNDS = 3;

    public const int MAX_CHUNK_ROUNDS = 3;

    /**
     * The config key of the longest time a chunked phase waits on a non-empty chunk queue without a
     * chunk written before it fails.
     */
    public const string CHUNK_STALL_CONFIG = 'ai.features.embeddings.index_chunk_stall_seconds';

    /**
     * Above the longest one chunk may legitimately take with the single shipped worker: 3 tries of
     * up to {@see IndexDocumentsChunkJob::TIMEOUT_SECONDS} (240 s) plus the backoff of 10 and 30 s,
     * 760 s, is about 3 times the supervisor timeout of 300 s.
     */
    public const int DEFAULT_CHUNK_STALL_SECONDS = 900;

    public function __construct(
        private EmbeddingSwitchStore $store,
        private EmbeddingModelRegistry $registry,
        private EmbeddingSwitchCorpus $corpus,
        private EmbeddingSwitchIndexes $indexes,
        private EmbeddingSwitchVerifier $verifier,
        private EmbeddingSwitchActivation $activation,
    ) {}

    /**
     * Runs the current phase of a running switch and stores the next state; returns the state
     * unchanged when the switch is not running.
     */
    public function advance(): EmbeddingSwitchState
    {
        $state = $this->store->get();

        if (! $this->canAdvance($state)) {
            return $state;
        }

        try {
            $target = $this->target($state);

            if ($state->phase === 'activate') {
                return $this->activation->activate($target);
            }

            $next = VectorProfileContext::using($target->vectorProfile(), fn (): EmbeddingSwitchState => match ($state->phase) {
                'preflight' => $this->completePreflight($state),
                'embeddings' => $this->embed($state),
                'indexes' => $this->rebuildIndexes($state),
                'verify' => $this->verify($state),
                default => throw new EmbeddingSwitchPhaseFailed("The switch is in an unknown phase [{$state->phase}]."),
            });
        } catch (EmbeddingSwitchPhaseFailed $failure) {
            return $this->fail($failure->getMessage());
        }

        return $this->commit($state, $next->with(updatedAt: now()->toIso8601String()));
    }

    public function canAdvance(EmbeddingSwitchState $state): bool
    {
        return $state->status === 'running' && in_array($state->phase, self::HANDLED_PHASES, true);
    }

    /**
     * `ai.features.embeddings.index_chunk_stall_seconds`; below 1 or not a number falls back to
     * {@see self::DEFAULT_CHUNK_STALL_SECONDS}.
     */
    public function chunkStallSeconds(): int
    {
        $configured = config(self::CHUNK_STALL_CONFIG);

        return is_numeric($configured) && (int) $configured >= 1 ? (int) $configured : self::DEFAULT_CHUNK_STALL_SECONDS;
    }

    /**
     * Marks the switch failed in its current phase. The serving model is left as it is and vector
     * search stays suspended: the serving model is intact and the indexes may be half rebuilt.
     */
    public function fail(string $error): EmbeddingSwitchState
    {
        return $this->store->update(static fn (EmbeddingSwitchState $state): EmbeddingSwitchState => $state->status === 'running'
            ? $state->with(status: 'failed', error: $error, updatedAt: now()->toIso8601String())
            : $state);
    }

    /**
     * Stores `$next`, computed from `$snapshot`, keeping the chunks completed since the snapshot was
     * read. When the stored switch is no longer the one the step ran for (resumed, abandoned, failed
     * meanwhile), the stored state wins and `$next` is dropped.
     */
    private function commit(EmbeddingSwitchState $snapshot, EmbeddingSwitchState $next): EmbeddingSwitchState
    {
        return $this->store->update(static function (EmbeddingSwitchState $fresh) use ($snapshot, $next): EmbeddingSwitchState {
            if ($fresh->status !== 'running' || $fresh->phase !== $snapshot->phase || $fresh->target !== $snapshot->target || $fresh->startedAt !== $snapshot->startedAt) {
                return $fresh;
            }

            return $next->withCompletionsSince($snapshot, $fresh);
        });
    }

    /**
     * The command has verified the target before storing the state; what is left is to count the
     * records of the embeddings phase.
     */
    private function completePreflight(EmbeddingSwitchState $state): EmbeddingSwitchState
    {
        return $state->with(
            phase: 'embeddings',
            total: $this->corpus->recordCount(),
            done: 0,
            rounds: 0,
            error: null,
        );
    }

    /**
     * One round of the `embeddings` phase, counted in records. The queue is checked before anything
     * is counted: while the previous round still runs, a pass costs no query on the corpus. Then:
     *
     * - `total` and `done` are counted with aggregates; `total` leaves out the records known to have
     *   no embeddable text (`unembeddable`), which never get a row.
     * - The records missing a row are walked from where the previous round stopped
     *   ({@see EmbeddingSwitchCorpus::missing()}), up to {@see EmbeddingSwitchCorpus::dispatchBatch()}
     *   of them with embeddable text; records with none take no slot. A walk that reaches the end
     *   starts the next sweep from the beginning, which finds again what an earlier round could not
     *   embed. The phase is done when a sweep from the beginning finds nothing.
     * - Rows written before their record was edited are found by a bounded scan, at most one batch of
     *   records per round from a stored cursor ({@see EmbeddingSwitchCorpus::staleRecords()}), which
     *   `--resume` keeps; a switch whose first round finds no row of the target skips it.
     * - A round is idle when none of the missing records dispatched by the previous one gained a row
     *   of the target, whatever else grew meanwhile; {@see self::MAX_EMBEDDING_ROUNDS} idle rounds in
     *   a row fail the phase, and so does a round past `maxRounds`, set on the first round to
     *   `ceil(total / batch) * 2 + 3`.
     *
     * A pass with `rounds` at 0 (the first of the phase, or of a resume) starts the round counting
     * again; the cursors and the counter of unembeddable records stay. A `maxRounds` of 0 (a state
     * stored before the cap existed) is computed on the next pass.
     *
     * @throws EmbeddingSwitchPhaseFailed
     */
    private function embed(EmbeddingSwitchState $state): EmbeddingSwitchState
    {
        if ($state->rounds > 0 && Queue::size(GenerateEmbeddingsJob::QUEUE) > 0) {
            return $state;
        }

        $target = $this->target($state)->key;
        $batch = EmbeddingSwitchCorpus::dispatchBatch();
        $progress = $this->corpus->progress($target);

        $cap = (int) ceil($progress['total'] / $batch) * 2 + 3;

        // A state stored before the cap existed loads it as 0: it is computed now, not taken as a cap.
        $state = $state->rounds === 0
            ? $state->with(idleRounds: 0, dispatched: [], dispatchedRows: 0, maxRounds: $cap)
            : $state->with(idleRounds: $this->idleRounds($state, $target), maxRounds: $state->maxRounds === 0 ? $cap : $state->maxRounds);

        [$stale, $staleCursor, $staleScanDone] = $this->scanStale($state, $target, $batch, $progress['done']);
        $walk = $this->walkMissing($state, $target, $batch);
        $pending = $walk['pending'];
        $staleOnly = array_values(array_filter($stale, static fn (array $record): bool => ! in_array($record, $pending, true)));
        $total = max(0, $progress['total'] - $walk['unembeddable']);

        $counted = $state->with(
            total: $total,
            done: min($total, max(0, $progress['done'] - count($staleOnly))),
            unembeddable: $walk['unembeddable'],
            sweepUnembeddable: $walk['sweep'],
            pendingCursor: $walk['next'],
            staleCursor: $staleCursor,
            staleScanDone: $staleScanDone,
        );

        if ($pending === [] && $staleOnly === [] && $staleScanDone) {
            return $this->afterEmbeddings($counted);
        }

        if ($pending !== [] && $counted->idleRounds >= self::MAX_EMBEDDING_ROUNDS) {
            throw new EmbeddingSwitchPhaseFailed(count($pending) . " record(s) still have no embedding of \"{$target}\" after " . self::MAX_EMBEDDING_ROUNDS . ' rounds without progress: ' . EmbeddingSwitchCorpus::describe($pending));
        }

        if ($state->rounds >= $counted->maxRounds) {
            $listed = $pending === [] ? $staleOnly : $pending;

            throw new EmbeddingSwitchPhaseFailed(count($listed) . " record(s) still have no fresh embedding of \"{$target}\" after {$counted->maxRounds} rounds, the most this phase runs: " . EmbeddingSwitchCorpus::describe($listed));
        }

        $dispatched = [];

        foreach ($pending as $record) {
            $dispatched[$record['class']][] = $record['key'];
        }

        // Counted before the jobs run: on the sync connection they write their rows while dispatched.
        $rows = $this->corpus->rowsOf($target, $dispatched);

        $this->dispatchEmbeddings($this->corpus->hydrate([...$pending, ...$staleOnly]), $target);

        return $counted->with(rounds: $state->rounds + 1, dispatched: $dispatched, dispatchedRows: $rows);
    }

    /**
     * The idle rounds in a row once the previous round is measured: back to 0 when one of the
     * missing records it dispatched gained a row of the target, one more when none did. A round
     * that dispatched no missing record (only stale ones, or nothing) is not measured.
     */
    private function idleRounds(EmbeddingSwitchState $state, string $target): int
    {
        if ($state->dispatched === []) {
            return $state->idleRounds;
        }

        return $state->dispatchedRows < $this->corpus->rowsOf($target, $state->dispatched) ? 0 : $state->idleRounds + 1;
    }

    /**
     * The next slice of the scan for stale rows: the stale records found, the cursor to store and
     * whether the scan is done. A switch with no row of the target at the start of its scan has
     * nothing stale and skips it.
     *
     * @return array{0: list<array{class: class-string<Model>, key: int|string}>, 1: array{class: string, key: int|string}|null, 2: bool}
     */
    private function scanStale(EmbeddingSwitchState $state, string $target, int $batch, int $done): array
    {
        if ($state->staleScanDone) {
            return [[], $state->staleCursor, true];
        }

        if ($state->staleCursor === null && $done === 0) {
            return [[], null, true];
        }

        $scan = $this->corpus->staleRecords($target, $batch, $state->staleCursor);

        return [$scan['stale'], $scan['next'], $scan['next'] === null];
    }

    /**
     * The missing records of this round, walked from the stored cursor, with the counters of records
     * with no embeddable text: `sweep` for the sweep under way, `unembeddable` the best known count
     * (the last complete sweep's, or the running one when higher). A walk that finds nothing past the
     * cursor starts a new sweep from the beginning at once.
     *
     * @return array{pending: list<array{class: class-string<Model>, key: int|string}>, next: array{class: string, key: int|string}|null, unembeddable: int, sweep: int}
     */
    private function walkMissing(EmbeddingSwitchState $state, string $target, int $batch): array
    {
        $cursor = $state->pendingCursor;
        $walk = $this->corpus->missing($target, $batch, $cursor);
        $sweep = ($cursor === null ? 0 : $state->sweepUnembeddable) + $walk['unembeddable'];

        if ($walk['pending'] === [] && $walk['next'] === null && $cursor !== null) {
            $walk = $this->corpus->missing($target, $batch);
            $sweep = $walk['unembeddable'];
        }

        if ($walk['next'] === null) {
            return ['pending' => $walk['pending'], 'next' => null, 'unembeddable' => $sweep, 'sweep' => 0];
        }

        return ['pending' => $walk['pending'], 'next' => $walk['next'], 'unembeddable' => max($state->unembeddable, $sweep), 'sweep' => $sweep];
    }

    /**
     * Dispatches a full per-locale embedding of each record with the target. A dispatch that throws
     * (a synchronous job that failed, a queue that refused it) is logged: the record is still
     * missing at the next pass and is dispatched again in the next round.
     *
     * @param  list<Model>  $records
     */
    private function dispatchEmbeddings(array $records, string $target): void
    {
        foreach ($records as $record) {
            try {
                app(Dispatcher::class)->dispatch(new GenerateEmbeddingsJob($record->withoutRelations(), null, $target));
            } catch (Throwable $exception) {
                Log::warning('Embedding model switch: could not embed a record with the target', [
                    'model' => $record::class,
                    'model_id' => $record->getKey(),
                    'target' => $target,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * The phase after the embeddings. Normally `indexes`; a switch resumed after its `verify` refresh
     * ran out of rounds goes back to `verify`, which plans the refresh again: the indexes are not
     * the problem there, and a full refresh also rewrites documents of records edited while the
     * switch was failed.
     */
    private function afterEmbeddings(EmbeddingSwitchState $state): EmbeddingSwitchState
    {
        // A later entry into the phase (a resumed index build or verification) sweeps and scans again.
        $state = $state->with(
            pendingCursor: null,
            sweepUnembeddable: 0,
            staleCursor: null,
            staleScanDone: false,
            idleRounds: 0,
            maxRounds: 0,
            dispatched: [],
            dispatchedRows: 0,
        );

        if ($state->chunkPhase === 'verify' && $state->pendingChunks !== []) {
            return $state->with(phase: 'verify', rounds: 0, chunkPhase: null, pendingChunks: [], chunksTotal: 0, chunksDone: 0);
        }

        return $state->with(phase: 'indexes', rounds: 0);
    }

    /**
     * Without a plan of its own, prepares the indexes (once-only work, in this step) and stores the
     * chunk plan; with one, dispatches and waits for its chunks. A plan left by a failed or
     * interrupted run is kept, so a resumed switch writes only the chunks still pending.
     */
    private function rebuildIndexes(EmbeddingSwitchState $state): EmbeddingSwitchState
    {
        $target = $this->target($state);

        if ($state->chunkPhase !== 'indexes') {
            $this->indexes->prepare($target, $this->activeDimensions());

            return $state->withChunkPlan('indexes', $this->indexes->plan(withDocumentation: true));
        }

        if ($state->pendingChunks === []) {
            return $state->withoutChunkPlan()->with(phase: 'verify', rounds: 0);
        }

        return $this->awaitChunks($state, $target);
    }

    /**
     * Rewrites every document with the target's vectors first, in chunks, then checks. A record
     * edited after the `indexes` phase is embedded with the target (the switch runs), but the normal
     * pipeline writes its document with the rows of the serving model, which is still the previous
     * one; the refresh replaces those documents, also when a switch left failed in `verify` is
     * resumed days later. A record edited between its chunk of the refresh and the activation keeps
     * such a document until it is saved again.
     */
    private function verify(EmbeddingSwitchState $state): EmbeddingSwitchState
    {
        $target = $this->target($state);

        if ($state->chunkPhase !== 'verify') {
            return $state->withChunkPlan('verify', $this->indexes->plan());
        }

        if ($state->pendingChunks !== []) {
            return $this->awaitChunks($state, $target);
        }

        $this->verifier->verify($target);

        return $state->with(phase: 'activate');
    }

    /**
     * Waits while the chunk queue holds jobs (after the first dispatch), failing when no chunk was
     * written for {@see self::chunkStallSeconds()}; otherwise dispatches every chunk still pending,
     * up to {@see self::MAX_CHUNK_ROUNDS} rounds, then fails naming them. Before that failure the
     * stored plan is read again: the last chunk may have been written after this pass read the state.
     *
     * @throws EmbeddingSwitchPhaseFailed
     */
    private function awaitChunks(EmbeddingSwitchState $state, EmbeddingModelProfile $target): EmbeddingSwitchState
    {
        if ($state->rounds > 0) {
            $queued = Queue::size(IndexDocumentsChunkJob::QUEUE);

            if ($queued > 0) {
                return $this->waitForChunks($state, $queued);
            }
        }

        if ($state->rounds >= self::MAX_CHUNK_ROUNDS) {
            $current = $state->withCompletionsSince($state, $this->store->get());

            if ($current->pendingChunks === []) {
                return $current;
            }

            throw new EmbeddingSwitchPhaseFailed(count($current->pendingChunks) . " of {$current->chunksTotal} index chunk(s) of the {$current->phase} phase were not written after " . self::MAX_CHUNK_ROUNDS . ' rounds (see the IndexDocumentsChunkJob errors in the log): ' . EmbeddingSwitchState::describeChunks($current->pendingChunks) . '. Run ai:embeddings:switch --resume to write them again');
        }

        foreach ($state->pendingChunks as $id => $chunk) {
            try {
                app(Dispatcher::class)->dispatch(new IndexDocumentsChunkJob((string) $state->phase, $target->key, $id, $chunk));
            } catch (Throwable $exception) {
                Log::warning('Embedding model switch: could not write an index chunk', [
                    'phase' => $state->phase,
                    'chunk' => $id,
                    'target' => $target->key,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $state->with(rounds: $state->rounds + 1, chunkProgressAt: now()->toIso8601String());
    }

    /**
     * The state of a pass that waits on `$queued` chunk jobs, or a failure when no chunk was written
     * for {@see self::chunkStallSeconds()} since the last dispatch or the last chunk written. A plan
     * stored before that time was recorded starts counting now.
     *
     * @throws EmbeddingSwitchPhaseFailed
     */
    private function waitForChunks(EmbeddingSwitchState $state, int $queued): EmbeddingSwitchState
    {
        if ($state->chunkProgressAt === null) {
            return $state->with(chunkProgressAt: now()->toIso8601String());
        }

        $stall = $this->chunkStallSeconds();

        try {
            $idle = Date::parse($state->chunkProgressAt)->diffInSeconds(Date::now(), absolute: false);
        } catch (Throwable) {
            return $state->with(chunkProgressAt: now()->toIso8601String());
        }

        if ($idle <= $stall) {
            return $state;
        }

        throw new EmbeddingSwitchPhaseFailed("no index chunk was written for {$stall} s while the " . IndexDocumentsChunkJob::QUEUE . " queue holds {$queued} job(s) ({$state->chunksDone} of {$state->chunksTotal} chunk(s) of the {$state->phase} phase written): check that a worker runs on " . IndexDocumentsChunkJob::QUEUE . ' (Horizon supervisor-embeddings-index), then run ai:embeddings:switch --resume');
    }

    /**
     * @throws EmbeddingSwitchPhaseFailed when the stored target is no longer a profile
     */
    private function target(EmbeddingSwitchState $state): EmbeddingModelProfile
    {
        try {
            return $this->registry->get((string) $state->target);
        } catch (InvalidArgumentException $exception) {
            throw new EmbeddingSwitchPhaseFailed($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * The dimensions of the serving model: what an index whose engine cannot report its mapping is
     * assumed to hold.
     */
    private function activeDimensions(): ?int
    {
        try {
            return $this->registry->get($this->registry->activeKey())->dimensions;
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
