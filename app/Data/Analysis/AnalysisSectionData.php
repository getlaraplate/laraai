<?php

declare(strict_types=1);

namespace Modules\AI\Data\Analysis;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * One section of the analysis the model writes: the summary of a single perspective, with the
 * numbers of the contents it rests on in square brackets.
 */
final class AnalysisSectionData
{
    #[SchemaProperty(description: 'The key of the perspective this section summarises, exactly as given.')]
    public string $key = '';

    #[SchemaProperty(description: 'The summary of the perspective. Every claim ends with the number of the content that supports it in square brackets, like [3]. Use only the numbers given.')]
    public string $text = '';
}
