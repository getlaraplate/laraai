<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance\Analysis;

/**
 * A perspective of an analysis with the queries that look for it. `proposed` is true when the
 * model chose it and the content type does not configure it.
 */
final readonly class PlannedPerspective
{
    /**
     * @param  list<string>  $queries  one to `queries_per_perspective` keyword queries
     */
    public function __construct(
        public string $key,
        public string $label,
        public bool $proposed,
        public array $queries,
    ) {}
}
