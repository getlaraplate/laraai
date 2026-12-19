<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchOrchestrator;
use Laraplate\AI\Database\Seeders\AIDatabaseSeeder;
use Laraplate\AI\Jobs\GenerateEmbeddingsJob;
use Laraplate\AI\Tests\Stubs\EmbeddableTestModel;
use Laraplate\AI\Tests\Stubs\EmbeddingSwitchHarness as Harness;
use Laraplate\Core\Events\ModelPreProcessingCompleted;

beforeEach(function (): void {
    Event::fake([ModelPreProcessingCompleted::class]);
    $this->seed(AIDatabaseSeeder::class);
    $this->engine = Harness::boot();
});

/**
 * Records with no embeddable text, saved without any embedding.
 *
 * @return list<EmbeddableTestModel>
 */
function unembeddable_records(int $count): array
{
    $records = [];

    for ($index = 0; $index < $count; $index++) {
        $record = new EmbeddableTestModel(['title' => '']);
        $record->saveQuietly();
        $records[] = $record;
    }

    return $records;
}

it('activates a corpus holding a record with an empty title', function (): void {
    Harness::corpus($this->engine, 'One', 'Two');
    $empty = unembeddable_records(1)[0];
    $this->engine->update(collect([$empty]));
    Harness::start(Harness::TARGET);

    $state = Harness::advanceUntil();

    expect($state->status)->toBe('idle')
        ->and($state->error)->toBeNull()
        ->and(Harness::setting('features.embeddings.serving_model'))->toBe(Harness::TARGET)
        ->and(Harness::rowsOf(Harness::TARGET))->toBe(2);
});

it('does not let a dispatch batch of unembeddable records sorted first starve the embeddable ones', function (): void {
    config()->set('ai.features.embeddings.switch_dispatch_batch', 2);
    unembeddable_records(3);
    $real = Harness::corpus($this->engine, 'Four', 'Five');
    Harness::start(Harness::TARGET);
    Queue::fake();
    $orchestrator = app(EmbeddingSwitchOrchestrator::class);

    $orchestrator->advance();
    $state = $orchestrator->advance();

    $dispatched = Queue::pushed(GenerateEmbeddingsJob::class)
        ->map(static fn (GenerateEmbeddingsJob $job): mixed => (fn (): mixed => $this->model->getKey())->call($job))
        ->all();

    expect($state->phase)->toBe('embeddings')
        ->and($dispatched)->toBe([$real[0]->getKey(), $real[1]->getKey()])
        ->and($state->total)->toBe(2)
        ->and($state->unembeddable)->toBe(3)
        ->and($state->done)->toBe(0);
});
