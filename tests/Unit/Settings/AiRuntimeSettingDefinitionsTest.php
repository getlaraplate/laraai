<?php

declare(strict_types=1);

use Laraplate\AI\Database\Seeders\AIDatabaseSeeder;
use Laraplate\AI\Services\ModerationEntitySettings;
use Laraplate\Core\Casts\SettingTypeEnum;

it('defines ai runtime settings with current defaults and choices', function (): void {
    $definitions = collect(AIDatabaseSeeder::runtimeSettingDefinitions())->keyBy('name');

    expect($definitions->get('features.embeddings.enabled')['value'])->toBeFalse()
        ->and($definitions->get('features.faq.splitter.driver')['value'])->toBe('markdown_aware')
        ->and($definitions->get('features.faq.splitter.driver')['choices'])
        ->toBe(['markdown_aware', 'sentence', 'delimiter'])
        ->and($definitions->get('features.moderation.approval_mode')['choices'])->toBe(['threshold', 'dual']);
});

it('defines the switches and tuning values that were env variables, with the defaults they had', function (string $name, mixed $value, SettingTypeEnum $type, ?array $choices): void {
    $definition = collect(AIDatabaseSeeder::runtimeSettingDefinitions())->keyBy('name')->get($name);

    expect($definition)->not->toBeNull()
        ->and($definition['value'])->toBe($value)
        ->and($definition['type'])->toBe($type)
        ->and($definition['choices'])->toBe($choices)
        ->and($definition['group_name'])->toBe('ai')
        ->and(config('ai.' . $name))->toBe($value);
})->with([
    'text generation switch' => ['features.text_generation.enabled', false, SettingTypeEnum::Boolean, null],
    'text generation length' => ['features.text_generation.max_output_chars', 500, SettingTypeEnum::Integer, null],
    'text generation cache' => ['features.text_generation.cache_ttl_seconds', 0, SettingTypeEnum::Integer, null],
    'text generation rate' => ['features.text_generation.rate_limit.max', 60, SettingTypeEnum::Integer, null],
    'text generation window' => ['features.text_generation.rate_limit.per_seconds', 60, SettingTypeEnum::Integer, null],
    'documentation vector store' => ['features.faq.vector_store', 'elasticsearch', SettingTypeEnum::String, ['elasticsearch', 'filesystem']],
    'documentation policy version' => ['features.faq.policy_classification_version', 'in-app-docs-v1', SettingTypeEnum::String, null],
    'moderation queue' => ['features.moderation.queue', 'default', SettingTypeEnum::String, null],
    'documentation query log switch' => ['features.faq.query_logging.enabled', false, SettingTypeEnum::Boolean, null],
    'documentation query log text' => ['features.faq.query_logging.query_text_mode', 'raw', SettingTypeEnum::String, ['raw', 'off']],
    'documentation query log retention' => ['features.faq.query_logging.retention_days', 30, SettingTypeEnum::Integer, null],
    'media near-duplicate distance' => ['features.media_analysis.near_duplicate_distance', 0, SettingTypeEnum::Integer, [0, 2, 4, 6, 8, 10]],
    'search orchestration switch' => ['features.search_orchestration.enabled', true, SettingTypeEnum::Boolean, null],
    'analysis switch' => ['features.analysis.enabled', false, SettingTypeEnum::Boolean, null],
    'analysis queries' => ['features.analysis.queries_per_perspective', 3, SettingTypeEnum::Integer, null],
    'analysis proposed max' => ['features.analysis.proposed_max', 4, SettingTypeEnum::Integer, null],
    'analysis results' => ['features.analysis.results_per_perspective', 8, SettingTypeEnum::Integer, null],
    'analysis minimum' => ['features.analysis.min_per_perspective', 3, SettingTypeEnum::Integer, null],
    'analysis anchor' => ['features.analysis.perspective_anchor', 0.5, SettingTypeEnum::Float, null],
    'analysis floor' => ['features.analysis.request_floor', 0.2, SettingTypeEnum::Float, null],
    'analysis timeout' => ['features.analysis.timeout', 20.0, SettingTypeEnum::Float, null],
    'search orchestration timeout' => ['features.search_orchestration.timeout', 10.0, SettingTypeEnum::Float, null],
]);

it('keeps every setting description within the 255 characters of the core_settings column', function (): void {
    $definitions = [
        ...AIDatabaseSeeder::runtimeSettingDefinitions(),
        ...AIDatabaseSeeder::modelSettingDefinitions(),
        ...app(ModerationEntitySettings::class)->definitions(),
    ];

    $too_long = collect($definitions)
        ->filter(fn (array $definition): bool => mb_strlen($definition['description']) > 255)
        ->pluck('name')
        ->all();

    expect($too_long)->toBe([]);
});
