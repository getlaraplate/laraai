<?php

declare(strict_types=1);

namespace Laraplate\AI\Jobs;

use DateTimeInterface;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Laraplate\AI\Services\Translation\TranslationService;
use Laraplate\Core\Contracts\ITranslatableModel;
use Laraplate\Core\Events\ModelPreProcessingCompleted;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\Search\Traits\Searchable;
use Laraplate\Core\Versioning\Data\VersionSetOptions;
use Throwable;

final class TranslateModelJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $maxExceptions = 3;

    public bool $deleteWhenMissingModels = true;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 60, 120];

    public int $timeout = 300;

    /**
     * @param  array<string>  $locales
     */
    public function __construct(
        private readonly Model $model,
        private readonly array $locales = [],
        private readonly bool $force = false,
    ) {
        $this->onQueue('translations');
    }

    /**
     * Time-based retry bound. It replaces the tries count, which a release by the
     * `translations` rate limiter consumed: a bulk translation burst failed
     * permanently after three throttled releases. Real errors are still bounded by
     * $maxExceptions.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes((int) config('ai.features.translation.retry_until_minutes', 1440));
    }

    /**
     * @return array<int, RateLimited>
     */
    public function middleware(): array
    {
        return [
            new RateLimited('translations'),
        ];
    }

    /**
     * @codeCoverageIgnore
     */
    public function handle(TranslationService $translation_service): void
    {
        $model = $this->model->fresh();

        if (! $model instanceof Model) {
            Log::warning('Model not found for translation', [
                'model_class' => $this->model::class,
                'model_id' => $this->model->getKey(),
            ]);

            return;
        }

        if (! $this->isTranslatable($model)) {
            return;
        }

        $default_locale = LocaleContext::getDefault();
        $default_translation = $this->resolveSourceTranslation($model, $default_locale);

        if (! $default_translation instanceof Model) {
            Log::warning('Default translation not found', [
                'model_class' => $model::class,
                'model_id' => $model->getKey(),
            ]);

            return;
        }

        $locales_to_translate = $this->locales === [] ? LocaleContext::getAvailable() : $this->locales;
        $locales_to_translate = array_filter($locales_to_translate, fn (string $locale): bool => $locale !== $default_locale);

        $failure = null;
        $translate_locales = function () use ($model, $locales_to_translate, $default_translation, $translation_service, &$failure): void {
            foreach ($locales_to_translate as $locale) {
                if (! $this->force && $model->hasTranslation($locale)) {
                    continue;
                }

                try {
                    $this->translateModel($model, $default_translation, $locale, $translation_service);
                } catch (Exception $e) {
                    Log::error('Translation failed for model', [
                        'model_class' => $model::class,
                        'model_id' => $model->getKey(),
                        'locale' => $locale,
                        'error' => $e->getMessage(),
                    ]);

                    $failure ??= $e;
                }
            }
        };

        // The machine translation is a revision of its own, with no human author, so it never merges with the
        // revision of whoever saved the source text (D28). A locale that fails does not undo the others.
        if (method_exists($model, 'withinRevision')) {
            $model->withinRevision($translate_locales, new VersionSetOptions(reason: 'ai-translation'));
        } else {
            $translate_locales();
        }

        // Indexing waits for this event. On failure it is sent by failed(), once the queue
        // gives up, so a retry does not index a half-translated model.
        if ($failure === null && class_uses_trait($model, Searchable::class)) {
            event(new ModelPreProcessingCompleted($model, 'translation'));
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * The queue gave up (all tries spent, or a timeout): let indexing proceed with the
     * translations that were saved, instead of waiting for a completion that never comes.
     */
    public function failed(Throwable $exception): void
    {
        if (class_uses_trait($this->model, Searchable::class)) {
            event(new ModelPreProcessingCompleted($this->model, 'translation'));
        }
    }

    private function resolveSourceTranslation(Model $model, string $default_locale): ?Model
    {
        if (method_exists($model, 'getOriginalTranslation')) {
            $original = $model->getOriginalTranslation();

            if ($original instanceof Model) {
                return $original;
            }
        }

        if (! method_exists($model, 'getTranslation')) {
            return null;
        }

        return $model->getTranslation($default_locale);
    }

    /**
     * @codeCoverageIgnore
     */
    private function translateModel(
        Model $model,
        Model $default_translation,
        string $locale,
        TranslationService $translation_service,
    ): void {
        if (! method_exists($model, 'getTranslatableFields') || ! method_exists($model, 'setTranslation')) {
            return;
        }

        $default_locale = LocaleContext::getDefault();
        $sources = [];
        $strings = [];

        foreach ($model::getTranslatableFields() as $field) {
            $value = $default_translation->getAttribute($field);

            if (empty($value)) {
                continue;
            }

            if ($field === 'components' && is_array($value)) {
                $value = $this->normalizeStringKeyedArray($value);
                $this->collectComponentStrings($value, $strings);
            } elseif (is_string($value)) {
                $strings[] = $value;
            }

            $sources[$field] = $value;
        }

        $translations = $this->translateStrings($strings, $default_locale, $locale, $translation_service);
        $translated_data = [];

        foreach ($sources as $field => $value) {
            if ($field === 'components' && is_array($value)) {
                $translated_data[$field] = $this->applyComponentTranslations($this->normalizeStringKeyedArray($value), $translations);
            } elseif (is_string($value)) {
                $translated_data[$field] = $translations[$value];
            } else {
                $translated_data[$field] = $value;
            }
        }

        $model->setTranslation($locale, $translated_data);
    }

    /**
     * Translates every distinct string in one batch, so a locale costs one provider request per
     * `ai.features.translation.batch_size` strings instead of one per string.
     *
     * @param  list<string>  $strings
     * @return array<string, string> the translation of each string, by the string
     */
    private function translateStrings(array $strings, string $from_locale, string $to_locale, TranslationService $translation_service): array
    {
        $distinct = array_values(array_unique($strings));

        if ($distinct === []) {
            return [];
        }

        $translated = $translation_service->translateBatch($distinct, $from_locale, $to_locale);
        $map = [];

        foreach ($distinct as $position => $text) {
            $map[$text] = $translated[$position];
        }

        return $map;
    }

    /**
     * @phpstan-assert-if-true ITranslatableModel&Model $model
     */
    private function isTranslatable(Model $model): bool
    {
        return in_array(HasTranslations::class, class_uses_recursive($model), true);
    }

    /**
     * @param  array<mixed, mixed>  $value
     * @return array<string, mixed>
     */
    private function normalizeStringKeyedArray(array $value): array
    {
        $normalized = [];

        foreach ($value as $key => $item) {
            $normalized[(string) $key] = $item;
        }

        return $normalized;
    }

    /**
     * The strings of a components tree that are to be translated, in `$strings`.
     *
     * @param  array<string, mixed>  $components
     * @param  list<string>  $strings
     */
    private function collectComponentStrings(array $components, array &$strings): void
    {
        foreach ($components as $value) {
            if (is_string($value) && ($value !== '' && $value !== '0')) {
                $strings[] = $value;
            } elseif (is_array($value)) {
                $this->collectComponentStrings($this->normalizeStringKeyedArray($value), $strings);
            }
        }
    }

    /**
     * The components tree with each string replaced by its translation.
     *
     * @param  array<string, mixed>  $components
     * @param  array<string, string>  $translations
     * @return array<string, mixed>
     */
    private function applyComponentTranslations(array $components, array $translations): array
    {
        $translated = [];

        foreach ($components as $key => $value) {
            if (is_string($value) && ($value !== '' && $value !== '0')) {
                $translated[$key] = $translations[$value];
            } elseif (is_array($value)) {
                $translated[$key] = $this->applyComponentTranslations($this->normalizeStringKeyedArray($value), $translations);
            } else {
                $translated[$key] = $value;
            }
        }

        return $translated;
    }
}
