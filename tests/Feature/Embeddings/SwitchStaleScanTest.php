<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchOrchestrator;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchState;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchStore;
use Laraplate\AI\Contracts\IEmbeddingService;
use Laraplate\AI\Database\Seeders\AIDatabaseSeeder;
use Laraplate\AI\Jobs\GenerateEmbeddingsJob;
use Laraplate\AI\Tests\Stubs\EmbeddableTestModel;
use Laraplate\AI\Tests\Stubs\EmbeddingSwitchHarness as Harness;
use Laraplate\Core\Events\ModelPreProcessingCompleted;

beforeEach(function (): void {
    Event::fake([ModelPreProcessingCompleted::class]);
    $this->seed(AIDatabaseSeeder::class);
    $this->engine = Harness::boot();
    $this->records = Harness::corpus($this->engine, 'A', 'B', 'C', 'D', 'E', 'F', 'G');

    foreach ($this->records as $record) {
        new GenerateEmbeddingsJob($record, null, Harness::TARGET)->handle(app(IEmbeddingService::class));
    }

    config()->set('ai.features.embeddings.switch_dispatch_batch', 2);
    app(EmbeddingSwitchStore::class)->put(new EmbeddingSwitchState('running', 'embeddings', Harness::TARGET, Harness::ACTIVE, startedAt: now()->toIso8601String()));

    $this->hydrated = 0;
    EmbeddableTestModel::retrieved(function (): void {
        $this->hydrated++;
    });
});

/**
 * One pass of the switch, with the records it loaded.
 *
 * @return array{state: EmbeddingSwitchState, hydrated: int}
 */
function stale_scan_pass(object $test): array
{
    $test->hydrated = 0;
    $state = app(EmbeddingSwitchOrchestrator::class)->advance();

    return ['state' => $state, 'hydrated' => $test->hydrated];
}

it('scans at most one dispatch batch of records per round and does not restart after --resume', function (): void {
    $first = stale_scan_pass($this);
    $second = stale_scan_pass($this);

    app(EmbeddingSwitchStore::class)->put(app(EmbeddingSwitchStore::class)->get()->with(status: 'failed', error: 'timed out'));
    Queue::fake();
    $this->artisan('ai:embeddings:switch', ['--resume' => true])->assertSuccessful();
    $resumed = app(EmbeddingSwitchStore::class)->get();

    $third = stale_scan_pass($this);
    $last = stale_scan_pass($this);

    $at = static fn (EmbeddingSwitchState $state): mixed => $state->staleCursor['key'] ?? null;

    expect($at($first['state']))->toBe($this->records[1]->getKey())
        ->and($first['hydrated'])->toBeLessThanOrEqual(2)
        ->and($at($second['state']))->toBe($this->records[3]->getKey())
        ->and($second['hydrated'])->toBeLessThanOrEqual(2)
        ->and($at($resumed))->toBe($this->records[3]->getKey())
        ->and($resumed->staleScanDone)->toBeFalse()
        ->and($at($third['state']))->toBe($this->records[5]->getKey())
        ->and($third['hydrated'])->toBeLessThanOrEqual(2)
        ->and($last['hydrated'])->toBeLessThanOrEqual(2)
        ->and($last['state']->phase)->toBe('indexes');
});

it('skips the stale scan on a fresh switch that has no row of the target yet', function (): void {
    Harness::start(Harness::WIDE);
    Queue::fake();

    app(EmbeddingSwitchOrchestrator::class)->advance();
    $pass = stale_scan_pass($this);

    expect($pass['state']->staleScanDone)->toBeTrue()
        ->and($pass['state']->staleCursor)->toBeNull();
});
