<?php

declare(strict_types=1);

namespace Laraplate\AI\Ai\Embeddings\Switching;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection as BaseCollection;
use Laraplate\AI\Contracts\IEmbeddableModels;
use Laraplate\AI\Services\ModelEmbeddingSynchronizer;
use Laraplate\Core\Contracts\ISearchableModel;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\Models\ModelEmbedding;
use Laravel\Scout\Searchable;
use ReflectionMethod;

/**
 * The records an embedding model switch works on: for each embeddable model, the population
 * `scout:import` indexes (`makeAllSearchableQuery()`) less the records the index would skip
 * (`shouldBeSearchable()`). Everything is counted in records. A record is embedded when it has a row
 * stamped with the target `model_key` for each locale it has embeddable text in; a record with no
 * embeddable text never gets a row and is never waited for ({@see self::missing()} counts it apart).
 * Freshness (the row holds the hash of the current text) is only comparable in PHP, so it is checked
 * by a bounded scan of its own ({@see self::staleRecords()}).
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
     * Scans at most `$limit` searchable records after `$after` (the last record a previous scan looked
     * at; null: from the start), in class then key order, for those that have rows of `$modelKey` but
     * not a fresh one for every locale they have text in: a row written before the record was edited
     * (its `content_hash` is not the hash of the current text). A hash is only comparable in PHP, so
     * the records are loaded with their rows of the key and their translations; the scan stops after
     * `$limit` records, and `next` is where the following one starts (null once the corpus is done).
     *
     * @param  array{class: string, key: int|string}|null  $after
     * @return array{stale: list<array{class: class-string<Model&ISearchableModel>, key: int|string}>, next: array{class: string, key: int|string}|null}
     */
    public function staleRecords(string $modelKey, int $limit, ?array $after = null): array
    {
        $stale = [];
        $scanned = 0;
        $last = $after;

        foreach ($this->classesFrom($after) as [$class, $from]) {
            $instance = new $class();
            $key = $instance->getQualifiedKeyName();

            while (true) {
                $size = min(self::CHUNK, $limit - $scanned);

                if ($size <= 0) {
                    return ['stale' => $stale, 'next' => $last];
                }

                $chunk = $this->withRows($this->importQuery($class), $class, $modelKey, withHashes: true)
                    ->when($from !== null, static fn (Builder $query): Builder => $query->where($key, '>', $from))
                    ->reorder()
                    ->orderBy($key)
                    ->limit($size)
                    ->get();

                foreach ($chunk as $model) {
                    $scanned++;
                    $modelKeyValue = $model->getKey();

                    if (! is_int($modelKeyValue) && ! is_string($modelKeyValue)) {
                        continue;
                    }

                    $from = $modelKeyValue;
                    $last = ['class' => $class, 'key' => $modelKeyValue];

                    if (! self::isSearchable($model) || ! $this->isStale($model, $modelKey)) {
                        continue;
                    }

                    $stale[] = ['class' => $class, 'key' => $modelKeyValue];
                }

                if ($size > $chunk->count()) {
                    break;
                }
            }
        }

        return ['stale' => $stale, 'next' => null];
    }

    /**
     * Walks the records missing a row of `$modelKey` for a locale after `$after` (the last record a
     * previous walk looked at; null: from the start), in class then key order, and collects up to
     * `$limit` of those with embeddable text. The candidates come from SQL (no row of the key, or for
     * a translated model fewer locales with a row than translations), in chunks, and only they are
     * loaded, to tell a record with nothing to embed (counted in `unembeddable`, never collected) from
     * one really missing a locale. `next` is the last record looked at when `$limit` records were
     * collected, null when the candidates ran out.
     *
     * @param  array{class: string, key: int|string}|null  $after
     * @param  class-string<Model&ISearchableModel>|null  $modelClass
     * @return array{pending: list<array{class: class-string<Model&ISearchableModel>, key: int|string}>, unembeddable: int, next: array{class: string, key: int|string}|null}
     */
    public function missing(string $modelKey, int $limit, ?array $after = null, ?string $modelClass = null): array
    {
        $pending = [];
        $unembeddable = 0;

        foreach ($this->classesFrom($after, $modelClass) as [$class, $from]) {
            while (true) {
                $keys = $this->candidateKeys($class, $modelKey, $from);

                if ($keys === []) {
                    break;
                }

                $models = $this->loadCandidates($class, $keys, $modelKey);

                foreach ($keys as $candidate) {
                    $from = $candidate;
                    $model = $models[(string) $candidate] ?? null;

                    if ($model === null || ! self::isSearchable($model)) {
                        continue;
                    }

                    $expected = $this->expectedRows($model);

                    if ($expected === []) {
                        $unembeddable++;

                        continue;
                    }

                    if (! $this->lacksLocale($model, $expected)) {
                        continue;
                    }

                    $pending[] = ['class' => $class, 'key' => $candidate];

                    if ($limit <= count($pending)) {
                        return ['pending' => $pending, 'unembeddable' => $unembeddable, 'next' => ['class' => $class, 'key' => $candidate]];
                    }
                }

                if (count($keys) < self::CHUNK) {
                    break;
                }
            }
        }

        return ['pending' => $pending, 'unembeddable' => $unembeddable, 'next' => null];
    }

    /**
     * The rows of `$modelKey` the records of `$references` (keys by class) hold now.
     *
     * @param  array<string, list<int|string>>  $references
     */
    public function rowsOf(string $modelKey, array $references): int
    {
        $rows = 0;

        foreach ($references as $class => $keys) {
            if (! is_a($class, Model::class, true)) {
                continue;
            }

            $morph = new $class()->getMorphClass();

            foreach (array_chunk($keys, 1000) as $chunk) {
                $rows += ModelEmbedding::query()->toBase()
                    ->where('model_type', $morph)
                    ->where('model_key', $modelKey)
                    ->whereIn('model_id', $chunk)
                    ->count();
            }
        }

        return $rows;
    }

    /**
     * The records of the whole corpus, as {@see self::searchableCount()} counts them.
     */
    public function recordCount(): int
    {
        $count = 0;

        foreach ($this->models() as $class) {
            $count += $this->searchableCount($class);
        }

        return $count;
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
     * records expected and those with at least one row of the key. Computed with aggregates on
     * `core_model_embeddings` (served by the `model_key` index) without hydrating a record; only a
     * model that decides per record ({@see self::filtersPerRecord()}) is read in chunks. Which
     * records are still missing a row, and which of them have nothing to embed, is
     * {@see self::missing()}'s work.
     *
     * @param  class-string<Model&ISearchableModel>|null  $modelClass
     * @return array{total: int, done: int}
     */
    public function progress(string $modelKey, ?string $modelClass = null): array
    {
        $total = 0;
        $done = 0;

        foreach ($modelClass === null ? $this->models() : [$modelClass] as $class) {
            $counted = $this->filtersPerRecord($class)
                ? $this->progressByChunks($class, $modelKey)
                : $this->progressByAggregate($class, $modelKey);

            $total += $counted['total'];
            $done += $counted['done'];
        }

        return ['total' => $total, 'done' => $done];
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

    private static function isSearchable(Model $model): bool
    {
        return ! method_exists($model, 'shouldBeSearchable') || $model->shouldBeSearchable();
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
     * @return array{total: int, done: int}
     */
    private function progressByAggregate(string $class, string $modelKey): array
    {
        $instance = new $class();
        $embedded = fn (BaseBuilder $query): BaseBuilder => $this->embeddedRows($query, $instance, $modelKey);

        return [
            'total' => $this->importQuery($class)->reorder()->toBase()->count(),
            'done' => $this->importQuery($class)->reorder()->toBase()->whereExists($embedded)->count(),
        ];
    }

    /**
     * The same counts for a model that decides per record: the chunks the index would write, with
     * one query on the embeddings per chunk.
     *
     * @param  class-string<Model&ISearchableModel>  $class
     * @return array{total: int, done: int}
     */
    private function progressByChunks(string $class, string $modelKey): array
    {
        $total = 0;
        $done = 0;
        $morph = new $class()->getMorphClass();

        $this->eachSearchableChunk($class, static function (Collection $chunk) use (&$total, &$done, $modelKey, $morph): void {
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
                }
            }
        });

        return ['total' => $total, 'done' => $done];
    }

    /**
     * The classes a walk visits after `$after`, each with the key it starts after (only the class of
     * the cursor has one); a cursor on a class no longer embeddable starts from the beginning.
     *
     * @param  array{class: string, key: int|string}|null  $after
     * @param  class-string<Model&ISearchableModel>|null  $modelClass
     * @return list<array{0: class-string<Model&ISearchableModel>, 1: int|string|null}>
     */
    private function classesFrom(?array $after, ?string $modelClass = null): array
    {
        $classes = $modelClass === null ? $this->models() : [$modelClass];
        $start = $after === null ? false : array_search($after['class'], $classes, true);

        if ($start === false) {
            return array_map(static fn (string $class): array => [$class, null], $classes);
        }

        $visited = [];

        foreach (array_slice($classes, (int) $start) as $position => $class) {
            $visited[] = [$class, $position === 0 && $after !== null ? $after['key'] : null];
        }

        return $visited;
    }

    /**
     * Up to {@see self::CHUNK} keys after `$from`, in key order, of the records of `$class` missing a
     * row of `$modelKey` for a locale, decided in SQL with correlated subqueries: no row at all, or
     * for a translated model fewer locales with a row than translation rows. A model is translated
     * when it uses `HasTranslations`, the test {@see self::expectedRows()}, {@see self::withRows()}
     * and `prepareDataToEmbedByLocale()` apply: a model with the contract but not the trait embeds
     * one text with no locale. A record found here may
     * still have nothing to embed, or no text in the locale without a row: the caller loads it to tell.
     *
     * @param  class-string<Model&ISearchableModel>  $class
     * @return list<int|string>
     */
    private function candidateKeys(string $class, string $modelKey, int|string|null $from): array
    {
        $instance = new $class();
        $key = $instance->getQualifiedKeyName();
        $query = $this->importQuery($class)->reorder()->toBase()
            ->when($from !== null, static fn (BaseBuilder $query): BaseBuilder => $query->where($key, '>', $from))
            ->orderBy($key)
            ->limit(self::CHUNK);

        if (class_uses_trait($instance, HasTranslations::class)) {
            /** @phpstan-ignore method.notFound (HasTranslations declares it) */
            $translations = $instance->translations();
            $embeddings = new ModelEmbedding();
            $locales = ModelEmbedding::query()->toBase()
                ->selectRaw('count(distinct ' . $query->getGrammar()->wrap($embeddings->qualifyColumn('locale')) . ')')
                ->where($embeddings->qualifyColumn('model_type'), $instance->getMorphClass())
                ->where($embeddings->qualifyColumn('model_key'), $modelKey)
                ->whereColumn($embeddings->qualifyColumn('model_id'), $key);
            $translated = $translations->getRelated()->newQuery()->toBase()
                ->selectRaw('count(*)')
                ->whereColumn($translations->getQualifiedForeignKeyName(), $translations->getQualifiedParentKeyName());

            $query->where($locales, '<', $translated);
        } else {
            $query->whereNotExists(fn (BaseBuilder $rows): BaseBuilder => $this->embeddedRows($rows, $instance, $modelKey));
        }

        $keys = [];

        foreach ($query->pluck($key) as $candidate) {
            if (is_int($candidate) || is_string($candidate)) {
                $keys[] = $candidate;
            }
        }

        return $keys;
    }

    /**
     * The records of `$keys` with the locales of their rows of `$modelKey` (and their translations),
     * by key as a string; a record deleted meanwhile is missing.
     *
     * @param  class-string<Model&ISearchableModel>  $class
     * @param  list<int|string>  $keys
     * @return array<string, Model&ISearchableModel>
     */
    private function loadCandidates(string $class, array $keys, string $modelKey): array
    {
        $instance = new $class();
        $models = [];

        foreach ($this->withRows($this->importQuery($class), $class, $modelKey)->whereIn($instance->getQualifiedKeyName(), $keys)->get() as $model) {
            $key = $model->getKey();

            if (is_int($key) || is_string($key)) {
                $models[(string) $key] = $model;
            }
        }

        return $models;
    }

    /**
     * `$query` loading with each record its rows of `$modelKey` (the columns a comparison reads, never
     * the vectors) and, for a translated model, its translations.
     *
     * @param  Builder<Model&ISearchableModel>  $query
     * @param  class-string<Model&ISearchableModel>  $class
     * @return Builder<Model&ISearchableModel>
     */
    private function withRows(Builder $query, string $class, string $modelKey, bool $withHashes = false): Builder
    {
        $columns = ['id', 'model_type', 'model_id', 'locale', 'model_key'];

        if ($withHashes) {
            $columns[] = 'content_hash';
        }

        $with = ['embeddings' => static function (Relation $rows) use ($modelKey, $columns): void {
            $rows->where('model_key', $modelKey)->select($columns);
        }];

        if (class_uses_trait($class, HasTranslations::class)) {
            $with[] = 'translations';
        }

        return $query->with($with);
    }

    /**
     * Whether a locale `$expected` names has no row of the target among the rows loaded with `$model`.
     *
     * @param  list<array{locale: string|null, content_hash: string}>  $expected
     */
    private function lacksLocale(Model $model, array $expected): bool
    {
        /** @var BaseCollection<int, ModelEmbedding> $rows */
        $rows = $model->getRelation('embeddings');
        $stored = $rows->map(static fn (ModelEmbedding $row): ?string => $row->locale)->all();

        foreach ($expected as $row) {
            if (! in_array($row['locale'], $stored, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$model` has rows of `$modelKey` but not a fresh one (same locale, hash of the current
     * text) for every locale it has text in. A record with no row at all is not stale: it is missing.
     */
    private function isStale(Model $model, string $modelKey): bool
    {
        $expected = $this->expectedRows($model);

        /** @var BaseCollection<int, ModelEmbedding> $rows */
        $rows = $model->getRelation('embeddings');

        if ($expected === [] || $rows->isEmpty()) {
            return false;
        }

        foreach ($expected as $row) {
            $fresh = $rows->contains(static fn (ModelEmbedding $stored): bool => $stored->model_key === $modelKey
                && $stored->locale === $row['locale']
                && $stored->content_hash === $row['content_hash']);

            if (! $fresh) {
                return true;
            }
        }

        return false;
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
