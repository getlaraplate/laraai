<?php

declare(strict_types=1);

namespace Laraplate\AI\Services;

use Laraplate\AI\Contracts\ITranslatableModelClassNames;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Override;

final class DiscoveryTranslatableModelClassNames implements ITranslatableModelClassNames
{
    /**
     * @return list<class-string>
     */
    #[Override]
    public function all(): array
    {
        return models(
            true,
            filter: fn (string $model): bool => class_uses_trait($model, HasTranslations::class),
        );
    }
}
