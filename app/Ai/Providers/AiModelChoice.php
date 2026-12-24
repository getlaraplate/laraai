<?php

declare(strict_types=1);

namespace Laraplate\AI\Ai\Providers;

use function ai_config_string;

use InvalidArgumentException;
use Laraplate\AI\Enums\AiModelFeature;

/**
 * One provider and model, stored in Settings as `provider:model`, or `provider` alone for
 * providers without a model catalogue (`deepl`). The value splits on the first
 * colon because Ollama ids contain one (`llama3.2:3b`) and provider names never do.
 */
final readonly class AiModelChoice
{
    public function __construct(
        public string $provider,
        public ?string $model = null,
    ) {}

    public static function parse(string $value): self
    {
        $value = mb_trim($value);

        throw_if($value === '', InvalidArgumentException::class, 'An AI model choice cannot be empty');

        $separator = mb_strpos($value, ':');

        if ($separator === false) {
            return new self($value);
        }

        $model = mb_substr($value, $separator + 1);

        return new self(mb_substr($value, 0, $separator), $model === '' ? null : $model);
    }

    /**
     * The overlay writes `ai.{setting name}` when the setting row exists; until then the
     * feature's default choice applies.
     */
    public static function forFeature(AiModelFeature $feature): self
    {
        return self::parse(ai_config_string('ai.' . $feature->settingName(), $feature->defaultChoice()));
    }

    /**
     * The choice of a feature that may run without a model ({@see AiModelFeature::allowsNone()}), or
     * null when Settings holds none (or nothing) for it. A feature that cannot do without one is
     * never null here: it has {@see self::forFeature()}.
     */
    public static function forFeatureOrNone(AiModelFeature $feature): ?self
    {
        $value = mb_trim(ai_config_string('ai.' . $feature->settingName(), $feature->defaultChoice()));

        if ($feature->allowsNone() && ($value === '' || $value === AiModelFeature::NONE)) {
            return null;
        }

        return self::forFeature($feature);
    }

    public function value(): string
    {
        return $this->model === null ? $this->provider : $this->provider . ':' . $this->model;
    }
}
