<?php

declare(strict_types=1);

namespace Laraplate\AI\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laraplate\AI\Ai\Embeddings\ActiveEmbeddingProfileProvider;
use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingModelSettingConfirmation;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchMaintenanceGuard;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchStore;
use Laraplate\AI\Ai\MediaAnalysis\Contracts\MediaTranscriber;
use Laraplate\AI\Ai\MediaAnalysis\Contracts\MediaVisionAnalyzer;
use Laraplate\AI\Ai\MediaAnalysis\MediaAnalysisGate;
use Laraplate\AI\Ai\MediaAnalysis\MediaAnalysisModelRegistry;
use Laraplate\AI\Ai\MediaAnalysis\Transcription\OpenAiTranscriber;
use Laraplate\AI\Ai\MediaAnalysis\Vision\NeuronVisionAnalyzer;
use Laraplate\AI\Ai\Providers\ModelEgressSettingConfirmation;
use Laraplate\AI\Ai\Rag\RagIndexRebuilder;
use Laraplate\AI\Console\PruneRagQueryAnalyticsCommand;
use Laraplate\AI\Console\RefreshAiModelsCommand;
use Laraplate\AI\Console\RepairMissingEmbeddingsCommand;
use Laraplate\AI\Contracts\IChatService;
use Laraplate\AI\Contracts\IEmbeddableModels;
use Laraplate\AI\Contracts\IEmbeddingService;
use Laraplate\AI\Contracts\IRagIndexRebuilder;
use Laraplate\AI\Contracts\ITranslatableModelClassNames;
use Laraplate\AI\Filament\MediaAnalysisSchemaContributor;
use Laraplate\AI\Models\AssistantTurn;
use Laraplate\AI\Models\ContextualSuggestion;
use Laraplate\AI\Models\Conversation;
use Laraplate\AI\Observers\MediaAnalysisRefcountObserver;
use Laraplate\AI\Observers\PurgeAssistantDataOfDeletedUserObserver;
use Laraplate\AI\Observers\PurgeDeletedConversationObserver;
use Laraplate\AI\Search\AiSearchStrategyResolver;
use Laraplate\AI\Search\MediaAnalysisSearchContributor;
use Laraplate\AI\Search\RerankerVariantAnchorScorer;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentCitationMapper;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentToolProvider;
use Laraplate\AI\Services\ApplicationContent\Evaluation\ApplicationContentEvaluationService;
use Laraplate\AI\Services\ApplicationContent\Evaluation\ApplicationContentRetrievalStrategyEvaluationService;
use Laraplate\AI\Services\ApplicationContent\Evaluation\Contracts\PerStrategyEngineRetrieverInterface;
use Laraplate\AI\Services\ApplicationContent\Evaluation\PerStrategyEngineRetriever;
use Laraplate\AI\Services\Assistance\Analysis\PerspectiveRetriever;
use Laraplate\AI\Services\Assistance\AssistanceGuardrailPipeline;
use Laraplate\AI\Services\Assistance\Contracts\AssistantTenantResolverInterface;
use Laraplate\AI\Services\Assistance\Contracts\InAppAssistanceServiceInterface;
use Laraplate\AI\Services\Assistance\ExportReferenceCollector;
use Laraplate\AI\Services\Assistance\GlobalAssistantTenantResolver;
use Laraplate\AI\Services\Assistance\InAppAssistanceService;
use Laraplate\AI\Services\Assistance\Policies\AssistantPolicyCatalog;
use Laraplate\AI\Services\Assistance\Policies\AssistantPolicyCompiler;
use Laraplate\AI\Services\Assistance\Writes\AssistantWriteBudget;
use Laraplate\AI\Services\Assistance\Writes\WriteProposalService;
use Laraplate\AI\Services\ChatService;
use Laraplate\AI\Services\CrossEncoderService;
use Laraplate\AI\Services\DiscoveryTranslatableModelClassNames;
use Laraplate\AI\Services\Documentation\Chunking\SplitterFactory;
use Laraplate\AI\Services\Documentation\Evaluation\DocumentationEvaluationService;
use Laraplate\AI\Services\EmbeddableModels;
use Laraplate\AI\Services\EmbeddingService;
use Laraplate\AI\Services\EmbeddingVectorSearchAvailability;
use Laraplate\AI\Services\SearchEmbedder;
use Laraplate\AI\Services\Tools\CompositeContextualToolProvider;
use Laraplate\AI\Services\Tools\ContextualToolProviderInterface;
use Laraplate\AI\Services\Tools\CrudToolProvider;
use Laraplate\AI\Services\Tools\GraphToolProvider;
use Laraplate\Core\Filament\ResourceSchemaContributorRegistry;
use Laraplate\Core\Models\Media;
use Laraplate\Core\Models\User;
use Laraplate\Core\Overrides\ModuleServiceProvider;
use Laraplate\Core\Search\Contracts\IReranker;
use Laraplate\Core\Search\Contracts\ISearchMaintenanceGuard;
use Laraplate\Core\Search\Contracts\ISearchStrategyResolver;
use Laraplate\Core\Search\Contracts\ITextEmbedder;
use Laraplate\Core\Search\Contracts\IVariantAnchorScorer;
use Laraplate\Core\Search\Contracts\IVectorProfileProvider;
use Laraplate\Core\Search\Contracts\IVectorSearchAvailability;
use Laraplate\Core\Search\SearchableContributorRegistry;
use Laraplate\Core\Search\Services\VectorSearchAvailability;
use Laraplate\Core\Services\SettingChangeConfirmations;
use NeuronAI\RAG\Splitter\SplitterInterface;
use Override;

class AIServiceProvider extends ModuleServiceProvider
{
    #[Override]
    protected string $name = 'AI';

    #[Override]
    protected string $nameLower = 'ai';

    #[Override]
    public function register(): void
    {
        parent::register();

        $this->app->singleton(IChatService::class, ChatService::class);
        $this->app->singleton(IEmbeddingService::class, EmbeddingService::class);
        $this->app->singleton(IEmbeddableModels::class, EmbeddableModels::class);
        $this->app->bind(IRagIndexRebuilder::class, RagIndexRebuilder::class);
        $this->app->singleton(EmbeddingModelRegistry::class);
        $this->app->singleton(IVectorProfileProvider::class, ActiveEmbeddingProfileProvider::class);
        $this->app->singleton(
            ISearchMaintenanceGuard::class,
            static fn (Application $app): ISearchMaintenanceGuard => new EmbeddingSwitchMaintenanceGuard($app->make(EmbeddingSwitchStore::class)),
        );
        $this->app->singleton(
            IVectorSearchAvailability::class,
            static fn (Application $app): IVectorSearchAvailability => new EmbeddingVectorSearchAvailability(
                $app->make(VectorSearchAvailability::class),
                $app->make(EmbeddingModelRegistry::class),
                $app->make(EmbeddingSwitchStore::class),
            ),
        );

        // Media analysis (M6, M21): the model registry plus the swappable analyzer
        // contracts. Vision is neuron-ai-backed; transcription posts to the OpenAI-style
        // server of `ai.servers.transcription` (a no-op when its URL is unset).
        $this->app->singleton(MediaAnalysisModelRegistry::class);
        $this->app->bind(MediaVisionAnalyzer::class, NeuronVisionAnalyzer::class);
        $this->app->bind(MediaTranscriber::class, OpenAiTranscriber::class);
        $this->app->singleton(ITranslatableModelClassNames::class, DiscoveryTranslatableModelClassNames::class);
        $this->app->bind(GraphToolProvider::class);
        $this->app->bind(CrudToolProvider::class);
        $this->app->scoped(ApplicationContentCitationMapper::class);
        $this->app->scoped(AssistantWriteBudget::class);
        $this->app->scoped(ExportReferenceCollector::class);
        $this->app->scoped(WriteProposalService::class);
        $this->app->bind(ApplicationContentToolProvider::class);
        $this->app->singleton(ApplicationContentEvaluationService::class);
        $this->app->singleton(ApplicationContentRetrievalStrategyEvaluationService::class);
        $this->app->bind(PerStrategyEngineRetrieverInterface::class, PerStrategyEngineRetriever::class);
        $this->app->singleton(DocumentationEvaluationService::class);
        $this->app->bind(
            ContextualToolProviderInterface::class,
            static fn (Application $app): ContextualToolProviderInterface => new CompositeContextualToolProvider([
                $app->make(GraphToolProvider::class),
                $app->make(CrudToolProvider::class),
                $app->make(ApplicationContentToolProvider::class),
            ]),
        );
        $this->app->singleton(AssistantTenantResolverInterface::class, GlobalAssistantTenantResolver::class);
        $this->app->bind(InAppAssistanceServiceInterface::class, InAppAssistanceService::class);
        $this->app->singleton(
            AssistanceGuardrailPipeline::class,
            static fn (): AssistanceGuardrailPipeline => AssistanceGuardrailPipeline::defaults(),
        );
        $this->app->singleton(
            AssistantPolicyCatalog::class,
            static fn (): AssistantPolicyCatalog => AssistantPolicyCatalog::defaults(),
        );
        $this->app->singleton(
            AssistantPolicyCompiler::class,
            static fn (Application $app): AssistantPolicyCompiler => new AssistantPolicyCompiler(
                $app->make(AssistantPolicyCatalog::class),
            ),
        );

        $this->app->bind(SplitterInterface::class, static fn (): SplitterInterface => SplitterFactory::make());
    }

    #[Override]
    public function boot(): void
    {
        parent::boot();

        $this->registerSearchBindings();
        $this->registerRateLimiters();

        // Contribute AI media analysis to the media search document/vector through
        // Core's contributor seam (M4a). No-op until analysis rows exist, so Core
        // stays AI-agnostic and this is safe to register unconditionally.
        $this->app->make(SearchableContributorRegistry::class)
            ->register(new MediaAnalysisSearchContributor());

        // Contribute the AI analysis panel + re-analyze action to the media Filament
        // view through Core's resource-schema seam (M22). Gated by the master switch
        // inside the contributor, so Core stays AI-agnostic.
        $this->app->make(ResourceSchemaContributorRegistry::class)
            ->register(new MediaAnalysisSchemaContributor($this->app->make(MediaAnalysisGate::class)));

        Media::observe(MediaAnalysisRefcountObserver::class);

        // What the assistant keeps about a user (suggestions, conversations) goes with the user, and
        // what a conversation holds goes with the conversation: both are soft deleted by default,
        // which no foreign key sees.
        User::observe(PurgeAssistantDataOfDeletedUserObserver::class);
        Conversation::observe(PurgeDeletedConversationObserver::class);

        // Changing the embedding model from the settings page asks for a confirmation that shows
        // what the switch costs, starts it on confirm and locks the field while one runs. Choosing a
        // feature model whose provider is an external service asks to confirm that its text leaves
        // the installation.
        $confirmations = $this->app->make(SettingChangeConfirmations::class);
        $confirmations->register($this->app->make(EmbeddingModelSettingConfirmation::class));
        $confirmations->register($this->app->make(ModelEgressSettingConfirmation::class));
    }

    #[Override]
    protected function registerCommandSchedules(): void
    {
        $this->app->booted(function (): void {
            $this->app->make(Schedule::class)
                ->command(RefreshAiModelsCommand::class)
                ->dailyAt('03:00')
                ->onOneServer();

            // Heals the records an embedding outage degraded to keyword-only: a job that spent its
            // exception budget indexes the record without a vector and nothing else brings it back.
            // The command probes the service first, so an outage costs nothing, and skips while
            // jobs are queued, so a long backfill is not dispatched twice.
            $this->app->make(Schedule::class)
                ->command(RepairMissingEmbeddingsCommand::class, ['--all', '--if-idle'])
                ->hourly()
                ->withoutOverlapping()
                ->onOneServer();

            // Retention of the contextual suggestions: older rows are stale data about what a user
            // was doing. The limit is ContextualSuggestion::RETENTION_DAYS, in code. The assistant turns go
            // with their Neuron records after AssistantTurn::RETENTION_DAYS.
            $this->app->make(Schedule::class)
                ->command('model:prune', ['--model' => [ContextualSuggestion::class, AssistantTurn::class]])
                ->daily()
                ->onOneServer();

            // Retention of the documentation query log: documents past the window of the setting
            // features.faq.query_logging.retention_days (docs/rag/query-analytics-privacy-review.md).
            $this->app->make(Schedule::class)
                ->command(PruneRagQueryAnalyticsCommand::class)
                ->daily()
                ->onOneServer();
        });
    }

    /**
     * A rate setting, which a stored setting may hold as a numeric string.
     */
    private static function perMinute(mixed $value, int $default): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * The documentation search and read routes, per signed-in user: a search costs an embedding. The route
     * requires a session, so a call without a user is counted per client address. The ceiling is
     * read when a request arrives.
     */
    private function registerRateLimiters(): void
    {
        // The assistant turns and suggestions call the model: per signed-in user, client address otherwise.
        RateLimiter::for('assistant', static function (Request $request): Limit {
            $user = $request->user();
            $limit = Limit::perMinute(self::perMinute(config('ai.assistant.rate_per_minute', 20), 20));

            return $user === null ? $limit->by($request->ip()) : $limit->by($user->getAuthIdentifier());
        });

        RateLimiter::for('documentation-search', static function (Request $request): Limit {
            $user = $request->user();
            $limit = Limit::perMinute(self::perMinute(config('ai.features.faq.search.rate_per_minute', 60), 60));

            return $user === null ? $limit->by($request->ip()) : $limit->by($user->getAuthIdentifier());
        });

        // Reading costs an index query and no embedding, and a person turns pages: its own, higher ceiling.
        RateLimiter::for('documentation-read', static function (Request $request): Limit {
            $user = $request->user();
            $limit = Limit::perMinute(self::perMinute(config('ai.features.faq.read.rate_per_minute', 120), 120));

            return $user === null ? $limit->by($request->ip()) : $limit->by($user->getAuthIdentifier());
        });
    }

    /**
     * Override Core search contract bindings with AI-powered implementations.
     */
    private function registerSearchBindings(): void
    {
        // One contract overlaid, per request: Core's own components stay bound to its search contracts,
        // so a search that asks for `fast` never pays for a model. The embedder stays bound for the
        // commands that embed outside a search.
        $this->app->singleton(ISearchStrategyResolver::class, AiSearchStrategyResolver::class);
        $this->app->singleton(ITextEmbedder::class, SearchEmbedder::class);

        // The anchor of the query variants of a `deep` search: the cross-encoder, bound to this class only,
        // so `IReranker` stays Core's heuristic one everywhere else.
        $this->app->when(RerankerVariantAnchorScorer::class)->needs(IReranker::class)->give(CrossEncoderService::class);
        $this->app->singleton(IVariantAnchorScorer::class, RerankerVariantAnchorScorer::class);
        $this->app->when(PerspectiveRetriever::class)->needs(IReranker::class)->give(CrossEncoderService::class);
    }
}
