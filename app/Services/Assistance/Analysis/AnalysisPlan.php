<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance\Analysis;

/**
 * The perspectives an analysis covers, at least one, and the person's question rewritten to stand alone
 * (the question as asked when the planner gave none), which the floor of the retrieval and the writer use.
 */
final readonly class AnalysisPlan
{
    /**
     * @param  list<PlannedPerspective>  $perspectives
     */
    public function __construct(
        public array $perspectives,
        public string $question,
    ) {}
}
