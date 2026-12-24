<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Translation;

use function ai_config_bool;
use function ai_config_int;

use Illuminate\Support\Facades\Cache;
use Laraplate\AI\Ai\Providers\AiModelChoice;
use Laraplate\AI\Enums\AiModelFeature;
use Laraplate\AI\Exceptions\TranslationException;

final class TranslationService implements TranslationServiceInterface
{
    private readonly TranslationServiceInterface $service;

    private readonly bool $cache_enabled;

    /**
     * The chosen provider and model: a cached translation belongs to the service that made it.
     */
    private readonly string $cache_scope;

    /**
     * In-memory cache for translations during the request.
     *
     * @var array<string, string>
     */
    private array $memory_cache = [];

    /**
     * DeepL or an AI model, as chosen in Settings, unless `$service` is given (a test double). No fallback:
     * a failure propagates, so nothing is cached and the queued translation is retried.
     */
    public function __construct(?TranslationServiceInterface $service = null)
    {
        $this->cache_enabled = ai_config_bool('core.translations.cache.enabled', true);

        if ($service instanceof TranslationServiceInterface) {
            $this->cache_scope = $service::class;
            $this->service = $service;

            return;
        }

        $choice = AiModelChoice::forFeature(AiModelFeature::Translation);
        $this->cache_scope = $choice->value();

        $this->service = $choice->provider === 'deepl'
            ? new DeepLTranslationService()
            : new AiTranslationService(provider: $choice->provider, model: $choice->model);
    }

    public function translate(string $text, string $from_locale, string $to_locale): string
    {
        if ($text === '' || $text === '0') {
            return $text;
        }

        $cache_key = $this->getCacheKey($text, $from_locale, $to_locale);

        // Check in-memory cache first
        if (isset($this->memory_cache[$cache_key])) {
            return $this->memory_cache[$cache_key];
        }

        // Check cache
        if (! $this->cache_enabled) {
            $translated = $this->performTranslation($text, $from_locale, $to_locale);
            // Store in memory even if external cache is disabled
            $this->memory_cache[$cache_key] = $translated;

            return $translated;
        }

        $translated = Cache::remember($cache_key, now()->addDays(30), fn (): string => $this->performTranslation($text, $from_locale, $to_locale));

        // Store in memory
        $this->memory_cache[$cache_key] = $translated;

        return $translated;
    }

    /**
     * Translates `$texts` with one provider request per `ai.features.translation.batch_size` texts (40 by
     * default) that neither the request nor the cache already answers; a text that repeats is sent once.
     * The result keeps the order of `$texts`.
     */
    public function translateBatch(array $texts, string $from_locale, string $to_locale): array
    {
        if ($texts === []) {
            return [];
        }

        $pending = [];

        foreach ($texts as $text) {
            if ($text === '' || $text === '0') {
                continue;
            }

            $cache_key = $this->getCacheKey($text, $from_locale, $to_locale);

            if (isset($this->memory_cache[$cache_key])) {
                continue;
            }

            $cached = $this->cache_enabled ? Cache::get($cache_key) : null;

            if (is_string($cached)) {
                $this->memory_cache[$cache_key] = $cached;

                continue;
            }

            $pending[$cache_key] = $text;
        }

        $size = max(1, ai_config_int('ai.features.translation.batch_size', 40));

        foreach (array_chunk($pending, $size, true) as $chunk) {
            $translated = array_values($this->service->translateBatch(array_values($chunk), $from_locale, $to_locale));

            if (count($translated) !== count($chunk)) {
                throw new TranslationException('The translation provider answered ' . count($translated) . ' texts for ' . count($chunk) . '.');
            }

            foreach (array_keys($chunk) as $position => $cache_key) {
                $this->memory_cache[$cache_key] = $translated[$position];

                if ($this->cache_enabled) {
                    Cache::put($cache_key, $translated[$position], now()->addDays(30));
                }
            }
        }

        $translations = [];

        foreach ($texts as $text) {
            $translations[] = $text === '' || $text === '0'
                ? $text
                : $this->memory_cache[$this->getCacheKey($text, $from_locale, $to_locale)];
        }

        return $translations;
    }

    private function performTranslation(string $text, string $from_locale, string $to_locale): string
    {
        return $this->service->translate($text, $from_locale, $to_locale);
    }

    private function getCacheKey(string $text, string $from_locale, string $to_locale): string
    {
        return 'translation:' . md5($this->cache_scope . '|' . $text . $from_locale . $to_locale);
    }
}
