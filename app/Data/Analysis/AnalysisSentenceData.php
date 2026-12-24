<?php

declare(strict_types=1);

namespace Laraplate\AI\Data\Analysis;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * One sentence of the analysis the model writes: its text, with no citation marker, and the numbers of
 * the contents it rests on.
 */
final class AnalysisSentenceData
{
    #[SchemaProperty(description: 'One sentence of plain text. Never write a citation marker or a number in square brackets here.')]
    public string $text = '';

    /**
     * Read as integers or numeric strings: the schema of a list of scalars is a list of strings.
     *
     * @var list<int|string>
     */
    #[SchemaProperty(description: 'The numbers n of the contents this sentence relies on, as given in the evidence. Empty only for a sentence that relies on no content.')]
    public array $sources = [];
}
