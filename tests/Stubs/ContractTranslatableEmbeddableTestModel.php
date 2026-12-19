<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laraplate\Core\Contracts\ITranslatableModel;
use Override;

/**
 * An embeddable model that declares the translatable contract without the `HasTranslations` trait:
 * its text is its own `title`, embedded once with no locale, as `prepareDataToEmbedByLocale()` does
 * for any model without the trait. Lets a test check that the switch decides "translated" the same
 * way the embedding does.
 */
final class ContractTranslatableEmbeddableTestModel extends EmbeddableTestModel implements ITranslatableModel
{
    /**
     * @return list<string>
     */
    #[Override]
    public static function getTranslatableFields(): array
    {
        return [];
    }

    #[Override]
    public function getOriginalTranslation(): ?Model
    {
        return null;
    }

    #[Override]
    public function getTranslation(?string $locale = null, ?bool $with_fallback = null): ?Model
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[Override]
    public function setTranslation(string $locale, array $data): static
    {
        return $this;
    }

    #[Override]
    public function hasTranslation(?string $locale = null): bool
    {
        return false;
    }

    #[Override]
    public function autoTranslateEnabledBySettings(): bool
    {
        return false;
    }

    /**
     * @return HasMany<TranslatedEmbeddableTestModelTranslation, $this>
     */
    #[Override]
    public function translations(): HasMany
    {
        return $this->hasMany(TranslatedEmbeddableTestModelTranslation::class, 'translated_embeddable_test_model_id');
    }
}
