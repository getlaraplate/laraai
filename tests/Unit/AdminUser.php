<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Unit;

use Laraplate\Core\Models\User;
use Override;

class AdminUser extends User
{
    #[Override]
    public function hasRole($roles, ?string $guard = null): bool
    {
        return true;
    }
}
