<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance;

use InvalidArgumentException;
use Laraplate\AI\Enums\AssistantTenantScope;

final readonly class ResolvedAssistantTenant
{
    private function __construct(
        public AssistantTenantScope $scope,
        public ?string $tenantId,
    ) {
        if ($scope === AssistantTenantScope::Global && $tenantId !== null) {
            throw new InvalidArgumentException('Global assistant scope cannot have a tenant ID.');
        }

        if ($scope === AssistantTenantScope::Tenant && ($tenantId === null || mb_trim($tenantId) === '')) {
            throw new InvalidArgumentException('Tenant assistant scope requires a tenant ID.');
        }
    }

    public static function global(): self
    {
        return new self(AssistantTenantScope::Global, null);
    }

    public static function tenant(string $tenant_id): self
    {
        return new self(AssistantTenantScope::Tenant, mb_trim($tenant_id));
    }
}
