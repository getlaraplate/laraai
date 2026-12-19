<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchCorpus;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchPhaseFailed;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchVerifier;
use Laraplate\AI\Ai\Embeddings\Switching\SearchIndexInspector;
use Laraplate\AI\Contracts\IEmbeddableModels;
use Laraplate\AI\Tests\Stubs\ContractTranslatableEmbeddableTestModel;
use Laraplate\AI\Tests\Stubs\TranslatedEmbeddableTestModel;
use Laraplate\AI\Tests\Stubs\TranslatedEmbeddableTestModelTranslation;
use Laraplate\Core\Models\ModelEmbedding;
use Laravel\Scout\EngineManager;
use Mockery\MockInterface;

const PER_LOCALE_TARGET = 'openai_compatible:all-MiniLM-L6-v2';

beforeEach(function (): void {
    config()->set('ai.features.embeddings.enabled', false);
    config()->set('scout.driver', 'collection');
    app(EngineManager::class)->forgetDrivers();

    Schema::create('translated_embeddable_test_models', static function ($table): void {
        $table->id();
    });

    Schema::create('translated_embeddable_test_model_translations', static function ($table): void {
        $table->id();
        $table->unsignedBigInteger('translated_embeddable_test_model_id');
        $table->string('locale', 10);
        $table->text('title')->nullable();
    });
});

/**
 * A record translated in Italian and English, with a row of the target for each of `$embeddedLocales`.
 *
 * @param  list<string>  $embeddedLocales
 */
function per_locale_record(array $embeddedLocales): TranslatedEmbeddableTestModel
{
    $record = new TranslatedEmbeddableTestModel();
    $record->saveQuietly();

    foreach (['it' => 'Titolo', 'en' => 'Title'] as $locale => $title) {
        TranslatedEmbeddableTestModelTranslation::query()->create([
            'translated_embeddable_test_model_id' => $record->id,
            'locale' => $locale,
            'title' => $title,
        ]);
    }

    foreach ($embeddedLocales as $locale) {
        ModelEmbedding::query()->insert([
            'model_type' => $record->getMorphClass(),
            'model_id' => $record->id,
            'locale' => $locale,
            'embedding' => '[0.1,0.2]',
            'model_key' => PER_LOCALE_TARGET,
            'content_hash' => 'h',
        ]);
    }

    return $record;
}

function per_locale_verifier(): EmbeddingSwitchVerifier
{
    $corpus = new EmbeddingSwitchCorpus(Mockery::mock(IEmbeddableModels::class, static function (MockInterface $mock): void {
        $mock->shouldReceive('all')->andReturn([TranslatedEmbeddableTestModel::class]);
    }));

    return new EmbeddingSwitchVerifier($corpus, new SearchIndexInspector, app(EmbeddingModelRegistry::class));
}

it('fails the verification of a translated record embedded in only one of its two locales', function (): void {
    per_locale_record(['it', 'en']);
    $partial = per_locale_record(['it']);
    $target = app(EmbeddingModelRegistry::class)->get(PER_LOCALE_TARGET);

    expect(fn () => per_locale_verifier()->verify($target))
        ->toThrow(EmbeddingSwitchPhaseFailed::class, '#' . $partial->getKey());
});

it('verifies a translated corpus whose records have a row of the target for every locale', function (): void {
    per_locale_record(['it', 'en']);
    per_locale_record(['it', 'en']);
    $target = app(EmbeddingModelRegistry::class)->get(PER_LOCALE_TARGET);

    expect(fn () => per_locale_verifier()->verify($target))->not->toThrow(EmbeddingSwitchPhaseFailed::class);
});

it('decides a model is translated the way the embedding does, by the HasTranslations trait', function (): void {
    Schema::create('embeddable_test_models', static function ($table): void {
        $table->id();
        $table->string('title')->nullable();
    });
    $record = new ContractTranslatableEmbeddableTestModel(['title' => 'Alone']);
    $record->saveQuietly();
    $corpus = new EmbeddingSwitchCorpus(Mockery::mock(IEmbeddableModels::class));

    $missing = $corpus->missing(PER_LOCALE_TARGET, 10, null, ContractTranslatableEmbeddableTestModel::class);

    expect($missing['pending'])->toBe([['class' => ContractTranslatableEmbeddableTestModel::class, 'key' => $record->getKey()]]);
});
