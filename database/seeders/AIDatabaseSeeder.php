<?php

declare(strict_types=1);

namespace Laraplate\AI\Database\Seeders;

use Laraplate\AI\Ai\Embeddings\EmbeddingModelRegistry;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchState;
use Laraplate\AI\Ai\Rag\FaqVectorStoreConfig;
use Laraplate\AI\Enums\AiModelFeature;
use Laraplate\AI\Services\ModerationEntitySettings;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Overrides\Seeder;
use Laraplate\Core\Seeding\SeedReconciler;

class AIDatabaseSeeder extends Seeder
{
    /**
     * @param  ?string  $servingModel  the model that serves search, when already stored (see {@see self::storedServingModel()})
     * @return list<array{name: string, value: mixed, encrypted: bool, choices: ?array<int, mixed>, type: SettingTypeEnum, group_name: string, description: string, managed?: bool}>
     */
    public static function runtimeSettingDefinitions(?string $servingModel = null): array
    {
        return [
            self::setting('features.embeddings.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Enable embeddings generation'),
            ...self::embeddingModelSettings($servingModel),
            self::setting('features.translation.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Enable automatic translation'),
            self::setting('features.media_analysis.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Enable media LLM analysis (caption, OCR, transcription)'),
            self::setting('features.media_analysis.near_duplicate_distance', 0, SettingTypeEnum::Integer, 'ai', 'Reuse the analysis of an earlier image when the new one looks like it, up to this many of the 64 bits of their fingerprints apart (0 = off, 4 = the same picture resized, 10 = similar pictures); never one made with another media model', [0, 2, 4, 6, 8, 10]),
            self::setting('features.chat.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Enable the in-app assistant (conversations, messages, agent and the decisions on what it proposes)'),
            self::setting('features.chat.summary.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Enable chat summarization'),
            self::setting('features.chat.history.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Let the assistant read the recent turns of a conversation before answering (only the questions and answers the user saw). Read docs/rag/ASSISTANT_HISTORY_SECURITY_REVIEW.md first'),
            self::setting('features.chat.history.turns', 6, SettingTypeEnum::Integer, 'ai', 'Earlier turns of a conversation the assistant reads before answering, when that is on'),
            self::setting('features.faq.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Enable FAQ/RAG answers: the assistant reads the user documentation to answer how the application works'),
            self::setting('features.faq.max_documents', 5, SettingTypeEnum::Integer, 'ai', 'Maximum FAQ documents to retrieve'),
            self::setting('features.faq.min_similarity', 0.7, SettingTypeEnum::Float, 'ai', 'Minimum FAQ similarity score'),
            self::setting('features.faq.format_citations', true, SettingTypeEnum::Boolean, 'ai', 'Append citations to FAQ answers'),
            self::setting('features.faq.splitter.driver', 'markdown_aware', SettingTypeEnum::String, 'ai', 'FAQ document splitter driver', ['markdown_aware', 'sentence', 'delimiter']),
            self::setting('features.faq.splitter.max_words', 250, SettingTypeEnum::Integer, 'ai', 'Maximum words per FAQ chunk'),
            self::setting('features.faq.splitter.overlap_words', 0, SettingTypeEnum::Integer, 'ai', 'FAQ chunk overlap words'),
            self::setting('features.faq.splitter.prepend_heading_breadcrumb', true, SettingTypeEnum::Boolean, 'ai', 'Prepend heading breadcrumb to FAQ chunks'),
            self::setting('features.contextual_suggestions.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Enable contextual suggestions'),
            self::setting('features.contextual_suggestions.cooldown_minutes', 5, SettingTypeEnum::Integer, 'ai', 'Contextual suggestions cooldown minutes'),
            self::setting('features.contextual_suggestions.cache_ttl', 3600, SettingTypeEnum::Integer, 'ai', 'Contextual suggestions cache TTL seconds'),
            self::setting('features.moderation.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Enable AI moderation'),
            self::setting('features.moderation.approval_mode', 'threshold', SettingTypeEnum::String, 'ai', 'AI moderation approval mode', ['threshold', 'dual']),
            self::setting('features.moderation.votes', true, SettingTypeEnum::Boolean, 'ai', 'Allow AI votes in approval workflow'),
            self::setting('features.moderation.threshold.approve', 0.85, SettingTypeEnum::Float, 'ai', 'AI moderation approval confidence threshold'),
            self::setting('features.moderation.threshold.reject', 0.85, SettingTypeEnum::Float, 'ai', 'AI moderation rejection confidence threshold'),
            self::setting('features.moderation.queue', 'default', SettingTypeEnum::String, 'ai', 'Queue of the AI moderation jobs (read when a job is dispatched)'),
            self::setting('features.text_generation.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Enable one-shot text generation for other modules (e.g. SAO ownership suggestions)'),
            self::setting('features.text_generation.max_output_chars', 500, SettingTypeEnum::Integer, 'ai', 'Maximum characters of a generated text (longer text is cut on a word boundary)'),
            self::setting('features.text_generation.cache_ttl_seconds', 0, SettingTypeEnum::Integer, 'ai', 'Text generation cache TTL seconds (0 = no cache)'),
            self::setting('features.text_generation.rate_limit.max', 60, SettingTypeEnum::Integer, 'ai', 'Text generation requests per purpose within the window (0 = unlimited)'),
            self::setting('features.text_generation.rate_limit.per_seconds', 60, SettingTypeEnum::Integer, 'ai', 'Text generation rate limit window seconds'),
            self::setting('features.faq.vector_store', FaqVectorStoreConfig::DEFAULT_DRIVER, SettingTypeEnum::String, 'ai', 'Vector store of the documentation (RAG) indexes; rebuild them after a change (ai:index-rag-docs --full)', ['elasticsearch', 'filesystem']),
            self::setting('features.faq.policy_classification_version', 'in-app-docs-v1', SettingTypeEnum::String, 'ai', 'Policy classification version the user documentation must carry to be answered from'),
            self::setting('features.faq.query_logging.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Log answered in-app documentation questions for analytics (create the index first: ai:create-rag-query-index)'),
            self::setting('features.faq.query_logging.query_text_mode', 'raw', SettingTypeEnum::String, 'ai', 'Whether the question is logged as typed (raw) or not at all (off)', ['raw', 'off']),
            self::setting('features.faq.query_logging.retention_days', 30, SettingTypeEnum::Integer, 'ai', 'Days a logged documentation question is kept before it is deleted'),
            self::setting('features.search_orchestration.enabled', true, SettingTypeEnum::Boolean, 'ai', 'Let deep and balanced searches use the AI overlay (when off they are served as fast)'),
            self::setting('features.search_orchestration.timeout', 10.0, SettingTypeEnum::Float, 'ai', 'Seconds one LLM call of a deep search may take before the search falls back to rules (0 = no limit, negative values read as 0)'),
            self::setting('features.analysis.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Let the in-app assistant analyse a question by perspectives when the request asks for the analysis mode'),
            self::setting('features.analysis.queries_per_perspective', 3, SettingTypeEnum::Integer, 'ai', 'Most search queries the analysis writes for one perspective'),
            self::setting('features.analysis.proposed_max', 4, SettingTypeEnum::Integer, 'ai', 'Most perspectives the analysis proposes when the content type configures none'),
            self::setting('features.analysis.results_per_perspective', 8, SettingTypeEnum::Integer, 'ai', 'Most contents the analysis keeps for one perspective'),
            self::setting('features.analysis.min_per_perspective', 3, SettingTypeEnum::Integer, 'ai', 'Contents below which a perspective gets one more search round with queries from the entities already found'),
            self::setting('features.analysis.perspective_anchor', 0.5, SettingTypeEnum::Float, 'ai', 'Minimum rerank score of a content against the perspective query that found it'),
            self::setting('features.analysis.request_floor', 0.2, SettingTypeEnum::Float, 'ai', 'Minimum rerank score of a content against the original request'),
            self::setting('features.analysis.timeout', 20.0, SettingTypeEnum::Float, 'ai', 'Seconds each model call of an analysis, the planner and the writer, may take before the question is answered normally (0 = no limit)'),
            self::setting('features.rag.judge.enabled', false, SettingTypeEnum::Boolean, 'ai', 'Let a model judge which retrieved documentation answers the question before the assistant answers. A model smaller than a mid-size instruction-tuned one usually judges worse: compare on and off with test:ai:evaluate-documentation first'),
            self::setting('features.rag.judge.max_rounds', 3, SettingTypeEnum::Integer, 'ai', 'Rounds of the relevance judge: each round after the first searches again with the query the judge proposes'),
            self::setting('features.rag.judge.min_sources', 3, SettingTypeEnum::Integer, 'ai', 'Relevant documents after which the relevance judge stops searching again'),
            self::setting('features.rag.judge.excerpt_chars', 600, SettingTypeEnum::Integer, 'ai', 'Characters of each document the relevance judge reads'),
        ];
    }

    /**
     * One setting per AI feature holding its `provider:model`. The initial value is the
     * feature's default choice, from code: it does not read config, so seeding never depends on
     * what the overlay holds. The refresh command owns the choices from its first run on.
     *
     * @return list<array<string, mixed>>
     */
    public static function modelSettingDefinitions(): array
    {
        return array_map(
            static function (AiModelFeature $feature): array {
                $initial = $feature->defaultChoice();

                return [
                    ...self::setting($feature->settingName(), $initial, SettingTypeEnum::String, 'ai', $feature->settingDescription(), [$initial]),
                    'action_command' => 'ai:models:refresh --setting={name}',
                    // Queued: a refresh calls up to five providers in turn, plus one Ollama
                    // request per installed model, which can outlast a web request.
                    'action_queued' => true,
                ];
            },
            AiModelFeature::cases(),
        );
    }

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $reconciler = app(SeedReconciler::class);
        $this->logOperation(Setting::class);

        $runtime = $reconciler->reconcile(
            self::internalSettingsDefinition('AI', [
                ...self::runtimeSettingDefinitions(self::storedServingModel()),
                ...app(ModerationEntitySettings::class)->definitions(),
            ]),
        );
        $models = $reconciler->reconcile(
            self::commandManagedChoicesSettingsDefinition('AI', self::modelSettingDefinitions()),
        );

        $this->logOutcome(
            count($runtime->created) + count($models->created),
            count($runtime->realigned) + count($runtime->restored) + count($models->realigned) + count($models->restored),
            $runtime->unchanged + $models->unchanged,
        );
    }

    /**
     * The embedding model choice, the model that serves search and the switch progress. The serving
     * model is managed (the embedding model switch writes it when it finishes) and defaults to the
     * value already stored, else the registry's active key: the first configured profile. The choice
     * defaults to the serving model, so a fresh installation starts with the dropdown on the model
     * that serves search. The choices are the configured profiles, and the serving model is always
     * among them.
     *
     * @return list<array{name: string, value: mixed, encrypted: bool, choices: ?array<int, mixed>, type: SettingTypeEnum, group_name: string, description: string, managed?: bool}>
     */
    private static function embeddingModelSettings(?string $servingModel): array
    {
        $registry = app(EmbeddingModelRegistry::class);
        $default = $servingModel !== null && $servingModel !== '' ? $servingModel : $registry->activeKey();
        $choices = $registry->configuredKeys();

        if ($default !== '' && ! in_array($default, $choices, true)) {
            $choices[] = $default;
        }

        return [
            [...self::setting('features.embeddings.serving_model', $default, SettingTypeEnum::String, 'ai', 'Embedding model that serves search, as provider:model (set by the embedding model switch)'), 'managed' => true],
            self::setting('features.embeddings.model', $default, SettingTypeEnum::String, 'ai', 'Embedding model, as provider:model (changing it starts a model switch)', $choices),
            [...self::setting('features.embeddings.switch', EmbeddingSwitchState::idle()->toJson(), SettingTypeEnum::String, 'ai', 'Embedding model switch progress, as JSON (set by the embedding model switch)'), 'managed' => true],
        ];
    }

    /**
     * The stored `features.embeddings.serving_model`, so a re-seed keeps the model that serves search.
     * It is read from the table because the seed reconciler upserts without model events, so the
     * runtime config does not hold the value yet.
     */
    private static function storedServingModel(): ?string
    {
        $stored = Setting::query()->withoutGlobalScopes()->where('name', 'features.embeddings.serving_model')->first()?->value;

        return is_string($stored) && $stored !== '' ? $stored : null;
    }

    /**
     * @return array{name: string, value: mixed, encrypted: bool, choices: ?array<int, mixed>, type: SettingTypeEnum, group_name: string, description: string}
     */
    private static function setting(string $name, mixed $value, SettingTypeEnum $type, string $group, string $description, ?array $choices = null): array
    {
        return [
            'name' => $name,
            'value' => $value,
            'encrypted' => false,
            'choices' => $choices,
            'type' => $type,
            'group_name' => $group,
            'description' => $description,
        ];
    }
}
