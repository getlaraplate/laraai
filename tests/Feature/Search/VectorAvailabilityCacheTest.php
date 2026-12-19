<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchActivation;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchState;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchStore;
use Laraplate\AI\Database\Seeders\AIDatabaseSeeder;
use Laraplate\AI\Services\EmbeddingVectorSearchAvailability;
use Laraplate\AI\Tests\Stubs\EmbeddableTestModel;
use Laraplate\AI\Tests\Stubs\EmbeddingSwitchHarness as Harness;
use Laraplate\Core\Events\ModelPreProcessingCompleted;
use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Search\Contracts\IVectorSearchAvailability;
use Laraplate\Core\Search\DTOs\VectorAvailability;

uses(RefreshDatabase::class);

const VECTOR_CACHE_ACTIVE_KEY = 'openai_compatible:intfloat/multilingual-e5-small';

function vectorCacheAvailability(): EmbeddingVectorSearchAvailability
{
    $core = Mockery::mock(IVectorSearchAvailability::class);
    $core->shouldReceive('check')->andReturn(VectorAvailability::yes());

    return new EmbeddingVectorSearchAvailability($core, app(EmbeddingModelRegistry::class), new EmbeddingSwitchStore);
}

function vectorCacheStampEmbedding(string $modelKey): void
{
    ModelEmbedding::query()->forceCreate([
        'model_type' => 'x',
        'model_id' => 1,
        'embedding' => array_fill(0, 384, 0.1),
        'locale' => 'en',
        'model_key' => $modelKey,
        'content_hash' => 'h',
    ]);
}

beforeEach(function (): void {
    Cache::flush();
    config()->set('ai.features.embeddings.serving_model', VECTOR_CACHE_ACTIVE_KEY);
    config()->set('ai.features.embeddings.switch', EmbeddingSwitchState::idle()->toJson());
});

it('runs the embedding lookup once for two availability checks', function (): void {
    vectorCacheStampEmbedding(VECTOR_CACHE_ACTIVE_KEY);
    $connection = (new ModelEmbedding)->getConnection();
    $connection->enableQueryLog();
    $availability = vectorCacheAvailability();

    $first = $availability->check(new EmbeddableTestModel);
    $second = $availability->check(new EmbeddableTestModel);

    $lookups = array_filter(
        $connection->getQueryLog(),
        static fn (array $entry): bool => str_contains((string) $entry['query'], 'model_embeddings'),
    );

    expect($first->available)->toBeTrue()
        ->and($second->available)->toBeTrue()
        ->and($lookups)->toHaveCount(1)
        ->and(Cache::has('ai:vector:available:' . VECTOR_CACHE_ACTIVE_KEY))->toBeTrue();
});

it('does not cache a negative answer, so the first embedding written is seen at once', function (): void {
    $availability = vectorCacheAvailability();

    expect($availability->check(new EmbeddableTestModel)->reason)->toBe('no_vectors')
        ->and(Cache::has('ai:vector:available:' . VECTOR_CACHE_ACTIVE_KEY))->toBeFalse();

    vectorCacheStampEmbedding(VECTOR_CACHE_ACTIVE_KEY);

    expect($availability->check(new EmbeddableTestModel)->available)->toBeTrue();
});

it('is flushed by the switch activation', function (): void {
    Event::fake([ModelPreProcessingCompleted::class]);
    Queue::fake();
    $this->seed(AIDatabaseSeeder::class);
    Harness::boot();
    Cache::put('ai:vector:available:' . Harness::TARGET, true, 300);

    app(EmbeddingSwitchActivation::class)->activate(app(EmbeddingModelRegistry::class)->get(Harness::TARGET));

    expect(Cache::has('ai:vector:available:' . Harness::TARGET))->toBeFalse();
});
