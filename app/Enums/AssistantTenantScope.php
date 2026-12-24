<?php

declare(strict_types=1);

namespace Laraplate\AI\Enums;

enum AssistantTenantScope: string
{
    case Global = 'global';
    case Tenant = 'tenant';
}
