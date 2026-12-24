<?php

declare(strict_types=1);

namespace Laraplate\AI\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Laraplate\AI\Listeners\HandleAiTextGenerationListener;
use Laraplate\AI\Listeners\HandleBulkModelIndexingListener;
use Laraplate\AI\Listeners\HandleMediaAnalysisListener;
use Laraplate\AI\Listeners\HandleModelIndexingListener;
use Laraplate\AI\Listeners\HandleModelTranslationListener;
use Laraplate\AI\Listeners\HandleModificationApprovedTranslationListener;
use Laraplate\AI\Listeners\HandleModificationModerationListener;
use Laraplate\AI\Listeners\HandleTranslationReembeddingListener;
use Laraplate\Core\Events\AiTextGenerationRequested;
use Laraplate\Core\Events\ModelRequiresIndexing;
use Laraplate\Core\Events\ModelsRequireIndexing;
use Laraplate\Core\Events\ModificationApproved;
use Laraplate\Core\Events\ModificationRequiresModeration;
use Laraplate\Core\Events\TranslatedModelSaved;
use Laraplate\Core\Events\TranslationRequiresReembedding;
use Override;

final class EventServiceProvider extends ServiceProvider
{
    /**
     * The event handler mappings for the application.
     * AI listeners are registered FIRST to handle events before Core fallback listeners.
     *
     * @var array<string, array<int, string>>
     */
    #[Override]
    protected $listen = [
        ModelRequiresIndexing::class => [
            // Media analysis runs first so it owns a claimed media's pipeline
            // (analysis before embeddings); the embeddings listener skips Media.
            HandleMediaAnalysisListener::class,
            HandleModelIndexingListener::class,
        ],
        ModelsRequireIndexing::class => [
            HandleBulkModelIndexingListener::class,
        ],
        TranslatedModelSaved::class => [
            HandleModelTranslationListener::class,
        ],
        TranslationRequiresReembedding::class => [
            HandleTranslationReembeddingListener::class,
        ],
        ModificationRequiresModeration::class => [
            HandleModificationModerationListener::class,
        ],
        ModificationApproved::class => [
            HandleModificationApprovedTranslationListener::class,
        ],
        AiTextGenerationRequested::class => [
            HandleAiTextGenerationListener::class,
        ],
    ];

    #[Override]
    protected static $shouldDiscoverEvents = true;
}
