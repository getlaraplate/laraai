<?php

declare(strict_types=1);

namespace Laraplate\AI\Data;

use Laraplate\AI\Enums\ModerationVerdict;

final readonly class ModerationResult
{
    /**
     * @param  list<string>  $categories
     */
    public function __construct(
        public ModerationVerdict $verdict,
        public float $confidence,
        public array $categories,
        public string $reason,
        public bool $safeToAutoApprove,
    ) {}
}
