<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance;

use Laraplate\AI\Services\Assistance\Contracts\AssistantTenantResolverInterface;
use Laraplate\Core\Models\User;

final readonly class GlobalAssistantTenantResolver implements AssistantTenantResolverInterface
{
    public function resolveFor(User $user): ResolvedAssistantTenant
    {
        return ResolvedAssistantTenant::global();
    }
}
