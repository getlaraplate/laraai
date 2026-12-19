<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance\Analysis;

/**
 * The written analysis: the text, the contents it cites and the coverage summary, one entry per
 * perspective with the contents found for it. `degraded` names what the retrieval of the perspectives
 * could not apply, each once (for example `analysis_unanchored`).
 */
final readonly class AnalysisAnswer
{
    /**
     * @param  list<array{kind: 'content', label: string, reference: string, excerpt: string}>  $citations
     * @param  list<array{key: string, label: string, proposed: bool, contents: int, rounds: int, references: list<array{label: string, reference: string}>}>  $coverage
     * @param  list<string>  $degraded
     */
    public function __construct(
        public string $text,
        public array $citations,
        public array $coverage,
        public array $degraded = [],
    ) {}
}
