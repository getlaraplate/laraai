<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelProfile;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Ai\Embeddings\QueryEmbeddingCache;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchCorpus;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchVerifier;
use Laraplate\AI\Ai\Embeddings\Switching\SearchIndexInspector;
use Laraplate\AI\Contracts\IEmbeddableModels;
use Laraplate\AI\Contracts\IEmbeddingService;
use Laraplate\AI\Tests\Stubs\Embeddings\RecordingEmbeddingsProvider;
use Laraplate\Core\Search\Contracts\ITextEmbedder;
use Mockery\MockInterface;

/**
 * A verifier over an empty corpus whose target provider records the texts it is sent.
 *
 * @return array{EmbeddingSwitchVerifier, RecordingEmbeddingsProvider, EmbeddingModelProfile}
 */
function verifierRecordingTheTarget(): array
{
    $registry = app(EmbeddingModelRegistry::class);
    $configured = $registry->get($registry->keys()[0]);
    $target = new EmbeddingModelProfile(
        $configured->key,
        $configured->provider,
        $configured->serviceModel,
        3,
        $configured->queryPrefix,
        $configured->passagePrefix,
        $configured->similarity,
        $configured->normalize,
    );

    $provider = new RecordingEmbeddingsProvider;
    $service = Mockery::mock(IEmbeddingService::class, static function (MockInterface $mock) use ($provider): void {
        $mock->shouldReceive('getEmbeddingsProvider')->andReturn($provider);
        $mock->shouldReceive('embedText')->andReturnUsing(
            static fn (string $text): array => resolve(QueryEmbeddingCache::class)->remember($text, static fn (): array => $provider->embedText($text)),
        );
    });
    app()->instance(IEmbeddingService::class, $service);
    app()->instance(ITextEmbedder::class, Mockery::mock(ITextEmbedder::class, static function (MockInterface $mock) use ($service): void {
        $mock->shouldReceive('embed')->andReturnUsing(static fn (string $text): array => $service->embedText($text));
    }));

    $corpus = new EmbeddingSwitchCorpus(Mockery::mock(IEmbeddableModels::class, static function (MockInterface $mock): void {
        $mock->shouldReceive('all')->andReturn([]);
    }));

    return [new EmbeddingSwitchVerifier($corpus, new SearchIndexInspector, $registry), $provider, $target];
}

it('reaches the target provider on every run, whatever the query cache holds', function (): void {
    Cache::flush();
    config(['ai.features.embeddings.enabled' => true]);
    [$verifier, $provider, $target] = verifierRecordingTheTarget();

    $verifier->verify($target);
    $verifier->verify($target);

    expect($provider->textsSent)->toBe(['test', 'test']);
});

it('runs no smoke vector while the embeddings feature is off', function (): void {
    Cache::flush();
    config(['ai.features.embeddings.enabled' => false]);
    [$verifier, $provider, $target] = verifierRecordingTheTarget();

    $verifier->verify($target);

    expect($provider->textsSent)->toBe([]);
});
