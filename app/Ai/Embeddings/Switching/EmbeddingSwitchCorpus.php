<?php

declare(strict_types=1);

namespace Modules\AI\Ai\Embeddings\Switching;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection as BaseCollection;
use Laravel\Scout\Searchable;
use Modules\AI\Contracts\IEmbeddableModels;
use Modules\AI\Services\ModelEmbeddingSynchronizer;
use Modules\Core\Contracts\ISearchableModel;
use Modules\Core\Helpers\LocaleContext;
use Modules\Core\Models\Concerns\HasTranslations;
use Modules\Core\Models\ModelEmbedding;
use ReflectionMethod;

/**
 * The records an embedding model switch works on: for each embeddable model, the population
 * `scout:import` indexes (`makeAllSearchableQuery()`) less the records the index would skip
 * (`shouldBeSearchable()`). A record is embedded when it has a row stamped with the target
 * `model_key` and the hash of its current text for each locale it has embeddable text in; a record
 * with no embeddable text has no row to wait for.
 */
final readonly class EmbeddingSwitchCorpus
{
    private const int CHUNK = 200;

    public function __construct(private IEmbeddableModels $embeddableModels) {}

    /**
     * Readable references to records, as `Class #id`, at most ten of them.
     *
     * @param  list<array{class: class-string<Model>, key: int|string}>  $records
     */
    public static function describe(array $records): string
    {
        $references = array_map(static fn (array $record): string => class_basename($record['class']) . ' #' . $record['key'], array_slice($records, 0, 10));

        return implode(', ', $references) . (count($records) > 10 ? ', ...' : '');
    }

    /**
     * The most references of pending records one {@see self::progress()} returns:
     * `ai.features.embeddings.switch_dispatch_batch`, below 1 or not a number: 2000.
     */
    public static function dispatchBatch(): int
    {
        $configured = config('ai.features.embeddings.switch_dispatch_batch');

        return is_numeric($configured) && (int) $configured >= 1 ? (int) $configured : 2000;
    }

    /**
     * References of up to `$limit` records that have rows of `$modelKey` but not a fresh one for
     * every locale they have text in: a row written before the record was edited (its `content_hash`
     * is not the hash of the current text). A hash is only comparable in PHP, so this reads every
     * searchable record in chunks and is meant for the first pass of the `embeddings` phase, never
     * for a polling one; {@see self::progress()} does not see these records.
     *
     * @param  class-string<Model&ISearchableModel>|null  $modelClass
     * @return list<array{class: class-string<Model&ISearchableModel>, key: int|string}>
     */
    public function staleRecords(string $modelKey, int $limit, ?string $modelClass = null): array
    {
        $stale = [];

        foreach ($modelClass === null ? $this->models() : [$modelClass] as $class) {
            $with = ['embeddings' => static function (Relation $query) use ($modelKey): void {
                $query->where('model_key', $modelKey);
            }];

            if (class_uses_trait($class, HasTranslations::class)) {
                $with[] = 'translations';
            }

            $this->eachSearchableChunk($class, function (Collection $chunk) use (&$stale, $class, $modelKey, $limit): void {
                foreach ($chunk as $model) {
                    $key = $model->getKey();
                    $expected = $this->expectedRows($model);

                    /** @var BaseCollection<int, ModelEmbedding> $rows */
                    $rows = $model->getRelation('embeddings');

                    if ($expected === [] || $rows->isEmpty() || $limit <= count($stale) || (! is_int($key) && ! is_string($key))) {
                        continue;
                    }

                    $fresh = array_filter($expected, static fn (array $row): bool => $rows->contains(
                        static fn (ModelEmbedding $stored): bool => $stored->model_key === $modelKey
                            && $stored->locale === $row['locale']
                            && $stored->content_hash === $row['content_hash'],
                    ));

                    if (count($fresh) < count($expected)) {
                        $stale[] = ['class' => $class, 'key' => $key];
                    }
                }
            }, $with);
        }

        return $stale;
    }

    /**
     * @return list<class-string<Model&ISearchableModel>>
     */
    public function models(): array
    {
        return $this->embeddableModels->all();
    }

    /**
     * Calls `$callback` with each chunk of the searchable records of `$modelClass`, only those whose
     * key is at least `$from` and below `$to` when they are given.
     *
     * @param  class-string<Model&ISearchableModel>  $modelClass
     * @param  Closure(Collection<int, Model&ISearchableModel>): void  $callback
     * @param  array<int|string, string|(Closure(Relation<*, *, *>): mixed)>  $with  Relations to eager-load on each chunk
     */
    public function eachSearchableChunk(string $modelClass, Closure $callback, array $with = [], int|string|null $from = null, int|string|null $to = null): void
    {
        $instance = new $modelClass();
        $key = $instance->getQualifiedKeyName();

        $this->importQuery($modelClass)
            ->with($with)
            ->when($from !== null, static fn (Builder $query) => $query->where($key, '>=', $from))
            ->when($to !== null, static fn (Builder $query) => $query->where($key, '<', $to))
            ->chunkById(self::CHUNK, static function (Collection $chunk) use ($callback): void {
                $searchable = $chunk
                    ->filter(static fn (Model $model): bool => ! method_exists($model, 'shouldBeSearchable') || $model->shouldBeSearchable())
                    ->values();

                if ($searchable->isNotEmpty()) {
                    $callback($searchable);
                }
            }, $instance->getQualifiedKeyName(), $instance->getKeyName());
    }

    /**
     * Splits the key space of `$modelClass` into ranges of about `$size` records of the population
     * `scout:import` indexes, in key order: `from` is the first key of a range (inclusive), `to` the
     * first key of the next one (exclusive). The first range has no lower bound and the last no upper
     * bound, so every record, also one created after the split, falls in exactly one range; a model
     * with no records has one unbounded range.
     *
     * @param  class-string<Model&ISearchableModel>  $modelClass
     * @return list<array{from: int|string|null, to: int|string|null}>
     */
    public function keyRanges(string $modelClass, int $size): array
    {
        $instance = new $modelClass();
        $starts = [];

        $this->importQuery($modelClass)
            ->toBase()
            ->select($instance->getQualifiedKeyName())
            ->chunkById(max(1, $size), static function (BaseCollection $rows) use (&$starts, $instance): void {
                $starts[] = $rows->first()->{$instance->getKeyName()};
            }, $instance->getQualifiedKeyName(), $instance->getKeyName());

        $ranges = [];
        $count = max(1, count($starts));

        for ($index = 0; $index < $count; $index++) {
            $ranges[] = [
                'from' => $index === 0 ? null : $starts[$index],
                'to' => $starts[$index + 1] ?? null,
            ];
        }

        return $ranges;
    }

    /**
     * The records `scout:import` indexes for `$modelClass` and the index keeps: one aggregate, or a
     * pass in chunks for a model that decides per record ({@see self::filtersPerRecord()}).
     *
     * @param  class-string<Model&ISearchableModel>  $modelClass
     */
    public function searchableCount(string $modelClass): int
    {
        if (! $this->filtersPerRecord($modelClass)) {
            return $this->importQuery($modelClass)->reorder()->toBase()->count();
        }

        $count = 0;

        $this->eachSearchableChunk($modelClass, static function (Collection $chunk) use (&$count): void {
            $count += $chunk->count();
        });

        return $count;
    }

    /**
     * How far the corpus (or one model of it) is embedded with `$modelKey`, counted in records: the
     * records expected and those with at least one row of the key, and up to
     * `ai.features.embeddings.switch_dispatch_batch` (default 2000) references of the records still
     * missing one, in key order. Computed with aggregates on `core_model_embeddings` (served by the
     * `model_key` index) without hydrating a record; only a model that decides per record
     * ({@see self::filtersPerRecord()}) is read in chunks. A row written before the record was edited
     * counts: freshness is not decidable in SQL, and an edit made while the switch runs is embedded
     * with the target by the normal pipeline. A record with no embeddable text never gets a row and
     * stays pending; see {@see self::withEmbeddableText()}.
     *
     * @param  class-string<Model&ISearchableModel>|null  $modelClass
     * @return array{total: int, done: int, pending: list<array{class: class-string<Model&ISearchableModel>, key: int|string}>}
     */
    public function progress(string $modelKey, ?string $modelClass = null): array
    {
        $total = 0;
        $done = 0;
        $pending = [];
        $room = self::dispatchBatch();

        foreach ($modelClass === null ? $this->models() : [$modelClass] as $class) {
            $counted = $this->filtersPerRecord($class)
                ? $this->progressByChunks($class, $modelKey, $room)
                : $this->progressByAggregate($class, $modelKey, $room);

            $total += $counted['total'];
            $done += $counted['done'];
            $pending = [...$pending, ...$counted['pending']];
            $room = max(0, $room - count($counted['pending']));
        }

        return ['total' => $total, 'done' => $done, 'pending' => $pending];
    }

    /**
     * Loads the records of `$references` (the import population, so scopes such as the locale one
     * are lifted), in chunks; a record deleted meanwhile is skipped.
     *
     * @param  list<array{class: class-string<Model&ISearchableModel>, key: int|string}>  $references
     * @return list<Model>
     */
    public function hydrate(array $references): array
    {
        $byClass = [];

        foreach ($references as $reference) {
            $byClass[$reference['class']][] = $reference['key'];
        }

        $models = [];

        foreach ($byClass as $class => $keys) {
            $instance = new $class();

            foreach (array_chunk($keys, self::CHUNK) as $chunk) {
                $query = $this->importQuery($class)->whereIn($instance->getQualifiedKeyName(), $chunk);

                if (class_uses_trait($class, HasTranslations::class)) {
                    $query->with('translations');
                }

                foreach ($query->get() as $model) {
                    $models[] = $model;
                }
            }
        }

        return $models;
    }

    /**
     * The references among `$references` whose record has embeddable text, hydrating them: the
     * others never get a row, so they are not missing an embedding.
     *
     * @param  list<array{class: class-string<Model&ISearchableModel>, key: int|string}>  $references
     * @return list<array{class: class-string<Model&ISearchableModel>, key: int|string}>
     */
    public function withEmbeddableText(array $references): array
    {
        $kept = [];

        foreach ($this->hydrate($references) as $model) {
            $key = $model->getKey();

            if ($this->expectedRows($model) !== [] && (is_int($key) || is_string($key))) {
                /** @var class-string<Model&ISearchableModel> $class */
                $class = $model::class;
                $kept[] = ['class' => $class, 'key' => $key];
            }
        }

        return $kept;
    }

    /**
     * Whether the model decides per record whether it is indexed (its own `shouldBeSearchable()`):
     * only a pass over the records can count those. Scout's default accepts every record.
     *
     * @param  class-string<Model&ISearchableModel>  $modelClass
     */
    private function filtersPerRecord(string $modelClass): bool
    {
        if (! method_exists($modelClass, 'shouldBeSearchable')) {
            return false;
        }

        return new ReflectionMethod($modelClass, 'shouldBeSearchable')->getFileName()
            !== new ReflectionMethod(Searchable::class, 'shouldBeSearchable')->getFileName();
    }

    /**
     * @param  class-string<Model&ISearchableModel>  $class
     * @return array{total: int, done: int, pending: list<array{class: class-string<Model&ISearchableModel>, key: int|string}>}
     */
    private function progressByAggregate(string $class, string $modelKey, int $room): array
    {
        $instance = new $class();
        $key = $instance->getQualifiedKeyName();
        $embedded = fn (BaseBuilder $query): BaseBuilder => $this->embeddedRows($query, $instance, $modelKey);

        $total = $this->importQuery($class)->reorder()->toBase()->count();
        $done = $this->importQuery($class)->reorder()->toBase()->whereExists($embedded)->count();

        $pending = [];

        if ($room > 0 && $done < $total) {
            $keys = $this->importQuery($class)->reorder()->toBase()
                ->whereNotExists($embedded)
                ->orderBy($key)
                ->limit($room)
                ->pluck($instance->getKeyName());

            foreach ($keys as $pendingKey) {
                if (is_int($pendingKey) || is_string($pendingKey)) {
                    $pending[] = ['class' => $class, 'key' => $pendingKey];
                }
            }
        }

        return ['total' => $total, 'done' => $done, 'pending' => $pending];
    }

    /**
     * The same counts for a model that decides per record: the chunks the index would write, with
     * one query on the embeddings per chunk.
     *
     * @param  class-string<Model&ISearchableModel>  $class
     * @return array{total: int, done: int, pending: list<array{class: class-string<Model&ISearchableModel>, key: int|string}>}
     */
    private function progressByChunks(string $class, string $modelKey, int $room): array
    {
        $total = 0;
        $done = 0;
        $pending = [];
        $morph = new $class()->getMorphClass();

        $this->eachSearchableChunk($class, static function (Collection $chunk) use (&$total, &$done, &$pending, $class, $modelKey, $morph, $room): void {
            $keys = $chunk->map(static fn (Model $model): int|string => $model->getKey())->all();
            $embedded = ModelEmbedding::query()->toBase()
                ->where('model_type', $morph)
                ->where('model_key', $modelKey)
                ->whereIn('model_id', $keys)
                ->distinct()
                ->pluck('model_id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            foreach ($keys as $key) {
                $total++;

                if (in_array((string) $key, $embedded, true)) {
                    $done++;
                } elseif ($room > count($pending)) {
                    $pending[] = ['class' => $class, 'key' => $key];
                }
            }
        });

        return ['total' => $total, 'done' => $done, 'pending' => $pending];
    }

    /**
     * Constrains `$query` to the embedding rows of `$instance`'s record with `$modelKey`.
     */
    private function embeddedRows(BaseBuilder $query, Model $instance, string $modelKey): BaseBuilder
    {
        $embeddings = new ModelEmbedding();

        return $query->from($embeddings->getTable())
            ->select(new Expression('1'))
            ->where($embeddings->qualifyColumn('model_type'), $instance->getMorphClass())
            ->where($embeddings->qualifyColumn('model_key'), $modelKey)
            ->whereColumn($embeddings->qualifyColumn('model_id'), $instance->getQualifiedKeyName());
    }

    /**
     * The query `scout:import` indexes `$modelClass` with.
     *
     * @param  class-string<Model&ISearchableModel>  $modelClass
     * @return Builder<Model&ISearchableModel>
     */
    private function importQuery(string $modelClass): Builder
    {
        return $modelClass::makeAllSearchableQuery();
    }

    /**
     * The rows the record must have: one per locale with embeddable text, with the `locale` and
     * `content_hash` the embedding synchronizer stores for it.
     *
     * @return list<array{locale: string|null, content_hash: string}>
     */
    private function expectedRows(Model $model): array
    {
        if (! is_callable([$model, 'prepareDataToEmbedByLocale']) || ! is_callable([$model, 'embeddings'])) {
            return [];
        }

        $translated = class_uses_trait($model, HasTranslations::class);
        $default = LocaleContext::getDefault();
        $rows = [];

        foreach ($model->prepareDataToEmbedByLocale() as $locale => $text) {
            $rows[] = [
                'locale' => ModelEmbeddingSynchronizer::rowLocale((string) $locale, $default, $translated),
                'content_hash' => ModelEmbeddingSynchronizer::contentHash((string) $text, ModelEmbeddingSynchronizer::headerFor($model, (string) $locale)),
            ];
        }

        return $rows;
    }
}
