<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchCorpus;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchOrchestrator;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchState;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchStore;
use Laraplate\AI\Database\Seeders\AIDatabaseSeeder;
use Laraplate\AI\Tests\Stubs\EmbeddableTestModel;
use Laraplate\AI\Tests\Stubs\EmbeddingSwitchHarness as Harness;
use Laraplate\Core\Events\ModelPreProcessingCompleted;
use Laraplate\Core\Models\ModelEmbedding;

/**
 * Inserts `$count` records and, for the first `$embedded` of them, a row of `$modelKey`.
 */
function progress_fixture(int $count, int $embedded, string $modelKey): void
{
    $records = [];

    for ($id = 1; $id <= $count; $id++) {
        $records[] = ['id' => $id, 'title' => "Record {$id}"];
    }

    foreach (array_chunk($records, 500) as $chunk) {
        EmbeddableTestModel::query()->insert($chunk);
    }

    $rows = [];

    for ($id = 1; $id <= $embedded; $id++) {
        $rows[] = [
            'model_type' => (new EmbeddableTestModel)->getMorphClass(),
            'model_id' => $id,
            'embedding' => '[0.1,0.2]',
            'model_key' => $modelKey,
            'content_hash' => hash('sha256', "Record {$id}"),
        ];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        ModelEmbedding::query()->insert($chunk);
    }
}

/**
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return array{result: T, queries: list<string>, retrieved: int}
 */
function progress_observed(Closure $callback): array
{
    $connection = (new EmbeddableTestModel)->getConnection();
    $retrieved = 0;
    EmbeddableTestModel::retrieved(static function () use (&$retrieved): void {
        $retrieved++;
    });

    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $result = $callback();
    $queries = array_column($connection->getQueryLog(), 'query');
    $connection->disableQueryLog();

    return ['result' => $result, 'queries' => $queries, 'retrieved' => $retrieved];
}

beforeEach(function (): void {
    Event::fake([ModelPreProcessingCompleted::class]);
    $this->seed(AIDatabaseSeeder::class);
    $this->engine = Harness::boot();
});

it('counts a corpus of 3000 records with 1000 embedded in a few aggregates, without hydrating a model', function (): void {
    progress_fixture(3000, 1000, Harness::TARGET);
    $corpus = app(EmbeddingSwitchCorpus::class);

    $observed = progress_observed(static fn (): array => $corpus->progress(Harness::TARGET));

    expect($observed['result']['total'])->toBe(3000)
        ->and($observed['result']['done'])->toBe(1000)
        ->and(count($observed['queries']))->toBeLessThan(10)
        ->and($observed['retrieved'])->toBe(0);
});

it('walks only the records missing a row of the target to collect the pending ones', function (): void {
    progress_fixture(3000, 1000, Harness::TARGET);
    $corpus = app(EmbeddingSwitchCorpus::class);

    $observed = progress_observed(static fn (): array => $corpus->missing(Harness::TARGET, EmbeddingSwitchCorpus::dispatchBatch()));

    expect($observed['result']['pending'])->toHaveCount(2000)
        ->and($observed['result']['pending'][0])->toBe(['class' => EmbeddableTestModel::class, 'key' => 1001])
        ->and($observed['result']['pending'][1999]['key'])->toBe(3000)
        ->and($observed['result']['unembeddable'])->toBe(0)
        ->and($observed['retrieved'])->toBe(2000);
});

it('caps the pending ids at the configured dispatch batch and ignores the rows of another model', function (): void {
    progress_fixture(30, 10, Harness::ACTIVE);
    config()->set('ai.features.embeddings.switch_dispatch_batch', 7);
    $corpus = app(EmbeddingSwitchCorpus::class);

    $progress = $corpus->progress(Harness::TARGET);
    $missing = $corpus->missing(Harness::TARGET, EmbeddingSwitchCorpus::dispatchBatch());

    expect($progress['total'])->toBe(30)
        ->and($progress['done'])->toBe(0)
        ->and($missing['pending'])->toHaveCount(7)
        ->and($missing['next'])->toBe(['class' => EmbeddableTestModel::class, 'key' => 7]);
});

it('counts the searchable records with one aggregate', function (): void {
    progress_fixture(120, 0, Harness::TARGET);

    $observed = progress_observed(static fn (): int => app(EmbeddingSwitchCorpus::class)->searchableCount(EmbeddableTestModel::class));

    expect($observed['result'])->toBe(120)
        ->and($observed['queries'])->toHaveCount(1)
        ->and($observed['retrieved'])->toBe(0);
});

it('runs no query on the corpus while the embeddings queue still holds the round', function (): void {
    progress_fixture(10, 0, Harness::TARGET);
    Harness::start(Harness::TARGET);
    $state = Harness::advanceUntil('embeddings');
    app(EmbeddingSwitchStore::class)->put($state->with(rounds: 1));
    Queue::shouldReceive('size')->andReturn(5);

    $observed = progress_observed(static fn (): EmbeddingSwitchState => app(EmbeddingSwitchOrchestrator::class)->advance());

    $onCorpus = array_filter($observed['queries'], static fn (string $sql): bool => str_contains($sql, 'embeddable_test_models') || str_contains($sql, 'model_embeddings'));

    expect($observed['result']->phase)->toBe('embeddings')
        ->and($onCorpus)->toBe([]);
});

it('embeds a corpus larger than one dispatch batch over several rounds', function (): void {
    config()->set('ai.features.embeddings.switch_dispatch_batch', 1);
    Harness::corpus($this->engine, 'One', 'Two', 'Three', 'Four', 'Five');
    Harness::start(Harness::TARGET);

    $state = Harness::advanceUntil();

    expect($state->status)->toBe('idle')
        ->and(Harness::rowsOf(Harness::TARGET))->toBe(5)
        ->and(Harness::storedModelKeys())->toBe([Harness::TARGET]);
});
