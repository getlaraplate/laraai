<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laraplate\AI\Ai\Embeddings\ActiveEmbeddingProfileProvider;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\Core\Search\Contracts\IVectorProfileProvider;
use Laraplate\Core\Search\DTOs\VectorProfile;

beforeEach(function (): void {
    config()->set('ai.features.embeddings.enabled', true);
    config()->set('ai.features.embeddings.serving_model', 'openai_compatible:intfloat/multilingual-e5-small');
});

function servingProfileProvider(): ActiveEmbeddingProfileProvider
{
    return new ActiveEmbeddingProfileProvider(new EmbeddingModelRegistry);
}

it('answers null while features.embeddings.enabled is off', function (): void {
    config()->set('ai.features.embeddings.enabled', false);

    expect(servingProfileProvider()->current())->toBeNull();
});

it('answers null and logs one warning when the active key is not in config', function (): void {
    config()->set('ai.features.embeddings.serving_model', 'nope:missing');
    Log::spy();

    $provider = servingProfileProvider();

    expect($provider->current())->toBeNull()
        ->and($provider->current())->toBeNull();

    Log::shouldHaveReceived('warning')->once();
});

it('answers the key, dimensions and similarity of the active profile when on', function (): void {
    config()->set('ai.features.embeddings.models.openai_compatible:intfloat/multilingual-e5-small.similarity', 'dot_product');

    $profile = servingProfileProvider()->current();

    expect($profile)->toEqual(new VectorProfile('openai_compatible:intfloat/multilingual-e5-small', 384, 'dot_product'));
});

it('follows the serving model setting', function (): void {
    config()->set('ai.features.embeddings.serving_model', 'openai_compatible:all-MiniLM-L6-v2');

    expect(servingProfileProvider()->current()?->modelKey)->toBe('openai_compatible:all-MiniLM-L6-v2');
});

it('runs no database query', function (): void {
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    servingProfileProvider()->current();

    expect($queries)->toBe([]);
});

it('is the binding Core resolves for the vector profile', function (): void {
    expect(app(IVectorProfileProvider::class))->toBeInstanceOf(ActiveEmbeddingProfileProvider::class);
});
