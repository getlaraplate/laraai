<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laraplate\AI\Ai\Embeddings\EmbeddingDimensionProbe;
use Laraplate\AI\Ai\Embeddings\EmbeddingDriftReference;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;

/**
 * Puts a probe in the container whose provider answers with a vector of $measured components.
 */
function probe_command_with_length(int $measured): void
{
    $provider = Mockery::mock(EmbeddingsProviderInterface::class);
    $provider->shouldReceive('embedText')->andReturn(array_fill(0, $measured, 0.1));

    app()->instance(EmbeddingDimensionProbe::class, new EmbeddingDimensionProbe(
        app(EmbeddingModelRegistry::class),
        static fn (): EmbeddingsProviderInterface => $provider,
    ));
}

beforeEach(function (): void {
    config()->set('ai.servers.embeddings.url', 'http://tei.test:8080');
    Http::preventStrayRequests();
    probe_server_answers('all-MiniLM-L6-v2', ai_test_unit_vector(384));
});

/**
 * The server answers the identity probe with `$model` and `$vector`, and has no /info.
 *
 * @param  list<float>  $vector
 */
function probe_server_answers(?string $model, array $vector): void
{
    Http::swap(new Illuminate\Http\Client\Factory());
    Http::preventStrayRequests();
    Http::fake([
        '*/v1/embeddings' => Http::response([...($model === null ? [] : ['model' => $model]), 'data' => [['index' => 0, 'embedding' => $vector]]]),
        '*/info' => Http::response('not found', 404),
    ]);
}

it('prints the profile, its model and the measured dimensions', function (): void {
    probe_command_with_length(384);

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2'])
        ->expectsOutputToContain('openai_compatible:all-MiniLM-L6-v2')
        ->expectsOutputToContain('all-MiniLM-L6-v2')
        ->expectsOutputToContain('384')
        ->assertSuccessful();
});

it('fails with the mismatch message when declared and measured differ', function (): void {
    probe_command_with_length(768);

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2'])
        ->expectsOutputToContain('declares 384')
        ->assertFailed();
});

it('fails for an unknown profile', function (): void {
    $this->artisan('ai:embeddings:probe', ['profile' => 'nope:nothing'])
        ->expectsOutputToContain('Unknown embedding model profile')
        ->assertFailed();
});

/**
 * Puts a probe in the container whose provider answers each sample text with the vector the
 * callback builds from the text's position in the sample.
 *
 * @param  Closure(int): list<float>  $vectorFor
 */
function probe_command_with_sample_vectors(Closure $vectorFor): void
{
    $provider = Mockery::mock(EmbeddingsProviderInterface::class);
    $provider->shouldReceive('embedText')->andReturnUsing(static function (string $text) use ($vectorFor): array {
        $index = array_search($text, EmbeddingDriftReference::SAMPLE, true);

        return $vectorFor($index === false ? 0 : $index);
    });

    app()->instance(EmbeddingDimensionProbe::class, new EmbeddingDimensionProbe(
        app(EmbeddingModelRegistry::class),
        static fn (): EmbeddingsProviderInterface => $provider,
    ));
}

it('does not touch the reference without the option', function (): void {
    Storage::fake('local');
    probe_command_with_length(384);

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2'])->assertSuccessful();

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('saves a reference with --reference=save', function (): void {
    Storage::fake('local');
    probe_command_with_sample_vectors(static fn (int $index): array => array_replace(array_fill(0, 384, 0.1), [0 => 1.0 + $index]));

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2', '--reference' => 'save'])
        ->expectsOutputToContain('reference saved')
        ->assertSuccessful();

    expect(Storage::disk('local')->allFiles('ai/embedding-references'))->toHaveCount(1);
});

it('compares with the saved reference and succeeds when nothing drifted', function (): void {
    Storage::fake('local');
    $vectorFor = static fn (int $index): array => array_replace(array_fill(0, 384, 0.1), [0 => 1.0 + $index]);
    probe_command_with_sample_vectors($vectorFor);

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2', '--reference' => 'save'])->assertSuccessful();

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2', '--reference' => 'compare'])
        ->expectsOutputToContain('lowest cosine: 1.000000')
        ->assertSuccessful();
});

it('compare fails below the floor and names the text with the lowest cosine', function (): void {
    Storage::fake('local');
    probe_command_with_sample_vectors(static fn (int $index): array => array_replace(array_fill(0, 384, 0.1), [0 => 1.0 + $index]));
    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2', '--reference' => 'save'])->assertSuccessful();

    probe_command_with_sample_vectors(static fn (int $index): array => $index === 2
        ? array_replace(array_fill(0, 384, 0.0), [5 => 1.0])
        : array_replace(array_fill(0, 384, 0.1), [0 => 1.0 + $index]));

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2', '--reference' => 'compare'])
        ->expectsOutputToContain(EmbeddingDriftReference::SAMPLE[2])
        ->expectsOutputToContain('below the floor')
        ->assertFailed();
});

it('compare honours the configured floor', function (): void {
    Storage::fake('local');
    probe_command_with_sample_vectors(static fn (int $index): array => array_replace(array_fill(0, 384, 0.1), [0 => 1.0 + $index]));
    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2', '--reference' => 'save'])->assertSuccessful();

    probe_command_with_sample_vectors(static fn (int $index): array => array_replace(array_fill(0, 384, 0.1), [0 => 1.2 + $index]));

    config()->set('ai.features.embeddings.drift_floor', 0.5);

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2', '--reference' => 'compare'])->assertSuccessful();
});

it('compare without a saved reference fails with a message, not a trace', function (): void {
    Storage::fake('local');
    probe_command_with_sample_vectors(static fn (int $index): array => array_fill(0, 384, 0.1));

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2', '--reference' => 'compare'])
        ->expectsOutputToContain('No embedding reference saved')
        ->assertFailed();
});

it('rejects an unknown --reference value', function (): void {
    probe_command_with_length(384);

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2', '--reference' => 'nope'])
        ->expectsOutputToContain('--reference')
        ->assertFailed();
});

it('prints a warning for the installation languages the profile does not declare and still succeeds', function (): void {
    config([
        'app.available_locales' => ['en', 'it', 'de'],
        'ai.features.embeddings.models.openai_compatible:all-MiniLM-L6-v2.languages' => ['en'],
    ]);
    probe_command_with_length(384);

    $exitCode = Artisan::call('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2']);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('warning:')->toContain('it, de');
});

it('prints no language warning when the languages are unknown or all covered', function (array $languages): void {
    config([
        'app.available_locales' => ['en', 'it'],
        'ai.features.embeddings.models.openai_compatible:all-MiniLM-L6-v2.languages' => $languages,
    ]);
    probe_command_with_length(384);

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2'])
        ->doesntExpectOutputToContain('warning:')
        ->assertSuccessful();
})->with([
    'unknown' => [[]],
    'any' => [['*']],
    'every locale' => [['it', 'en']],
]);

it('reports the cosine of the same sentence in two languages as information', function (): void {
    probe_command_with_sample_vectors(static fn (int $index): array => array_replace(array_fill(0, 384, 0.1), [0 => 1.0 + $index]));
    config(['ai.features.embeddings.models.openai_compatible:all-MiniLM-L6-v2.languages' => ['en']]);

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2', '--cross-language' => true])
        ->expectsOutputToContain('cross-language cosine (it/en)')
        ->assertSuccessful();
});

it('does not run the cross-language check without the option', function (): void {
    probe_command_with_length(384);

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2'])
        ->doesntExpectOutputToContain('cross-language')
        ->assertSuccessful();
});

it('fails when the server runs another model than the profile', function (): void {
    probe_command_with_length(384);
    probe_server_answers('BAAI/bge-m3', ai_test_unit_vector(384));

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2'])
        ->expectsOutputToContain('reports model "BAAI/bge-m3"')
        ->assertFailed();
});

it('fails when the server returns vectors that are not normalised for a normalising profile', function (): void {
    probe_command_with_length(384);
    probe_server_answers('all-MiniLM-L6-v2', array_fill(0, 384, 0.5));

    $this->artisan('ai:embeddings:probe', ['profile' => 'openai_compatible:all-MiniLM-L6-v2'])
        ->expectsOutputToContain('not normalised')
        ->assertFailed();
});
