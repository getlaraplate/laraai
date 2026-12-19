<?php

declare(strict_types=1);

namespace Laraplate\AI\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laraplate\AI\Contracts\ITranslatableModelClassNames;
use Laraplate\AI\Jobs\TranslateModelJob;
use Laraplate\AI\Services\Translation\TranslationService;
use Laraplate\Core\Helpers\LocaleContext;
use Override;
use Throwable;

final class TranslateMissingCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    #[Override]
    protected $signature = 'model:translate-missing
                            {model : The model to translate}
                            {--locale= : Specific locale to check for missing translations}
                            {--sync : Run synchronously instead of queued}';

    /**
     * The console command description.
     */
    #[Override]
    protected $description = 'Find and translate models with missing translations <fg=magenta>(✨ Laraplate\AI)</fg=magenta>';

    public function __construct(private readonly ITranslatableModelClassNames $translatable_model_class_names)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @codeCoverageIgnore Depends on Core module (LocaleContext)
     */
    public function handle(): int
    {
        $model_type = $this->argument('model');
        $locale = $this->option('locale');
        $sync = $this->option('sync');

        $default_locale = LocaleContext::getDefault();
        $locales_to_check = $locale ? [$locale] : array_filter(
            LocaleContext::getAvailable(),
            fn (string $l): bool => $l !== $default_locale,
        );

        $translatable_models = $this->translatable_model_class_names->all();

        if (! Str::contains($model_type, '\\')) {
            $model_type = '\\' . $model_type;
        }
        $model_class = array_filter($translatable_models, fn (string $model): bool => Str::endsWith($model, $model_type));

        if ($model_class === []) {
            $this->error("Invalid model type: {$model_type}. Not found or not translatable");

            return Command::FAILURE;
        }

        if (count($model_class) > 1) {
            $this->error('Multiple models found: ' . implode(', ', $model_class));

            return Command::FAILURE;
        }

        $model_class = head($model_class);

        if (! is_string($model_class) || $model_class === '') {
            $this->error("Invalid model type: {$model_type}. Not found or not translatable");

            return Command::FAILURE;
        }

        $this->info('Finding models with missing translations...');

        $key_name = $model_class::query()->getModel()->getKeyName();

        // One query for every locale: a model is missing when it lacks any of them, and which ones is read from
        // the translations loaded with each chunk, so the models are dispatched as they stream and never kept.
        $query = $locales_to_check === [] ? null : $model_class::query()
            ->whereHas('translations', function (Builder $q) use ($default_locale): void {
                $q->where('locale', $default_locale);
            })
            ->where(function (Builder $outer) use ($locales_to_check): void {
                foreach ($locales_to_check as $check_locale) {
                    $outer->orWhereDoesntHave('translations', function (Builder $q) use ($check_locale): void {
                        $q->where('locale', $check_locale);
                    });
                }
            });

        $count = $query?->count() ?? 0;

        if ($query === null || $count === 0) {
            $this->info('No models with missing translations found');

            return Command::SUCCESS;
        }

        $this->info("Found {$count} model(s) with missing translations");

        $bar = $this->output->createProgressBar($count);
        $bar->start();
        $dispatched = 0;

        foreach ($query->with('translations')->lazyById(100, $key_name) as $model) {
            $present = $model->translations->pluck('locale')->all();
            $locales = array_values(array_filter($locales_to_check, static fn (string $l): bool => ! in_array($l, $present, true)));
            $model->unsetRelation('translations');

            if ($locales === []) {
                continue;
            }

            if ($sync) {
                $job = new TranslateModelJob($model, $locales, false);

                try {
                    $job->handle(resolve(TranslationService::class));
                } catch (Throwable $exception) {
                    // Synchronous runs have no queue to retry: report, let indexing proceed, move on.
                    report($exception);
                    $job->failed($exception);
                    $this->newLine();
                    $this->warn("Translation failed for {$model->getKey()}: {$exception->getMessage()}");
                }
            } else {
                dispatch(new TranslateModelJob($model, $locales, false));
            }

            $dispatched++;
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info("Translation job(s) dispatched for {$dispatched} model(s)");

        return Command::SUCCESS;
    }
}
