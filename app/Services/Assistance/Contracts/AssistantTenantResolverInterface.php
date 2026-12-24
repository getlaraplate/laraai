<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance\Contracts;

use Laraplate\AI\Services\Assistance\ResolvedAssistantTenant;
use Laraplate\Core\Models\User;

interface AssistantTenantResolverInterface
{
    public function resolveFor(User $user): ResolvedAssistantTenant;
}
