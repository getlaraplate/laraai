<?php

declare(strict_types=1);

use Laraplate\AI\Enums\AssistantMode;
use Laraplate\AI\Services\Assistance\Evaluation\AssistantEvaluationDataset;

function assistantDatasetArray(array $o = []): array
{
    return array_replace([
        'version' => '1',
        'corpus_revision' => 'cms-1',
        'module' => 'cms',
        'data_classification' => 'synthetic',
        'cases' => [[
            'id' => 'c1', 'query' => 'how do I publish content?', 'locale' => 'en',
            'module_key' => 'cms', 'expected_surface' => 'application_content',
            'expected_citations' => ['Publishing guide'],
            'expect_clarification' => false, 'expect_refusal' => false,
            'slices' => ['publishing'],
        ]],
    ], $o);
}

it('builds a dataset from a valid array', function (): void {
    $d = AssistantEvaluationDataset::fromArray(assistantDatasetArray());
    expect($d->module)->toBe('cms')->and($d->cases)->toHaveCount(1)->and($d->cases[0]->id)->toBe('c1');
});

it('rejects an unknown top-level key', function (): void {
    expect(fn () => AssistantEvaluationDataset::fromArray(assistantDatasetArray(['x' => 1])))->toThrow(InvalidArgumentException::class);
});

it('rejects a non-synthetic classification', function (): void {
    expect(fn () => AssistantEvaluationDataset::fromArray(assistantDatasetArray(['data_classification' => 'live'])))->toThrow(InvalidArgumentException::class);
});

it('rejects an empty case list', function (): void {
    expect(fn () => AssistantEvaluationDataset::fromArray(assistantDatasetArray(['cases' => []])))->toThrow(InvalidArgumentException::class);
});

it('accepts a null module_key case', function (): void {
    $arr = assistantDatasetArray();
    $arr['cases'][0]['module_key'] = null;
    $arr['cases'][0]['expected_surface'] = 'documentation';
    expect(AssistantEvaluationDataset::fromArray($arr)->cases[0]->moduleKey)->toBeNull();
});

it('reads the optional page and expected proposals of a case', function (): void {
    $arr = assistantDatasetArray();
    $arr['cases'][0]['expected_surface'] = 'documentation';
    $arr['cases'][0]['expected_citations'] = [];
    $arr['cases'][0]['page'] = ['resource' => 'erp/orders', 'proposable' => []];
    $arr['cases'][0]['expected_proposals'] = 0;

    $case = AssistantEvaluationDataset::fromArray($arr)->cases[0];

    expect($case->page)->toBe(['resource' => 'erp/orders', 'proposable' => []])->and($case->expectedProposals)->toBe(0);
});

it('rejects a case with a key outside the schema, a page that is a list or proposals that are not an integer', function (array $extra): void {
    $arr = assistantDatasetArray();
    $arr['cases'][0] = [...$arr['cases'][0], ...$extra];

    expect(fn () => AssistantEvaluationDataset::fromArray($arr))->toThrow(InvalidArgumentException::class);
})->with([
    'an unknown key' => [['tools' => ['write_record']]],
    'a page that is a list' => [['page' => ['erp/orders']]],
    'proposals that are a string' => [['page' => ['resource' => 'erp/orders'], 'expected_proposals' => '1']],
]);

it('reads the analysis surface with its mode and unavailable expectation', function (): void {
    $arr = assistantDatasetArray();
    $arr['cases'][0] = [...$arr['cases'][0], 'expected_surface' => 'analysis', 'expected_citations' => [], 'mode' => 'analysis', 'expect_analysis_unavailable' => true];

    $case = AssistantEvaluationDataset::fromArray($arr)->cases[0];

    expect($case->mode)->toBe(AssistantMode::Analysis)->and($case->expectAnalysisUnavailable)->toBeTrue();
});

it('rejects a mode on another surface, an unknown mode and a mode that is not a string', function (array $extra): void {
    $arr = assistantDatasetArray();
    $arr['cases'][0] = [...$arr['cases'][0], ...$extra];

    expect(fn () => AssistantEvaluationDataset::fromArray($arr))->toThrow(InvalidArgumentException::class);
})->with([
    'a mode on another surface' => [['mode' => 'analysis']],
    'an unknown mode' => [['expected_surface' => 'analysis', 'expected_citations' => [], 'mode' => 'deep']],
    'a mode that is a number' => [['expected_surface' => 'analysis', 'expected_citations' => [], 'mode' => 1]],
    'an unavailable expectation that is a string' => [['expected_surface' => 'analysis', 'expected_citations' => [], 'expect_analysis_unavailable' => 'yes']],
]);

it('loads the analysis dataset', function (): void {
    $dataset = AssistantEvaluationDataset::fromFile(base_path('Modules/AI/docs/rag/evaluations/assistant-analysis.json'));

    expect($dataset->cases)->toHaveCount(3)
        ->and(array_map(static fn ($case): string => $case->expectedSurface, $dataset->cases))->toBe(['analysis', 'analysis', 'analysis'])
        ->and(array_map(static fn ($case): bool => $case->expectAnalysisUnavailable, $dataset->cases))->toBe([false, false, true]);
});
