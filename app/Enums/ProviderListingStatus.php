<?php

declare(strict_types=1);

namespace Laraplate\AI\Enums;

enum ProviderListingStatus: string
{
    case Listed = 'listed';
    case NotConfigured = 'not_configured';
    case Failed = 'failed';
}
