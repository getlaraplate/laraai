<?php

declare(strict_types=1);

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchActivation;
use Laraplate\AI\Database\Seeders\AIDatabaseSeeder;
use Laraplate\AI\Jobs\DeleteRetiredEmbeddingsJob;
use Laraplate\AI\Jobs\SwitchEmbeddingModelJob;
use Laraplate\AI\Tests\Stubs\EmbeddableTestModel;
use Laraplate\AI\Tests\Stubs\EmbeddingSwitchHarness as Harness;
use Laraplate\AI\Tests\Stubs\RecordingProfileVectorIndex;
use Laraplate\Core\Events\ModelPreProcessingCompleted;
use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Search\Contracts\IProfileVectorIndex;

beforeEach(function (): void {
    Event::fake([ModelPreProcessingCompleted::class]);
    $this->seed(AIDatabaseSeeder::class);
    $this->engine = Harness::boot();
    $this->records = Harness::corpus($this->engine, 'One', 'Two', 'Three');
});

/**
 * Inserts `$count` rows: half with `$modelKey`, half with no key.
 */
function retired_rows(int $count, string $modelKey): void
{
    $morph = (new EmbeddableTestModel)->getMorphClass();
    $rows = [];

    for ($id = 1; $id <= $count; $id++) {
        $rows[] = ['model_type' => $morph, 'model_id' => 1000 + $id, 'embedding' => '[0.1]', 'model_key' => $id % 2 === 0 ? $modelKey : null, 'content_hash' => 'h'];
    }

    foreach (array_chunk($rows, 1000) as $chunk) {
        ModelEmbedding::query()->insert($chunk);
    }
}

it('hands the delete of the retired rows to a job on the switch queue at activation', function (): void {
    Queue::fake();
    $target = app(EmbeddingModelRegistry::class)->get(Harness::TARGET);

    $state = app(EmbeddingSwitchActivation::class)->activate($target);

    expect($state->status)->toBe('idle')
        ->and(Harness::setting('features.embeddings.serving_model'))->toBe(Harness::TARGET)
        ->and(Harness::rowsOf(Harness::ACTIVE))->toBe(3);
    Queue::assertPushedOn(SwitchEmbeddingModelJob::QUEUE, DeleteRetiredEmbeddingsJob::class);
    Queue::assertPushed(DeleteRetiredEmbeddingsJob::class, static fn (DeleteRetiredEmbeddingsJob $job): bool => $job->modelKeys === [Harness::ACTIVE]);
});

it('deletes the retired rows over several dispatches when its budget fits one chunk, then drops their index', function (): void {
    retired_rows(12000, 'legacy:a');
    $index = new RecordingProfileVectorIndex(true);
    app()->instance(IProfileVectorIndex::class, $index);
    Queue::fake();

    $runs = 0;
    $job = new DeleteRetiredEmbeddingsJob(['legacy:a'], budgetSeconds: 0);

    while ($job !== null && $runs < 10) {
        $runs++;
        $dropsBefore = count($index->calls);
        // What a worker does before it runs a job unique until processing.
        (new UniqueLock(app(CacheRepository::class)))->release($job);
        app()->call([$job, 'handle']);
        $pushed = Queue::pushed(DeleteRetiredEmbeddingsJob::class)->all();
        $job = $pushed[$runs - 1] ?? null;

        if ($job !== null) {
            expect(count($index->calls))->toBe($dropsBefore);
        }
    }

    expect($runs)->toBeGreaterThanOrEqual(3)
        ->and($runs)->toBeLessThan(10)
        ->and(Harness::storedModelKeys())->toBe([Harness::ACTIVE])
        ->and(Harness::rowsOf(Harness::ACTIVE))->toBe(3)
        ->and($index->calls)->toBe([['drop', 'legacy:a']]);
    Queue::assertPushedOn(SwitchEmbeddingModelJob::QUEUE, DeleteRetiredEmbeddingsJob::class);
});

it('keeps the rows of the serving model even when it is listed as retired', function (): void {
    $job = new DeleteRetiredEmbeddingsJob([Harness::ACTIVE]);

    app()->call([$job, 'handle']);

    expect(Harness::rowsOf(Harness::ACTIVE))->toBe(3);
});

it('is unique until it is processed and bounded in time', function (): void {
    $job = new DeleteRetiredEmbeddingsJob([Harness::ACTIVE]);

    expect($job)->toBeInstanceOf(Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing::class)
        ->and($job->uniqueId())->toBe((new DeleteRetiredEmbeddingsJob([Harness::ACTIVE]))->uniqueId())
        ->and($job->uniqueId())->not->toBe((new DeleteRetiredEmbeddingsJob([Harness::WIDE]))->uniqueId())
        ->and($job->retryUntil()->isFuture())->toBeTrue()
        ->and($job->timeout)->toBeGreaterThan(DeleteRetiredEmbeddingsJob::BUDGET_SECONDS)
        ->and($job->queue)->toBe(SwitchEmbeddingModelJob::QUEUE);
});

it('never deletes rows written after the first run started, across its re-dispatches', function (): void {
    retired_rows(12000, 'legacy:a');
    $ceiling = (int) ModelEmbedding::query()->max('id');
    Queue::fake();

    $first = new DeleteRetiredEmbeddingsJob(['legacy:a'], budgetSeconds: 0);
    (new UniqueLock(app(CacheRepository::class)))->release($first);
    app()->call([$first, 'handle']);

    // A new switch writes rows of the same key, and a row with no key, while the delete is under way.
    $morph = (new EmbeddableTestModel)->getMorphClass();
    ModelEmbedding::query()->insert([
        ['model_type' => $morph, 'model_id' => 90001, 'embedding' => '[0.1]', 'model_key' => 'legacy:a', 'content_hash' => 'late'],
        ['model_type' => $morph, 'model_id' => 90002, 'embedding' => '[0.1]', 'model_key' => null, 'content_hash' => 'late'],
    ]);

    $runs = 1;
    $job = Queue::pushed(DeleteRetiredEmbeddingsJob::class)->all()[0] ?? null;

    while ($job !== null && $runs < 10) {
        expect($job->ceilingId)->toBe($ceiling);
        $runs++;
        (new UniqueLock(app(CacheRepository::class)))->release($job);
        app()->call([$job, 'handle']);
        $job = Queue::pushed(DeleteRetiredEmbeddingsJob::class)->all()[$runs - 1] ?? null;
    }

    expect($runs)->toBeGreaterThanOrEqual(3)
        ->and(ModelEmbedding::query()->where('content_hash', 'late')->count())->toBe(2)
        ->and(ModelEmbedding::query()->where('id', '<=', $ceiling)->where('content_hash', 'h')->count())->toBe(0)
        ->and(Harness::rowsOf(Harness::ACTIVE))->toBe(3);
});
