<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs;

use Laraplate\AI\Tests\Unit\SearchableModelStub;
use Override;

/**
 * A searchable model whose key is not a scalar, for the code that caches by key.
 */
final class CompoundKeySearchableModel extends SearchableModelStub
{
    #[Override]
    public function getKey(): mixed
    {
        return ['compound'];
    }
}
