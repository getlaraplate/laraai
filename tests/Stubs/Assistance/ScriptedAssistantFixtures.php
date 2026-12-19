<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs\Assistance;

use Closure;
use Illuminate\Http\Request;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentCitationMapper;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentDeadlineExecutor;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentPromptProjector;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentSourceRouter;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentToolProvider;
use Laraplate\AI\Services\Assistance\AssistanceGuardrailPipeline;
use Laraplate\AI\Services\Assistance\AssistantAccessContext;
use Laraplate\AI\Services\Assistance\AssistantAccessContextFactory;
use Laraplate\AI\Services\Assistance\AssistantPromptContext;
use Laraplate\AI\Services\Assistance\InAppAssistanceService;
use Laraplate\AI\Services\Assistance\Policies\AssistantPolicyCompiler;
use Laraplate\AI\Services\Assistance\Scope\AssistantScope;
use Laraplate\AI\Services\Assistance\Scope\AssistantScopeResolver;
use Laraplate\AI\Services\ChatService;
use Laraplate\AI\Services\DocumentationService;
use Laraplate\AI\Services\Tools\CompositeContextualToolProvider;
use Laraplate\AI\Services\Tools\ContextualToolProviderInterface;
use Laraplate\AI\Services\Tools\ToolRegistry;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalProviderRegistry;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalService;
use Laraplate\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderInterface;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentHit;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentResult;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use NeuronAI\RAG\Document;
use NeuronAI\Tools\Tool;
use PHPUnit\Framework\Assert;

/**
 * Reusable scaffolding for building a real InAppAssistanceService over fake
 * application-content providers and a scripted completion. Canonical copy of
 * the helpers that originally lived at the top of
 * InAppApplicationContentAssistanceTest.php (extracted so ScriptedAssistantRunner
 * can share the exact same construction without duplicating it).
 */
final class ScriptedAssistantFixtures
{
    public static function inAppContentDescriptor(
        string $source = 'cms.contents',
        string $module = 'cms',
        string $entity = 'contents',
        array $intents = ['cms', 'contents', 'content'],
    ): ApplicationContentSourceDescriptor {
        return new ApplicationContentSourceDescriptor(
            $source,
            $module,
            $entity,
            ['en', 'it'],
            ['lexical'],
            $intents,
        );
    }

    public static function inAppContentResult(
        string $excerpt = 'Use the visible publishing controls.',
        string $source = 'cms.contents',
        string $label = 'Publishing guide',
        string $reference = '/app/cms/contents/5',
    ): ApplicationContentResult {
        return new ApplicationContentResult($source, [
            new ApplicationContentHit(
                id: $source . ':5',
                source: $source,
                module: 'cms',
                entity: 'contents',
                recordKey: 5,
                excerpt: $excerpt,
                label: $label,
                canonicalReference: $reference,
                locale: 'en',
                strategy: 'lexical',
                score: 0.9,
                revision: 'rev-1',
                truncated: false,
            ),
        ], 'lexical', false);
    }

    /**
     * @param  list<ApplicationContentRetrievalProviderInterface>  $providers
     * @param  Closure(string, string, AssistantPromptContext, list<Tool>): string  $completion
     * @param  (Closure(string, AssistantAccessContext, ?AssistantScope): list<Document>)|null  $documentationRetrieval
     */
    public static function inAppContentService(
        Request $request,
        array $providers,
        Closure $completion,
        ?ContextualToolProviderInterface $graphTools = null,
        ?Closure $documentationRetrieval = null,
    ): InAppAssistanceService {
        $registry = new ApplicationContentRetrievalProviderRegistry;

        foreach ($providers as $provider) {
            $registry->register($provider);
        }

        $citations = new ApplicationContentCitationMapper;
        $content_tools = new ApplicationContentToolProvider(
            $registry,
            new ApplicationContentRetrievalService($registry, app(AuthorizationService::class)),
            app(AuthorizationService::class),
            new ApplicationContentSourceRouter,
            new ApplicationContentPromptProjector,
            new ApplicationContentDeadlineExecutor,
            $citations,
            AssistanceGuardrailPipeline::defaults(),
            $request,
        );

        $graphTools ??= new StaticToolsProvider;

        return new InAppAssistanceService(
            app(AssistantAccessContextFactory::class),
            app(AssistantPolicyCompiler::class),
            AssistanceGuardrailPipeline::defaults(),
            app(DocumentationService::class),
            new CompositeContextualToolProvider([$graphTools, $content_tools]),
            new ToolRegistry,
            app(ChatService::class),
            $request,
            new AssistantScopeResolver,
            $documentationRetrieval ?? static fn (): array => [],
            $completion,
            $citations,
        );
    }

    /**
     * The in-app service with the real collaborators and no tool, for a test that drives `respond()`
     * through what the model says and what is retrieved. `$retrieve` defaults to no document and
     * `$complete` to the real completion through `$chat`.
     *
     * @param  (Closure(string, AssistantAccessContext, ?AssistantScope): list<Document>)|null  $retrieve
     * @param  (Closure(string, string, AssistantPromptContext, list<Tool>): string)|null  $complete
     */
    public static function inAppService(
        Request $request,
        ?Closure $complete = null,
        ?Closure $retrieve = null,
        ?AssistantPolicyCompiler $compiler = null,
        ?ChatService $chat = null,
        ?ContextualToolProviderInterface $tools = null,
    ): InAppAssistanceService {
        return new InAppAssistanceService(
            app(AssistantAccessContextFactory::class),
            $compiler ?? app(AssistantPolicyCompiler::class),
            AssistanceGuardrailPipeline::defaults(),
            app(DocumentationService::class),
            $tools ?? new StaticToolsProvider,
            new ToolRegistry,
            $chat ?? app(ChatService::class),
            $request,
            new AssistantScopeResolver,
            $retrieve ?? static fn (): array => [],
            $complete,
        );
    }

    /**
     * @param  list<Tool>  $tools
     */
    public static function executeInAppContentTool(
        array $tools,
        string $query = 'publishing content',
        string $source = 'cms.contents',
    ): void {
        $tool = collect($tools)->first(
            static fn (Tool $candidate): bool => $candidate->getName() === 'application_content_search',
        );

        Assert::assertInstanceOf(Tool::class, $tool);

        $tool->setInputs([
            'source' => $source,
            'query' => $query,
            'locale' => 'en',
            'limit' => 5,
        ]);
        $tool->execute();
    }
}
