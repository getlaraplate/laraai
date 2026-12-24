<?php

declare(strict_types=1);

namespace Laraplate\AI\Data\Analysis;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * The structured output the model is asked for when it writes an analysis: one section per
 * perspective and a comparison across them, both as sentences that name the contents they rest on.
 */
final class AnalysisAnswerData
{
    /**
     * @var list<AnalysisSectionData>
     */
    #[SchemaProperty(description: 'One section per perspective, in the order given.', anyOf: [AnalysisSectionData::class])]
    public array $sections = [];

    /**
     * @var list<AnalysisSentenceData>
     */
    #[SchemaProperty(description: 'A comparison of what the perspectives say, where they agree and where they differ, one sentence at a time, each with the numbers of the contents it relies on.', anyOf: [AnalysisSentenceData::class])]
    public array $comparison = [];
}
