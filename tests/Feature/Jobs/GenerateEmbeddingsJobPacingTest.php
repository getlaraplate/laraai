<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Jobs\GenerateEmbeddingsJob;
use Laraplate\AI\Services\ModelEmbeddingSynchronizer;
use Laraplate\AI\Tests\Stubs\EmbeddableTestModel;
use Laraplate\Core\Models\ModelEmbedding;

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
    $this->freezeTime();
    config()->set('core.queue_rate_limits.embeddings', 10);
    config()->set('ai.features.embeddings.retry_until_minutes', 1440);
    Queue::shouldReceive('connection')->andReturnSelf();
    Queue::shouldReceive('size')->with(GenerateEmbeddingsJob::QUEUE)->andReturn(30_000);

    $model = new EmbeddableTestModel(['title' => 'Alpha']);

    expect((new GenerateEmbeddingsJob($model))->retryUntil()->getTimestamp())
        ->toBe(now()->addMinutes(3060)->getTimestamp());
});

it('keeps the configured minutes as the floor for a small backlog', function (): void {
    $this->freezeTime();
    config()->set('ai.features.embeddings.retry_until_minutes', 1440);
    Queue::shouldReceive('connection')->andReturnSelf();
    Queue::shouldReceive('size')->andReturn(5);

    $model = new EmbeddableTestModel(['title' => 'Alpha']);

    expect((new GenerateEmbeddingsJob($model))->retryUntil()->getTimestamp())
        ->toBe(now()->addMinutes(1440)->getTimestamp());
});

it('runs no freshness check on a released attempt: it goes straight to the limiter', function (): void {
    $model = new EmbeddableTestModel(['title' => 'Alpha']);
    $model->saveQuietly();

    $model->embeddings()->create([
        'embedding' => [0.1, 0.2],
        'locale' => null,
        'model_key' => app(EmbeddingModelRegistry::class)->active()->key,
        'content_hash' => ModelEmbeddingSynchronizer::contentHash('Alpha'),
    ]);

    $queue_job = Mockery::mock(Job::class);
    $queue_job->shouldReceive('attempts')->andReturn(2);
    $job = new GenerateEmbeddingsJob($model);
    $job->job = $queue_job;

    DB::connection($model->getConnectionName())->enableQueryLog();
    $middleware = $job->middleware();
    $queries = DB::connection($model->getConnectionName())->getQueryLog();

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(RateLimited::class)
        ->and($queries)->toBe([]);
});
