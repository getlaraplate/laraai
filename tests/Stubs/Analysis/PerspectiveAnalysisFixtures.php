<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs\Analysis;

use Illuminate\Http\Request;
use Laraplate\AI\Ai\Agents\ChatAgent;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentCitationMapper;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentToolProvider;
use Laraplate\AI\Services\Assistance\Analysis\AnalysisPlanner;
use Laraplate\AI\Services\Assistance\Analysis\AnalysisWriter;
use Laraplate\AI\Services\Assistance\Analysis\PerspectiveAnalysisService;
use Laraplate\AI\Services\Assistance\Analysis\PerspectiveRetriever;
use Laraplate\AI\Services\Assistance\AssistanceGuardrailPipeline;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalProviderRegistry;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalService;
use Laraplate\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderInterface;
use Laraplate\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderRegistryInterface;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Laraplate\Core\Search\Contracts\IReranker;
use Laraplate\Core\Search\Services\SearchCostGuard;
use Laraplate\Core\Services\AclResolverService;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Testing\FakeAIProvider;

/**
 * The analysis service with its real collaborators over scripted seams: the sources are the given
 * providers behind the real retrieval service and the real source choice of the content tool, and the
 * planner and the writer answer through Neuron's fake provider.
 */
final class PerspectiveAnalysisFixtures
{
    public static function descriptor(): ApplicationContentSourceDescriptor
    {
        return new ApplicationContentSourceDescriptor('core.users', 'core', 'users', ['en'], ['lexical'], ['user_help']);
    }

    /**
     * @param  array<string, list<int>>  $hitsByQuery
     * @param  array<int, string>  $excerpts  the excerpt of a record key, when not the default one
     * @param  array<int, string>  $labels  the label of a record key, when not `Record <key>`
     */
    public static function provider(
        array $hitsByQuery = [],
        array $excerpts = [],
        array $labels = [],
        bool $failingPerspectives = false,
    ): ScriptedPerspectiveProvider {
        return new ScriptedPerspectiveProvider(self::descriptor(), $hitsByQuery, excerpts: $excerpts, labels: $labels, failingPerspectives: $failingPerspectives);
    }

    /**
     * A model answering with the given replies, in order; with none, it fails like a provider that is down.
     */
    public static function model(string ...$replies): FakeAIProvider
    {
        return new FakeAIProvider(...array_map(static fn (string $reply): AssistantMessage => new AssistantMessage($reply), array_values($replies)));
    }

    /**
     * @param  list<array{key: string, label?: string, queries: list<string>}>  $perspectives
     * @param  string  $question  the question rewritten to stand alone; blank keeps the question as asked
     */
    public static function planReply(array $perspectives, string $question = ''): string
    {
        return json_encode(['question' => $question, 'perspectives' => array_map(
            static fn (array $perspective): array => ['label' => $perspective['label'] ?? ucfirst($perspective['key']), ...$perspective],
            $perspectives,
        )], JSON_THROW_ON_ERROR);
    }

    /**
     * The writer's answer: each section and the comparison as sentences, each given as its text and the
     * evidence numbers it relies on.
     *
     * @param  array<string, list<array{0: string, 1?: list<int|string>}>>  $sections  perspective key => sentences
     * @param  list<array{0: string, 1?: list<int|string>}>  $comparison
     */
    public static function writerReply(array $sections, array $comparison): string
    {
        $entries = [];

        foreach ($sections as $key => $sentences) {
            $entries[] = ['key' => $key, 'sentences' => self::sentences($sentences)];
        }

        return json_encode(['sections' => $entries, 'comparison' => self::sentences($comparison)], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<array{0: string, 1?: list<int|string>}>  $sentences
     * @return list<array{text: string, sources: list<int|string>}>
     */
    public static function sentences(array $sentences): array
    {
        return array_map(
            static fn (array $sentence): array => ['text' => $sentence[0], 'sources' => $sentence[1] ?? []],
            $sentences,
        );
    }

    /**
     * @param  list<ApplicationContentRetrievalProviderInterface>  $providers
     */
    public static function service(
        Request $request,
        array $providers,
        FakeAIProvider $planner,
        FakeAIProvider $writer,
        ?IReranker $reranker = null,
        ?ApplicationContentRetrievalProviderRegistryInterface $registry = null,
    ): PerspectiveAnalysisService {
        $registry ??= new ApplicationContentRetrievalProviderRegistry;

        foreach ($providers as $provider) {
            $registry->register($provider);
        }

        $retrieval = new ApplicationContentRetrievalService($registry, new AuthorizationService(new AclResolverService));

        return new PerspectiveAnalysisService(
            app()->make(ApplicationContentToolProvider::class, ['providers' => $registry, 'retrieval' => $retrieval, 'request' => $request]),
            $registry,
            $retrieval,
            new SearchCostGuard,
            new AnalysisPlanner(static fn (string $system): ChatAgent => ChatAgent::make(systemPrompt: $system)->setAiProvider($planner)),
            new PerspectiveRetriever($retrieval, $reranker ?? new ScriptedReranker),
            new AnalysisWriter(static fn (string $system): ChatAgent => ChatAgent::make(systemPrompt: $system)->setAiProvider($writer)),
            app(AssistanceGuardrailPipeline::class),
            new ApplicationContentCitationMapper,
        );
    }
}
