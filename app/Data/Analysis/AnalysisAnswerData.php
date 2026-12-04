<?php

declare(strict_types=1);

namespace Modules\AI\Data\Analysis;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * The structured output the model is asked for when it writes an analysis: one section per
 * perspective and a comparison across them.
 */
final class AnalysisAnswerData
{
    /**
     * @var list<AnalysisSectionData>
     */
    #[SchemaProperty(description: 'One section per perspective, in the order given.', anyOf: [AnalysisSectionData::class])]
    public array $sections = [];

    #[SchemaProperty(description: 'A comparison of what the perspectives say: where they agree and where they differ. Cite the contents with their numbers in square brackets, like [3].')]
    public string $comparison = '';
}
