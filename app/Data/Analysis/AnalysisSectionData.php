<?php

declare(strict_types=1);

namespace Laraplate\AI\Data\Analysis;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * One section of the analysis the model writes: the summary of a single perspective, as sentences that
 * each name the contents they rest on.
 */
final class AnalysisSectionData
{
    #[SchemaProperty(description: 'The key of the perspective this section summarises, exactly as given.')]
    public string $key = '';

    /**
     * @var list<AnalysisSentenceData>
     */
    #[SchemaProperty(description: 'The summary of the perspective, one sentence at a time, each with the numbers of the contents it relies on.', anyOf: [AnalysisSentenceData::class])]
    public array $sentences = [];
}
