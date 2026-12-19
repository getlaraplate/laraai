<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance\Contracts;

use Laraplate\AI\Services\Assistance\Policies\AssistanceSafetyDecision;

interface AssistanceSafetyClassifierInterface
{
    public function classify(string $input): AssistanceSafetyDecision;
}
