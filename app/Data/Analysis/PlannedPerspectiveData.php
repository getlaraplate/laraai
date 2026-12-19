<?php

declare(strict_types=1);

namespace Laraplate\AI\Data\Analysis;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * One perspective of the plan the model writes for an analysis: its key, its label and the short
 * keyword queries that look for it.
 */
final class PlannedPerspectiveData
{
    #[SchemaProperty(description: 'The key of a configured perspective, or a short lowercase slug for one you propose.')]
    public string $key = '';

    #[SchemaProperty(description: 'The human label of the perspective.')]
    public string $label = '';

    /**
     * @var list<string>
     */
    #[SchemaProperty(description: 'Short keyword queries in the language of the question, naming the people, places, organizations and events relevant to this perspective.')]
    public array $queries = [];
}
