<?php

declare(strict_types=1);

namespace Laraplate\AI\Ai\Embeddings\Switching;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection as BaseCollection;
use Laraplate\Core\Models\ModelEmbedding;

/**
 * Deletes embedding rows nobody serves any more: the rows of retired model keys (the previous model
 * after a switch, a model removed from config) and the rows with no key at all. Rows go by primary
 * key, {@see self::CHUNK} per statement, each chunk in its own short transaction on the embeddings'
 * connection, so no statement or lock grows with the corpus. Search never reads these rows meanwhile:
 * every vector query filters on the serving model's `model_key`
 * ({@see \Laraplate\Core\Search\Engines\DatabaseEngine}). Used by `DeleteRetiredEmbeddingsJob` after an
 * activation and by `ai:embeddings:prune`.
 */
final readonly class RetiredEmbeddings
{
    public const int CHUNK = 5000;

    /**
     * The rows of `$modelKeys` and the rows with no key.
     *
     * @param  list<string>  $modelKeys
     * @return Builder<ModelEmbedding>
     */
    public static function ofKeys(array $modelKeys): Builder
    {
        return ModelEmbedding::query()->where(static function (Builder $query) use ($modelKeys): void {
            $query->whereNull('model_key');

            if ($modelKeys !== []) {
                $query->orWhereIn('model_key', $modelKeys);
            }
        });
    }

    /**
     * The highest embedding id now, 0 when there is none: the ceiling a delete that spans several runs
     * keeps, so it never reaches rows written after it started.
     */
    public static function ceiling(): int
    {
        return (int) ModelEmbedding::query()->max('id');
    }

    /**
     * The rows of every key but `$servingKey`, and the rows with no key.
     *
     * @return Builder<ModelEmbedding>
     */
    public static function notOf(string $servingKey): Builder
    {
        return ModelEmbedding::query()->where(static function (Builder $query) use ($servingKey): void {
            $query->whereNull('model_key')->orWhere('model_key', '!=', $servingKey);
        });
    }

    /**
     * The model keys `$rows` hold, rows with no key aside.
     *
     * @param  Builder<ModelEmbedding>  $rows
     * @return list<string>
     */
    public static function keysIn(Builder $rows): array
    {
        return array_values(array_filter(
            $rows->whereNotNull('model_key')->distinct()->pluck('model_key')->all(),
            is_string(...),
        ));
    }

    /**
     * Deletes `$rows` in chunks until none is left or, with a budget, until `$budgetSeconds` have
     * passed (one chunk at least). `finished` says whether the rows ran out.
     *
     * @param  Builder<ModelEmbedding>  $rows
     * @return array{deleted: int, finished: bool}
     */
    public function delete(Builder $rows, ?int $budgetSeconds = null): array
    {
        $connection = new ModelEmbedding()->getConnection();
        $started = hrtime(true);
        $deleted = 0;
        $finished = true;

        $rows->toBase()->select('id')->chunkById(self::CHUNK, static function (BaseCollection $chunk) use ($connection, $started, $budgetSeconds, &$deleted, &$finished): bool {
            $ids = $chunk->pluck('id')->all();

            $deleted += $connection->transaction(static fn (): int => (int) ModelEmbedding::query()->whereIn('id', $ids)->delete());

            if ($chunk->count() < self::CHUNK || $budgetSeconds === null || (hrtime(true) - $started) / 1e9 < $budgetSeconds) {
                return true;
            }

            $finished = false;

            return false;
        }, 'id');

        return ['deleted' => $deleted, 'finished' => $finished];
    }
}
