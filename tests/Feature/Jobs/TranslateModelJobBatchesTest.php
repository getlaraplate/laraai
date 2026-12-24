<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Laraplate\AI\Jobs\TranslateModelJob;
use Laraplate\AI\Services\Translation\AiTranslationService;
use Laraplate\AI\Services\Translation\TranslationService;
use Laraplate\AI\Tests\Stubs\TranslateModelJobStub;
use Laraplate\AI\Tests\Stubs\Translation\EchoTranslationService;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Testing\FakeAIProvider;

beforeEach(function (): void {
    Config::set('app.locale', 'en');
});

/**
 * @param  list<string>  $fields
 */
function batchedJobModel(array $fields, array $components = []): TranslateModelJobStub
{
    $source = Mockery::mock(Model::class)->makePartial();

    foreach ($fields as $index => $field) {
        $source->{$field} = 'text ' . ($index + 1);
    }

    if ($components !== []) {
        $source->components = $components;
    }

    $model = new TranslateModelJobStub;
    $model->defaultTranslation = $source;
    $model->hasTranslationResult = false;
    TranslateModelJobStub::$translatableFields = $components === [] ? $fields : [...$fields, 'components'];

    return $model;
}

it('makes one provider call per locale for a model with 12 fields and 3 locales, with the per-field result', function (): void {
    $fields = array_map(static fn (int $n): string => 'field_' . $n, range(1, 12));
    $model = batchedJobModel($fields);
    $provider = new EchoTranslationService;

    (new TranslateModelJob($model, ['it', 'fr', 'de'], true))->handle(new TranslationService($provider));

    expect($provider->singleCalls)->toBe(0)
        ->and($provider->batchSizes)->toBe([12, 12, 12])
        ->and($model->setTranslationCalls)->toHaveCount(3);

    foreach ($model->setTranslationCalls as $call) {
        $expected = [];

        foreach ($fields as $index => $field) {
            $expected[$field] = '[' . $call['locale'] . '] text ' . ($index + 1);
        }

        expect($call['data'])->toBe($expected);
    }
});

it('collects the strings of the components into the same batch and keeps their structure', function (): void {
    $model = batchedJobModel(['title'], ['hero' => ['heading' => 'Big', 'items' => ['One', 'Two'], 'count' => 3, 'blank' => '']]);
    $provider = new EchoTranslationService;

    (new TranslateModelJob($model, ['it'], true))->handle(new TranslationService($provider));

    expect($provider->batchSizes)->toBe([4])
        ->and($model->setTranslationCalls[0]['data'])->toBe([
            'title' => '[it] text 1',
            'components' => ['hero' => ['heading' => '[it] Big', 'items' => ['[it] One', '[it] Two'], 'count' => 3, 'blank' => '']],
        ]);
});

it('sends a text that repeats once', function (): void {
    $model = batchedJobModel([], ['a' => 'Same', 'b' => 'Same']);
    $provider = new EchoTranslationService;

    (new TranslateModelJob($model, ['it'], true))->handle(new TranslationService($provider));

    expect($provider->batchSizes)->toBe([1])
        ->and($model->setTranslationCalls[0]['data'])->toBe(['components' => ['a' => '[it] Same', 'b' => '[it] Same']]);
});

it('splits a locale into provider requests of batch_size texts', function (): void {
    Config::set('ai.features.translation.batch_size', 40);
    $texts = array_map(static fn (int $n): string => 'text ' . $n, range(1, 90));
    $provider = new EchoTranslationService;

    $result = (new TranslationService($provider))->translateBatch($texts, 'en', 'it');

    expect($provider->batchSizes)->toBe([40, 40, 10])
        ->and($result[0])->toBe('[it] text 1')
        ->and($result[89])->toBe('[it] text 90');
});

it('answers a repeated batch from the cache without calling the provider', function (): void {
    $provider = new EchoTranslationService;
    $service = new TranslationService($provider);

    $service->translateBatch(['Hello', 'World'], 'en', 'it');
    $again = $service->translateBatch(['World', 'New'], 'en', 'it');

    expect($provider->batchSizes)->toBe([2, 1])
        ->and($again)->toBe(['[it] World', '[it] New']);
});

it('sends a batch to an AI model in one request and reads the JSON list it answers', function (): void {
    $provider = new FakeAIProvider(new AssistantMessage('["Ciao","Mondo"]'));
    $service = new AiTranslationService(
        chatAgentFactory: static fn (?string $name): Laraplate\AI\Ai\Agents\ChatAgent => Laraplate\AI\Ai\Agents\ChatAgent::make(systemPrompt: 'Translate.')->setAiProvider($provider),
    );

    expect($service->translateBatch(['Hello', 'World'], 'en', 'it'))->toBe(['Ciao', 'Mondo']);

    $provider->assertCallCount(1);
});

it('falls back to one request per text when the model does not answer a list of the same size', function (): void {
    $provider = new FakeAIProvider(new AssistantMessage('not json'), new AssistantMessage('Ciao'), new AssistantMessage('Mondo'));
    $service = new AiTranslationService(
        chatAgentFactory: static fn (?string $name): Laraplate\AI\Ai\Agents\ChatAgent => Laraplate\AI\Ai\Agents\ChatAgent::make(systemPrompt: 'Translate.')->setAiProvider($provider),
    );

    expect($service->translateBatch(['Hello', 'World'], 'en', 'it'))->toBe(['Ciao', 'Mondo']);

    $provider->assertCallCount(3);
});
