<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance\Analysis;

use Laraplate\Core\ApplicationContent\Data\ApplicationContentHit;

/**
 * The contents found for one perspective. `rounds` is 2 when the coverage round ran. `degraded` holds
 * `analysis_unanchored` when the floor against the request could not be applied to this perspective.
 */
final readonly class PerspectiveEvidence
{
    /**
     * @param  list<ApplicationContentHit>  $hits
     * @param  list<string>  $degraded
     */
    public function __construct(
        public PlannedPerspective $perspective,
        public array $hits,
        public int $rounds,
        public array $degraded = [],
    ) {}
}
