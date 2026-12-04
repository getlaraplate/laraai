<?php

declare(strict_types=1);

namespace Modules\AI\Data\Analysis;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * The structured output the model is asked for when it plans an analysis by perspectives. The list
 * is under `perspectives` because a structured output is an object.
 */
final class AnalysisPlanData
{
    /**
     * @var list<PlannedPerspectiveData>
     */
    #[SchemaProperty(description: 'The perspectives to analyse the question from, each with its queries.', anyOf: [PlannedPerspectiveData::class])]
    public array $perspectives = [];
}
