<?php

declare(strict_types=1);

namespace Laraplate\AI\Data\Analysis;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * The structured output the model is asked for when it plans an analysis by perspectives: the question
 * rewritten to stand alone, and the perspectives, under `perspectives` because a structured output is an
 * object.
 */
final class AnalysisPlanData
{
    #[SchemaProperty(description: 'The person\'s question rewritten to stand alone, in its language, naming the subject the earlier turns give it. The question as written when it already stands alone.')]
    public string $question = '';

    /**
     * @var list<PlannedPerspectiveData>
     */
    #[SchemaProperty(description: 'The perspectives to analyse the question from, each with its queries.', anyOf: [PlannedPerspectiveData::class])]
    public array $perspectives = [];
}
