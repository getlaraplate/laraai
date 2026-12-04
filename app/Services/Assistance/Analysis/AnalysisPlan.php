<?php

declare(strict_types=1);

namespace Modules\AI\Services\Assistance\Analysis;

/**
 * The perspectives an analysis covers, at least one.
 */
final readonly class AnalysisPlan
{
    /**
     * @param  list<PlannedPerspective>  $perspectives
     */
    public function __construct(public array $perspectives) {}
}
