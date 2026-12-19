<?php

declare(strict_types=1);

namespace Laraplate\AI\Ai\Providers\Models;

use Laraplate\AI\Enums\ProviderListingStatus;

final readonly class ProviderOutcome
{
    public function __construct(
        public string $provider,
        public ProviderListingStatus $status,
        public int $modelCount = 0,
        public ?string $error = null,
    ) {}
}
