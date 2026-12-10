<?php

declare(strict_types=1);

use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Modules\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Modules\AI\Jobs\GenerateEmbeddingsJob;
use Modules\AI\Services\ModelEmbeddingSynchronizer;
use Modules\AI\Tests\Stubs\EmbeddableTestModel;
use Modules\Core\Models\ModelEmbedding;

beforeEach(function (): void {
    Schema::create('embeddable_test_models', function ($table): void {
        $table->id();
        $table->string('title')->nullable();
    });
});

it('skips the rate limiter for a job whose embedding is already fresh', function (): void {
    $model = new EmbeddableTestModel(['title' => 'Alpha']);
    $model->saveQuietly();

    $model->embeddings()->create([
        'embedding' => [0.1, 0.2],
        'locale' => null,
        'model_key' => app(EmbeddingModelRegistry::class)->active()->key,
        'content_hash' => ModelEmbeddingSynchronizer::contentHash('Alpha'),
    ]);

    expect((new GenerateEmbeddingsJob($model))->middleware())->toBe([]);
});

it('keeps the rate limiter for a job whose embedding is missing or changed', function (): void {
    $model = new EmbeddableTestModel(['title' => 'Alpha']);
    $model->saveQuietly();

    expect((new GenerateEmbeddingsJob($model))->middleware())->toHaveCount(1)
        ->and((new GenerateEmbeddingsJob($model))->middleware()[0])->toBeInstanceOf(RateLimited::class);

    $model->embeddings()->create([
        'embedding' => [0.1, 0.2],
        'locale' => null,
        'model_key' => app(EmbeddingModelRegistry::class)->active()->key,
        'content_hash' => ModelEmbeddingSynchronizer::contentHash('Stale text'),
    ]);

    expect((new GenerateEmbeddingsJob($model))->middleware())->toHaveCount(1)
        ->and(ModelEmbedding::query()->count())->toBe(1);
});

it('sizes retryUntil from the queue backlog so a large backfill drains', function (): void {
    config()->set('core.queue_rate_limits.embeddings', 10);
    config()->set('ai.features.embeddings.retry_until_minutes', 1440);
    Queue::shouldReceive('connection')->andReturnSelf();
    Queue::shouldReceive('size')->with(GenerateEmbeddingsJob::QUEUE)->andReturn(30_000);

    $model = new EmbeddableTestModel(['title' => 'Alpha']);

    expect((new GenerateEmbeddingsJob($model))->retryUntil()->getTimestamp())
        ->toBeGreaterThanOrEqual(now()->addMinutes(3060)->getTimestamp() - 5);
});

it('keeps the configured minutes as the floor for a small backlog', function (): void {
    config()->set('ai.features.embeddings.retry_until_minutes', 1440);
    Queue::shouldReceive('connection')->andReturnSelf();
    Queue::shouldReceive('size')->andReturn(5);

    $model = new EmbeddableTestModel(['title' => 'Alpha']);

    expect((new GenerateEmbeddingsJob($model))->retryUntil()->getTimestamp())
        ->toBeGreaterThanOrEqual(now()->addMinutes(1440)->getTimestamp() - 5);
});
