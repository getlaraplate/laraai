<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Laraplate\AI\Jobs\GenerateEmbeddingsJob;
use Laraplate\AI\Listeners\HandleTranslationReembeddingListener;
use Laraplate\AI\Tests\Unit\SearchableModelStub;
use Laraplate\Core\Events\TranslationRequiresReembedding;
use Laraplate\Core\Search\DeferredSearchIndexing;

beforeEach(function (): void {
    Config::set('ai.features.embeddings.enabled', true);
    Queue::fake();
});

/**
 * Pull the private constructor-promoted $model/$locale out of a dispatched
 * GenerateEmbeddingsJob (it has no public accessors) so the test can assert
 * what it was scoped to.
 *
 * @return array{0: Illuminate\Database\Eloquent\Model, 1: ?string}
 */
function translationReembedJobArgs(GenerateEmbeddingsJob $job): array
{
    $reflection = new ReflectionClass($job);

    $model_property = $reflection->getProperty('model');
    $model_property->setAccessible(true);

    $locale_property = $reflection->getProperty('locale');
    $locale_property->setAccessible(true);

    return [$model_property->getValue($job), $locale_property->getValue($job)];
}

it('dispatches GenerateEmbeddingsJob scoped to the event model and locale', function (): void {
    $model = new SearchableModelStub;
    $model->id = 1;

    $event = new TranslationRequiresReembedding($model, 'it');
    $listener = app(HandleTranslationReembeddingListener::class);
    $listener->handle($event);

    Queue::assertPushed(GenerateEmbeddingsJob::class, 1);
    Queue::assertPushed(GenerateEmbeddingsJob::class, function (GenerateEmbeddingsJob $job) use ($model): bool {
        [$job_model, $job_locale] = translationReembedJobArgs($job);

        return $job_model->is($model) && $job_locale === 'it';
    });
});

it('dispatches a separate GenerateEmbeddingsJob per event, each scoped to its own locale', function (): void {
    $model = new SearchableModelStub;
    $model->id = 1;

    $listener = app(HandleTranslationReembeddingListener::class);
    $listener->handle(new TranslationRequiresReembedding($model, 'it'));
    $listener->handle(new TranslationRequiresReembedding($model, 'en'));

    Queue::assertPushed(GenerateEmbeddingsJob::class, 2);
    Queue::assertPushed(GenerateEmbeddingsJob::class, fn (GenerateEmbeddingsJob $job): bool => translationReembedJobArgs($job)[1] === 'it');
    Queue::assertPushed(GenerateEmbeddingsJob::class, fn (GenerateEmbeddingsJob $job): bool => translationReembedJobArgs($job)[1] === 'en');
});

it('does not dispatch GenerateEmbeddingsJob when the embeddings feature is disabled', function (): void {
    Config::set('ai.features.embeddings.enabled', false);

    $model = new SearchableModelStub;
    $model->id = 1;

    $event = new TranslationRequiresReembedding($model, 'it');
    $listener = app(HandleTranslationReembeddingListener::class);
    $listener->handle($event);

    Queue::assertNothingPushed();
});

it('does not dispatch GenerateEmbeddingsJob when the embeddings module allowlist excludes the model module', function (): void {
    // SearchableModelStub is Laraplate\AI\..., so a CMS-only allowlist excludes it.
    Config::set('ai.features.embeddings.modules', ['cms']);

    $model = new SearchableModelStub;
    $model->id = 1;

    $event = new TranslationRequiresReembedding($model, 'it');
    $listener = app(HandleTranslationReembeddingListener::class);
    $listener->handle($event);

    Queue::assertNothingPushed();
});

it('dispatches no GenerateEmbeddingsJob during a deferred bulk run', function (): void {
    $model = new SearchableModelStub;
    $model->id = 1;
    $listener = app(HandleTranslationReembeddingListener::class);

    app(DeferredSearchIndexing::class)->run(
        fn () => $listener->handle(new TranslationRequiresReembedding($model, 'it')),
        batchSize: 10,
        discard: true,
    );

    Queue::assertNothingPushed();
});

it('does nothing while the embeddings setting is not there at all, like the seeded default which is off', function (): void {
    config()->set('ai.features.embeddings', []);

    $model = new SearchableModelStub;
    $model->id = 1;

    app(HandleTranslationReembeddingListener::class)->handle(new TranslationRequiresReembedding($model, 'it'));

    Queue::assertNothingPushed();
});
