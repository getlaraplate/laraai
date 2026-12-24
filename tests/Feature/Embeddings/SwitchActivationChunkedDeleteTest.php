<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Laraplate\AI\Database\Seeders\AIDatabaseSeeder;
use Laraplate\AI\Tests\Stubs\EmbeddableTestModel;
use Laraplate\AI\Tests\Stubs\EmbeddingSwitchHarness as Harness;
use Laraplate\Core\Events\ModelPreProcessingCompleted;
use Laraplate\Core\Models\ModelEmbedding;

beforeEach(function (): void {
    Event::fake([ModelPreProcessingCompleted::class]);
    $this->seed(AIDatabaseSeeder::class);
    $this->engine = Harness::boot();
    $this->records = Harness::corpus($this->engine, 'One', 'Two', 'Three');
});

it('deletes the rows of the previous models in chunks, each statement bounded', function (): void {
    Harness::start(Harness::TARGET);
    Harness::advanceUntil('activate');

    $morph = (new EmbeddableTestModel)->getMorphClass();
    $rows = [];

    for ($id = 1; $id <= 12000; $id++) {
        $rows[] = ['model_type' => $morph, 'model_id' => $id, 'embedding' => '[0.1]', 'model_key' => $id % 2 === 0 ? 'legacy:a' : null, 'content_hash' => 'h'];
    }

    foreach (array_chunk($rows, 1000) as $chunk) {
        ModelEmbedding::query()->insert($chunk);
    }

    $connection = (new ModelEmbedding)->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $state = Harness::advanceUntil();

    $deletes = array_filter(
        array_column($connection->getQueryLog(), 'query'),
        static fn (string $sql): bool => str_starts_with(mb_strtolower($sql), 'delete from') && str_contains($sql, 'model_embeddings'),
    );
    $connection->disableQueryLog();

    expect($state->status)->toBe('idle')
        ->and(count($deletes))->toBeGreaterThanOrEqual(3)
        ->and(Harness::storedModelKeys())->toBe([Harness::TARGET])
        ->and(Harness::rowsOf(Harness::TARGET))->toBe(3);
});

it('keeps the rows of the serving model and removes the others when run again after a partial delete', function (): void {
    Harness::start(Harness::TARGET);
    Harness::advanceUntil('activate');
    ModelEmbedding::query()->where('model_key', Harness::ACTIVE)->limit(1)->get()->each->delete();

    Harness::advanceUntil();

    expect(Harness::storedModelKeys())->toBe([Harness::TARGET]);
});
