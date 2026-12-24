<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Laraplate\AI\Ai\Agents\DocumentationAgent;
use Laraplate\AI\Ai\Rag\DocumentationIndexProfile;
use Laraplate\AI\Ai\Rag\FaqVectorStoreConfig;
use Laraplate\AI\Ai\Rag\Retrieval\DeveloperDocumentationRetrieval;
use Laraplate\AI\Exceptions\UnknownDocumentAudienceException;
use Laraplate\AI\Services\Documentation\Chunking\MarkdownAwareSplitter;
use Laraplate\AI\Services\DocumentationService;
use Laraplate\AI\Tests\Stubs\Documentation\CountingSplitter;
use Laraplate\AI\Tests\Stubs\Documentation\EmptySplitter;
use Laraplate\AI\Tests\Stubs\Documentation\ManyChunksSplitter;
use Laraplate\AI\Tests\Stubs\Documentation\StubDocumentationEmbeddingService;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\RAG\Document;
use NeuronAI\RAG\Splitter\SentenceTextSplitter;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\FakeEmbeddingsProvider;
use NeuronAI\Testing\FakeVectorStore;

beforeEach(function (): void {
    // The answer of a model is what most of this file asserts; the help without one is tested apart.
    config()->set('ai.features.faq.model', 'ollama:llama3.2:3b');
});

it('never splits one source across two reindexBySource batches', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-docs-batches-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/large.md', "# Large\n\nBody.");
    file_put_contents($tmp_dir . '/small.md', "# Small\n\nBody.");

    config()->set('ai.features.faq.vector_store', 'memory');

    $chunk_splitter = new ManyChunksSplitter;

    /** @var list<array<string, int>> $calls */
    $calls = [];
    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldReceive('reindexBySource')
        ->atLeast()
        ->once()
        ->andReturnUsing(function (array $documents) use (&$calls): void {
            $per_source = [];

            foreach ($documents as $document) {
                $key = $document->getSourceType() . ':' . $document->getSourceName();
                $per_source[$key] = ($per_source[$key] ?? 0) + 1;
            }

            $calls[] = $per_source;
        });

    $service = new DocumentationService(fn (): DocumentationAgent => $agent_mock, $chunk_splitter);

    try {
        expect($service->indexDocuments($tmp_dir))->toBe(153);

        $sources_seen = [];

        foreach ($calls as $per_source) {
            foreach ($per_source as $key => $count) {
                expect($sources_seen)->not->toHaveKey($key);
                $sources_seen[$key] = $count;
            }
        }

        expect($sources_seen)->toHaveCount(2)
            ->and(array_sum($sources_seen))->toBe(153)
            ->and(max($sources_seen))->toBe(150);
    } finally {
        unlink($tmp_dir . '/large.md');
        unlink($tmp_dir . '/small.md');
        rmdir($tmp_dir);
    }
});

it('indexDocuments returns 0 for invalid path', function (): void {
    $service = new DocumentationService;

    expect($service->indexDocuments('/nonexistent/path/xyz'))->toBe(0);
});

it('indexDocuments returns 0 for empty directory', function (): void {
    $emptyDir = sys_get_temp_dir() . '/ai-docs-empty-' . uniqid();
    mkdir($emptyDir, 0755, true);

    $service = new DocumentationService;

    try {
        expect($service->indexDocuments($emptyDir))->toBe(0);
    } finally {
        rmdir($emptyDir);
    }
});

it('indexes only explicitly classified safe documents in the user corpus', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-user-docs-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/unclassified.md', "# Internal\n\nUnclassified details.");
    file_put_contents($tmp_dir . '/user.md', <<<'MARKDOWN'
---
audience: user
module: CMS
locale: it
canonical_source: cms/content/editing
safe_source_label: Modifica dei contenuti
required_permissions: []
tenant_scope: global
version: '1.0'
policy_classification: user_safe
policy_classification_version: in-app-docs-v1
---
# Modifica

Apri il contenuto e seleziona Modifica.
MARKDOWN);

    config()->set('ai.features.faq.vector_store', 'memory');
    config()->set('ai.features.faq.policy_classification_version', 'in-app-docs-v1');

    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldReceive('reindexBySource')
        ->once()
        ->with(Mockery::on(function (array $documents): bool {
            return count($documents) === 1
                && $documents[0]->getMetadata()['audience'] === 'user'
                && $documents[0]->getMetadata()['canonical_source'] === 'cms/content/editing'
                && $documents[0]->getMetadata()['permissions_metadata_validated'] === true
                && $documents[0]->getMetadata()['required_permissions_count'] === 0;
        }));

    $service = new DocumentationService(fn () => $agent_mock);

    try {
        expect($service->indexDocuments(
            $tmp_dir,
            false,
            DocumentationIndexProfile::User,
        ))->toBe(1);
    } finally {
        unlink($tmp_dir . '/unclassified.md');
        unlink($tmp_dir . '/user.md');
        rmdir($tmp_dir);
    }
});

function writeUserDocument(string $dir, string $name, string $canonical): void
{
    file_put_contents($dir . '/' . $name, <<<MARKDOWN
---
audience: user
module: CMS
locale: it
canonical_source: {$canonical}
safe_source_label: {$canonical}
required_permissions: []
tenant_scope: global
version: '1.0'
policy_classification: user_safe
policy_classification_version: in-app-docs-v1
---
# {$canonical}

Apri il contenuto e seleziona Modifica.
MARKDOWN);
}

it('tells the progress callback which sources are about to be written and when everything is done', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-progress-docs-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    writeUserDocument($tmp_dir, 'first.md', 'cms/first');
    writeUserDocument($tmp_dir, 'second.md', 'cms/second');

    config()->set('ai.features.faq.vector_store', 'memory');
    config()->set('ai.features.faq.policy_classification_version', 'in-app-docs-v1');

    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldReceive('addDocuments')->once();

    $calls = [];
    $service = new DocumentationService(fn () => $agent_mock);

    try {
        $count = $service->indexDocuments(
            $tmp_dir,
            true,
            DocumentationIndexProfile::User,
            function (int $done, int $total, array $sources) use (&$calls): void {
                $calls[] = [$done, $total, $sources];
            },
        );

        expect($calls)->toHaveCount(2)
            ->and($calls[0][0])->toBe(0)
            ->and($calls[0][1])->toBe($count)
            ->and($calls[0][2])->toHaveCount(2)
            ->and($calls[1])->toBe([$count, $count, []]);
    } finally {
        unlink($tmp_dir . '/first.md');
        unlink($tmp_dir . '/second.md');
        rmdir($tmp_dir);
    }
});

it('does not call the progress callback when there is nothing to index', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-progress-empty-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/unclassified.md', "# Internal\n\nUnclassified details.");

    config()->set('ai.features.faq.vector_store', 'memory');

    $called = false;

    try {
        $count = (new DocumentationService)->indexDocuments(
            $tmp_dir,
            false,
            DocumentationIndexProfile::User,
            function () use (&$called): void {
                $called = true;
            },
        );

        expect($count)->toBe(0)
            ->and($called)->toBeFalse();
    } finally {
        unlink($tmp_dir . '/unclassified.md');
        rmdir($tmp_dir);
    }
});

it('clears a stale user store during a full rebuild with no eligible documents', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-user-docs-empty-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/unclassified.md', "# Internal\n\nUnclassified details.");

    $developer_store = sys_get_temp_dir() . '/ai-profile-store-' . uniqid() . '.store';
    $user_store = mb_substr($developer_store, 0, -mb_strlen('.store')) . '-user.store';
    file_put_contents($user_store, 'stale user corpus');

    config()->set('ai.features.faq.vector_store', 'filesystem');
    config()->set('ai.features.faq.vector_store_path', $developer_store);

    $service = new DocumentationService;

    try {
        expect($service->indexDocuments(
            $tmp_dir,
            true,
            DocumentationIndexProfile::User,
        ))->toBe(0)
            ->and(file_exists($user_store))->toBeFalse();
    } finally {
        unlink($tmp_dir . '/unclassified.md');
        rmdir($tmp_dir);
        @unlink($developer_store);
        @unlink($user_store);
    }
});

it('isAvailable returns false when feature disabled', function (): void {
    config()->set('ai.features.faq.enabled', false);

    $service = new DocumentationService;

    expect($service->isAvailable())->toBeFalse();
});

it('isAvailable checks filesystem vector store path', function (): void {
    config()->set('ai.features.faq.enabled', true);
    config()->set('ai.features.faq.vector_store', 'filesystem');
    config()->set('ai.features.faq.vector_store_path', '/nonexistent/store.path');

    $service = new DocumentationService;

    expect($service->isAvailable())->toBeFalse();
});

it('isAvailable returns true for non-filesystem drivers', function (): void {
    config()->set('ai.features.faq.enabled', true);
    config()->set('ai.features.faq.vector_store', 'memory');

    $service = new DocumentationService;

    expect($service->isAvailable())->toBeTrue();
});

it('appendCitationsToAnswer formats citations correctly', function (): void {
    $service = new DocumentationService;
    $method = new ReflectionMethod($service, 'appendCitationsToAnswer');

    $citations = [
        ['source' => 'doc1.md', 'excerpt' => 'Excerpt 1', 'score' => 0.9],
        ['source' => 'doc2.md', 'excerpt' => 'Excerpt 2', 'score' => 0.8],
    ];

    $result = $method->invoke($service, 'The answer is here.', $citations);

    expect($result)->toContain('The answer is here.')
        ->toContain('---')
        ->toContain('**Sources:**')
        ->toContain('[1] doc1.md')
        ->toContain('[2] doc2.md');
});

it('appendCitationsToAnswer returns answer unchanged for empty citations', function (): void {
    $service = new DocumentationService;
    $method = new ReflectionMethod($service, 'appendCitationsToAnswer');

    $result = $method->invoke($service, 'Plain answer', []);

    expect($result)->toBe('Plain answer');
});

it('preserves a mermaid block intact when indexing markdown documentation', function (): void {
    $tmpDir = sys_get_temp_dir() . '/ai-docs-mermaid-' . uniqid();
    mkdir($tmpDir, 0755, true);

    $mermaid = "```mermaid\nflowchart LR\n  A --> B\n  B --> C\n  C --> D\n```";
    $body = "# Module diagram\n\nDescription paragraph one.\n\n" . $mermaid . "\n\nFurther paragraph after the diagram.";

    file_put_contents($tmpDir . '/diagram.md', $body);

    config()->set('ai.features.faq.vector_store', 'memory');
    config()->set('ai.features.faq.splitter.driver', 'markdown_aware');
    config()->set('ai.features.faq.splitter.max_words', 250);
    config()->set('ai.features.faq.splitter.prepend_heading_breadcrumb', false);

    /** @var array<int, Document> $captured */
    $captured = [];
    $agentMock = Mockery::mock(DocumentationAgent::class);
    $agentMock->shouldReceive('reindexBySource')
        ->with(Mockery::on(function (array $docs) use (&$captured): bool {
            $captured = $docs;

            return true;
        }))
        ->once();

    $service = new DocumentationService(fn (): DocumentationAgent => $agentMock);

    try {
        expect($service->indexDocuments($tmpDir))->toBeGreaterThan(0);

        $mermaid_chunks = array_filter(
            $captured,
            static fn (Document $document): bool => str_contains((string) $document->getContent(), '```mermaid'),
        );

        expect($mermaid_chunks)->toHaveCount(1);

        $first = array_values($mermaid_chunks)[0];
        $content = (string) $first->getContent();

        expect(mb_substr_count($content, '```'))->toBe(2);
        expect($content)->toContain('A --> B');
        expect($content)->toContain('C --> D');
    } finally {
        unlink($tmpDir . '/diagram.md');
        rmdir($tmpDir);
    }
});

it('honors a custom SplitterInterface passed to the constructor', function (): void {
    $tmpDir = sys_get_temp_dir() . '/ai-docs-splitter-' . uniqid();
    mkdir($tmpDir, 0755, true);
    file_put_contents($tmpDir . '/readme.md', "# Title\n\nContent.");

    config()->set('ai.features.faq.vector_store', 'memory');

    $customSplitter = new CountingSplitter;

    $agentMock = Mockery::mock(DocumentationAgent::class);
    $agentMock->shouldReceive('reindexBySource')->once();

    $service = new DocumentationService(fn (): DocumentationAgent => $agentMock, $customSplitter);

    try {
        $service->indexDocuments($tmpDir);

        expect($customSplitter->calls)->toBeGreaterThanOrEqual(1);
    } finally {
        unlink($tmpDir . '/readme.md');
        rmdir($tmpDir);
    }
});

it('indexDocuments indexes documents and returns count', function (): void {
    $tmpDir = sys_get_temp_dir() . '/ai-docs-' . uniqid();
    mkdir($tmpDir, 0755, true);
    file_put_contents($tmpDir . '/readme.md', "# Test Doc\n\nSome content for indexing.");

    $tmpStore = sys_get_temp_dir() . '/ai-vs-' . uniqid() . '.store';
    config()->set('ai.features.faq.vector_store', 'filesystem');
    config()->set('ai.features.faq.vector_store_path', $tmpStore);
    @unlink($tmpStore);

    $agentMock = Mockery::mock(DocumentationAgent::class);
    $agentMock->shouldReceive('addDocuments')
        ->with(Mockery::on(fn ($docs): bool => is_array($docs) && count($docs) >= 1))
        ->once();

    $service = new DocumentationService(fn () => $agentMock, embeddingsProbe: static fn (): array => [0.1]);

    try {
        $count = $service->indexDocuments($tmpDir);
        expect($count)->toBeGreaterThan(0);
    } finally {
        unlink($tmpDir . '/readme.md');
        rmdir($tmpDir);
        @unlink($tmpStore);
    }
});

it('indexDocuments uses reindexBySource when vector store driver is memory', function (): void {
    $tmpDir = sys_get_temp_dir() . '/ai-docs-mem-' . uniqid();
    mkdir($tmpDir, 0755, true);
    file_put_contents($tmpDir . '/readme.md', "# Doc\n\nParagraph.");

    config()->set('ai.features.faq.vector_store', 'memory');

    $agentMock = Mockery::mock(DocumentationAgent::class);
    $agentMock->shouldReceive('reindexBySource')
        ->with(Mockery::on(fn ($docs): bool => is_array($docs) && count($docs) >= 1))
        ->once();
    $agentMock->shouldNotReceive('addDocuments');

    $service = new DocumentationService(fn () => $agentMock);

    try {
        expect($service->indexDocuments($tmpDir))->toBeGreaterThan(0);
    } finally {
        unlink($tmpDir . '/readme.md');
        rmdir($tmpDir);
    }
});

it('indexDocuments with full rebuild uses addDocuments on memory driver', function (): void {
    $tmpDir = sys_get_temp_dir() . '/ai-docs-full-' . uniqid();
    mkdir($tmpDir, 0755, true);
    file_put_contents($tmpDir . '/readme.md', "# Doc\n\nBody.");

    config()->set('ai.features.faq.vector_store', 'memory');

    $agentMock = Mockery::mock(DocumentationAgent::class);
    $agentMock->shouldReceive('addDocuments')
        ->with(Mockery::on(fn ($docs): bool => is_array($docs) && count($docs) >= 1))
        ->once();
    $agentMock->shouldNotReceive('reindexBySource');

    $service = new DocumentationService(fn () => $agentMock);

    try {
        expect($service->indexDocuments($tmpDir, true))->toBeGreaterThan(0);
    } finally {
        unlink($tmpDir . '/readme.md');
        rmdir($tmpDir);
    }
});

it('indexDocuments with full rebuild removes filesystem vector store file before indexing', function (): void {
    $tmpDir = sys_get_temp_dir() . '/ai-docs-fsfull-' . uniqid();
    mkdir($tmpDir, 0755, true);
    file_put_contents($tmpDir . '/readme.md', "# Doc\n\nMore.");

    $tmpStore = sys_get_temp_dir() . '/ai-vs-full-' . uniqid() . '.store';
    file_put_contents($tmpStore, "stale\n");

    config()->set('ai.features.faq.vector_store', 'filesystem');
    config()->set('ai.features.faq.vector_store_path', $tmpStore);

    $agentMock = Mockery::mock(DocumentationAgent::class);
    $agentMock->shouldReceive('addDocuments')->once();

    $service = new DocumentationService(fn () => $agentMock, embeddingsProbe: static fn (): array => [0.1]);

    try {
        $service->indexDocuments($tmpDir, true);
        expect(file_exists($tmpStore))->toBeFalse();
    } finally {
        unlink($tmpDir . '/readme.md');
        rmdir($tmpDir);
        @unlink($tmpStore);
    }
});

/**
 * A real DocumentationAgent answering from a store that returns $hits, with the model, the store and
 * the embeddings replaced by Neuron's fakes.
 *
 * @param  list<Document>  $hits
 */
function documentationServiceOver(array $hits, string $answer = 'The answer.', ?FakeAIProvider &$provider = null): DocumentationService
{
    $provider = new FakeAIProvider(new AssistantMessage($answer));

    return new DocumentationService(
        static fn (): DocumentationAgent => DocumentationAgent::make()
            ->setAiProvider($provider)
            ->setVectorStore(new FakeVectorStore($hits))
            ->setEmbeddingsProvider(new FakeEmbeddingsProvider),
    );
}

function retrievedDocument(string $source, string $content, float $score): Document
{
    return (new Document($content))
        ->setSourceName($source)
        ->setScore($score);
}

it('answerQuestion answers without sources when nothing was retrieved', function (): void {
    config()->set('ai.features.faq.format_citations', true);

    $result = documentationServiceOver([], 'The answer is X.')->answerQuestion('What is X?');

    expect($result)->toBe(['answer' => 'The answer is X.', 'citations' => []]);
});

it('answerQuestion cites a document that carries no score with a null score', function (): void {
    config()->set('ai.features.faq.format_citations', true);
    config()->set('ai.features.faq.min_similarity', 0.0);

    $result = documentationServiceOver([
        (new Document('Unscored excerpt.'))->setSourceName('unscored.md'),
    ])->answerQuestion('Question?');

    expect($result['citations'])->toBe([
        ['source' => 'unscored.md', 'excerpt' => 'Unscored excerpt.', 'score' => null],
    ]);
});

it('answerQuestion cites the documents that reached the model', function (): void {
    config()->set('ai.features.faq.format_citations', true);
    config()->set('ai.features.faq.min_similarity', 0.0);

    $result = documentationServiceOver([
        retrievedDocument('doc.md', 'Excerpt from doc.', 0.95),
        retrievedDocument('other.md', str_repeat('long ', 100), 0.5),
    ], 'The answer.', $provider)->answerQuestion('Question?');

    expect($result['citations'])->toHaveCount(2)
        ->and($result['citations'][0])->toBe(['source' => 'doc.md', 'excerpt' => 'Excerpt from doc.', 'score' => 0.95])
        ->and(mb_strlen($result['citations'][1]['excerpt']))->toBeLessThanOrEqual(303)
        ->and($result['answer'])->toContain('The answer.')->toContain('**Sources:**')->toContain('[1] doc.md')->toContain('[2] other.md')
        ->and($provider->getRecorded()[0]->messages[0]->getContent())->toContain('Source Name: doc.md');
});

it('answerQuestion does not cite, or show the model, a document below the minimum similarity', function (): void {
    config()->set('ai.features.faq.min_similarity', 0.9);

    $result = documentationServiceOver([
        retrievedDocument('relevant.md', 'Relevant.', 0.95),
        retrievedDocument('barely.md', 'Barely related.', 0.80),
    ], 'The answer.', $provider)->answerQuestion('Question?');

    $question = $provider->getRecorded()[0]->messages[0]->getContent();

    expect(array_column($result['citations'], 'source'))->toBe(['relevant.md'])
        ->and($question)->toContain('Source Name: relevant.md')->not->toContain('barely.md');
});

it('answerQuestion keeps the sources of each question apart', function (): void {
    config()->set('ai.features.faq.min_similarity', 0.0);
    $provider = new FakeAIProvider(new AssistantMessage('First.'), new AssistantMessage('Second.'));
    $store = new FakeVectorStore([retrievedDocument('first.md', 'First.', 0.9)]);
    $service = new DocumentationService(
        static fn (): DocumentationAgent => DocumentationAgent::make()
            ->setAiProvider($provider)
            ->setVectorStore($store)
            ->setEmbeddingsProvider(new FakeEmbeddingsProvider),
    );

    $first = $service->answerQuestion('One?');
    $store->setSearchResults([]);
    $second = $service->answerQuestion('Two?');

    expect(array_column($first['citations'], 'source'))->toBe(['first.md'])
        ->and($second['citations'])->toBe([]);
});

it('includes configured absolute paths when resolving helper roots', function (): void {
    $rag_dir = sys_get_temp_dir() . '/ai-rag-roots-' . uniqid();
    mkdir($rag_dir, 0755, true);

    config()->set('ai.features.faq.documentation_path', $rag_dir);

    $service = new DocumentationService;
    $method = new ReflectionMethod($service, 'helperRoots');
    $roots = $method->invoke($service);

    try {
        expect(collect($roots)->firstWhere('path', $rag_dir))->toMatchArray([
            'path' => $rag_dir,
            'prefix' => 'faq-config',
        ]);
    } finally {
        rmdir($rag_dir);
    }
});

it('maps helper rag paths to stable source prefixes', function (): void {
    $service = new DocumentationService;
    $method = new ReflectionMethod($service, 'prefixFromHelperPath');

    expect($method->invoke($service, base_path('Modules/CMS/docs/rag')))->toBe('faq-module-CMS')
        ->and($method->invoke($service, base_path('docs/rag')))->toBe('faq-app-rag')
        ->and($method->invoke($service, '/tmp/custom-rag'))->toBe('faq-config');
});

it('returns zero when the splitter yields no chunks', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-docs-empty-split-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/readme.md', '# Title');

    config()->set('ai.features.faq.vector_store', 'memory');

    $empty_splitter = new EmptySplitter;

    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldNotReceive('addDocuments');
    $agent_mock->shouldNotReceive('reindexBySource');

    $service = new DocumentationService(fn (): DocumentationAgent => $agent_mock, $empty_splitter);

    try {
        expect($service->indexDocuments($tmp_dir))->toBe(0);
    } finally {
        unlink($tmp_dir . '/readme.md');
        rmdir($tmp_dir);
    }
});

it('falls back to the default filesystem vector store path', function (): void {
    config()->set('ai.features.faq.vector_store_path', null);

    $service = new DocumentationService;
    $method = new ReflectionMethod($service, 'getFilesystemVectorStoreFilePath');

    expect($method->invoke($service))->toBe(storage_path('app/ai/faq-vectorstore.store'));
});

it('uses helper roots when indexing without an explicit path', function (): void {
    $rag_dir = sys_get_temp_dir() . '/ai-rag-null-path-' . uniqid();
    mkdir($rag_dir, 0755, true);
    file_put_contents($rag_dir . '/guide.md', "# Guide\n\nBody.");

    config()->set('ai.features.faq.documentation_path', $rag_dir);
    config()->set('ai.features.faq.vector_store', 'memory');

    /** @var list<string> $source_names */
    $source_names = [];
    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldReceive('reindexBySource')
        ->atLeast()
        ->once()
        ->andReturnUsing(function (array $documents) use (&$source_names): void {
            foreach ($documents as $document) {
                $source_names[] = $document->getSourceName();
            }
        });

    $service = new DocumentationService(fn (): DocumentationAgent => $agent_mock);

    try {
        expect($service->indexDocuments())->toBeGreaterThan(0)
            ->and(collect($source_names)->contains(static fn (string $name): bool => str_ends_with($name, 'guide.md')))->toBeTrue();
    } finally {
        unlink($rag_dir . '/guide.md');
        rmdir($rag_dir);
    }
});

it('checks elasticsearch store population for incremental reindex', function (): void {
    $service = new DocumentationService;
    $method = new ReflectionMethod($service, 'shouldUseIncrementalReindex');

    expect($method->invoke($service, 'elasticsearch'))->toBeBool();
});

it('returns no helper roots when rag_paths is unavailable', function (): void {
    $service = new DocumentationService(ragPathsResolver: static fn (): bool => false);

    $method = new ReflectionMethod(DocumentationService::class, 'helperRoots');

    expect($method->invoke($service))->toBe([]);
});

it('lists the source names a profile indexes, sorted and once each', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-docs-sources-' . uniqid();
    mkdir($tmp_dir, 0755, true);

    foreach (['c.md', 'a.md', 'b.md'] as $file) {
        file_put_contents($tmp_dir . '/' . $file, "# {$file}\n\nBody.");
    }

    $service = new DocumentationService;

    try {
        $names = $service->sourceNames(DocumentationIndexProfile::Developer, $tmp_dir);

        expect($names)->toHaveCount(3)
            ->and($names)->toBe(collect($names)->sort(SORT_STRING)->values()->all())
            ->and($names[0])->toEndWith('a.md')
            ->and($names[2])->toEndWith('c.md')
            ->and($service->sourceNames(DocumentationIndexProfile::User, $tmp_dir))->toBe([]);
    } finally {
        foreach (['a.md', 'b.md', 'c.md'] as $file) {
            unlink($tmp_dir . '/' . $file);
        }

        rmdir($tmp_dir);
    }
});

it('indexes only the sources of a range, replacing each of them, so a range written twice writes the same documents', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-docs-range-' . uniqid();
    mkdir($tmp_dir, 0755, true);

    foreach (['a.md', 'b.md', 'c.md'] as $file) {
        file_put_contents($tmp_dir . '/' . $file, "# {$file}\n\nBody.");
    }

    config()->set('ai.features.faq.vector_store', 'elasticsearch');

    /** @var list<list<string>> $batches */
    $batches = [];
    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldNotReceive('addDocuments');
    $agent_mock->shouldReceive('reindexBySource')
        ->twice()
        ->andReturnUsing(function (array $documents) use (&$batches): void {
            $batches[] = array_values(array_unique(array_map(static fn (Document $document): string => basename($document->getSourceName()), $documents)));
        });

    $service = new DocumentationService(fn (): DocumentationAgent => $agent_mock);

    try {
        $names = $service->sourceNames(DocumentationIndexProfile::Developer, $tmp_dir);

        $first = $service->indexSources(DocumentationIndexProfile::Developer, $names[1], null, $tmp_dir);
        $again = $service->indexSources(DocumentationIndexProfile::Developer, $names[1], null, $tmp_dir);

        expect($first)->toBeGreaterThan(0)
            ->and($again)->toBe($first)
            ->and($batches)->toBe([['b.md', 'c.md'], ['b.md', 'c.md']])
            ->and($service->indexSources(DocumentationIndexProfile::Developer, null, $names[0], $tmp_dir))->toBe(0);
    } finally {
        foreach (['a.md', 'b.md', 'c.md'] as $file) {
            unlink($tmp_dir . '/' . $file);
        }

        rmdir($tmp_dir);
    }
});

it('stores every developer corpus chunk with the normalized metadata, declared values first', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-dev-metadata-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/legacy.md', "# Legacy\n\nFirst part.\n\n## More\n\nSecond part.");
    file_put_contents($tmp_dir . '/declared.md', "---\naudience: developer\nmodule: core\n---\n# Declared\n\nBody.");

    config()->set('ai.features.faq.vector_store', 'memory');

    /** @var list<Document> $stored */
    $stored = [];
    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldReceive('reindexBySource')
        ->andReturnUsing(function (array $documents) use (&$stored): void {
            array_push($stored, ...$documents);
        });

    $service = new DocumentationService(fn (): DocumentationAgent => $agent_mock, new MarkdownAwareSplitter(maxWords: 4));

    try {
        $count = $service->indexDocuments($tmp_dir);

        expect($count)->toBe(count($stored))
            ->and($count)->toBeGreaterThan(2);

        foreach ($stored as $chunk) {
            expect($chunk->getMetadata())->toHaveKeys(['audience', 'module', 'locale', 'canonical_source', 'heading_breadcrumb', 'source_type']);
            $prefix_and_name = explode('/', $chunk->getSourceName(), 2);

            if ($prefix_and_name[1] === 'legacy.md') {
                expect($chunk->getMetadata())->toMatchArray([
                    'audience' => 'shared',
                    'module' => 'app',
                    'locale' => 'und',
                    'canonical_source' => $chunk->getSourceName(),
                    'source_type' => 'file',
                ]);

                continue;
            }

            expect($chunk->getMetadata())->toMatchArray([
                'audience' => 'developer',
                'module' => 'core',
                'locale' => 'und',
                'canonical_source' => $chunk->getSourceName(),
                'heading_breadcrumb' => ['Declared'],
                'source_type' => 'file',
            ]);
        }
    } finally {
        File::deleteDirectory($tmp_dir);
    }
});

it('gives the user corpus none of the developer defaults', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-user-no-defaults-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/legacy.md', "# Legacy\n\nUnclassified.");
    file_put_contents($tmp_dir . '/user.md', <<<'MARKDOWN'
---
audience: user
module: CMS
locale: it
canonical_source: cms/content/editing
safe_source_label: Modifica dei contenuti
required_permissions: []
tenant_scope: global
version: '1.0'
policy_classification: user_safe
policy_classification_version: in-app-docs-v1
---
# Modifica

Apri il contenuto.
MARKDOWN);

    config()->set('ai.features.faq.vector_store', 'memory');
    config()->set('ai.features.faq.policy_classification_version', 'in-app-docs-v1');

    /** @var list<Document> $stored */
    $stored = [];
    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldReceive('reindexBySource')
        ->andReturnUsing(function (array $documents) use (&$stored): void {
            array_push($stored, ...$documents);
        });

    $service = new DocumentationService(fn (): DocumentationAgent => $agent_mock);

    try {
        expect($service->indexDocuments($tmp_dir, false, DocumentationIndexProfile::User))->toBe(1)
            ->and($stored[0]->getSourceName())->toEndWith('/user.md')
            ->and($stored[0]->getMetadata())->not->toHaveKey('source_type');
    } finally {
        File::deleteDirectory($tmp_dir);
    }
});

it('stops indexing on an unknown audience before touching the store', function (DocumentationIndexProfile $profile): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-bad-audience-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/a-valid.md', "# Valid\n\nBody.");
    file_put_contents($tmp_dir . '/b-wrong.md', "---\naudience: internal\n---\n# Wrong\n\nBody.");

    config()->set('ai.features.faq.vector_store', 'filesystem');
    config()->set('ai.features.faq.vector_store_path', sys_get_temp_dir() . '/ai-vs-bad-audience-' . uniqid() . '.store');
    $tmp_store = FaqVectorStoreConfig::file($profile)->path;
    file_put_contents($tmp_store, "existing\n");

    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldNotReceive('addDocuments');
    $agent_mock->shouldNotReceive('reindexBySource');

    $service = new DocumentationService(fn (): DocumentationAgent => $agent_mock);

    try {
        expect(fn (): int => $service->indexDocuments($tmp_dir, true, $profile))
            ->toThrow(UnknownDocumentAudienceException::class, $tmp_dir . DIRECTORY_SEPARATOR . 'b-wrong.md')
            ->and(file_get_contents($tmp_store))->toBe("existing\n")
            ->and(fn (): array => $service->sourceNames($profile, $tmp_dir))->toThrow(UnknownDocumentAudienceException::class)
            ->and(fn () => $service->validateSources($tmp_dir))->toThrow(UnknownDocumentAudienceException::class, '"internal"');
    } finally {
        File::deleteDirectory($tmp_dir);
        @unlink($tmp_store);
    }
})->with([
    'developer' => [DocumentationIndexProfile::Developer],
    'user' => [DocumentationIndexProfile::User],
]);

it('validates sources that all declare a known audience', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-good-audience-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/doc.md', "---\naudience: shared\n---\n# Doc\n");

    try {
        expect(fn () => (new DocumentationService)->validateSources($tmp_dir))->not->toThrow(UnknownDocumentAudienceException::class);
    } finally {
        File::deleteDirectory($tmp_dir);
    }
});

it('gives every documentation agent its own workflow id', function (): void {
    $first = DocumentationAgent::make('ollama', 'memory');
    $second = DocumentationAgent::make('ollama', 'memory');

    expect($first->getWorkflowId())->toBeString()->not->toBeEmpty()
        ->and($second->getWorkflowId())->toBeString()->not->toBe($first->getWorkflowId());
});

it('stores every user corpus chunk with its position and the key of its document', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-user-positions-' . uniqid();
    mkdir($tmp_dir, 0755, true);

    $front_matter = static fn (string $locale): string => <<<MARKDOWN
---
audience: user
module: CMS
locale: {$locale}
canonical_source: cms/content/editing
safe_source_label: Editing
required_permissions: []
tenant_scope: global
version: '1.0'
policy_classification: user_safe
policy_classification_version: in-app-docs-v1
---
# Editing

First part of the guide that has to be long enough to be cut.

## Saving

Second part of the guide that has to be long enough to be cut.
MARKDOWN;
    file_put_contents($tmp_dir . '/en.md', $front_matter('en'));
    file_put_contents($tmp_dir . '/it.md', $front_matter('it'));

    config()->set('ai.features.faq.vector_store', 'memory');
    config()->set('ai.features.faq.policy_classification_version', 'in-app-docs-v1');

    /** @var list<Document> $stored */
    $stored = [];
    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldReceive('reindexBySource')
        ->andReturnUsing(function (array $documents) use (&$stored): void {
            array_push($stored, ...$documents);
        });

    $service = new DocumentationService(fn (): DocumentationAgent => $agent_mock, new SentenceTextSplitter(8, 0));

    try {
        $service->indexDocuments($tmp_dir, false, DocumentationIndexProfile::User);

        $by_locale = [];

        foreach ($stored as $chunk) {
            $by_locale[$chunk->getMetadata()['locale']][] = $chunk->getMetadata();
        }

        expect(array_keys($by_locale))->toEqualCanonicalizing(['en', 'it']);

        $keys = [];

        foreach ($by_locale as $locale => $metadata_list) {
            expect(count($metadata_list))->toBeGreaterThan(1)
                ->and(array_column($metadata_list, 'section'))->toBe(range(0, count($metadata_list) - 1));

            $keys[$locale] = array_unique(array_column($metadata_list, 'document_key'));

            expect($keys[$locale])->toHaveCount(1)
                ->and(array_values($keys[$locale])[0])->toMatch('/\Ad_[0-9a-f]{32}\z/');
        }

        expect($keys['en'])->not->toEqual($keys['it']);
    } finally {
        File::deleteDirectory($tmp_dir);
    }
});

it('writes the position and the key of every user corpus chunk on a full rebuild too', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-user-positions-full-' . uniqid();
    mkdir($tmp_dir, 0755, true);

    $front_matter = static fn (string $locale): string => <<<MARKDOWN
---
audience: user
module: CMS
locale: {$locale}
canonical_source: cms/content/editing
safe_source_label: Editing
required_permissions: []
tenant_scope: global
version: '1.0'
policy_classification: user_safe
policy_classification_version: in-app-docs-v1
---
# Editing

First part of the guide that has to be long enough to be cut.

## Saving

Second part of the guide that has to be long enough to be cut.
MARKDOWN;
    file_put_contents($tmp_dir . '/en.md', $front_matter('en'));
    file_put_contents($tmp_dir . '/it.md', $front_matter('it'));

    config()->set('ai.features.faq.vector_store', 'memory');
    config()->set('ai.features.faq.policy_classification_version', 'in-app-docs-v1');

    /** @var list<Document> $stored */
    $stored = [];
    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldReceive('addDocuments')
        ->andReturnUsing(function (array $documents) use (&$stored): void {
            array_push($stored, ...$documents);
        });

    $service = new DocumentationService(fn (): DocumentationAgent => $agent_mock, new SentenceTextSplitter(8, 0));

    try {
        $service->indexDocuments($tmp_dir, true, DocumentationIndexProfile::User);

        $by_locale = [];

        foreach ($stored as $chunk) {
            $by_locale[$chunk->getMetadata()['locale']][] = $chunk->getMetadata();
        }

        expect(array_keys($by_locale))->toEqualCanonicalizing(['en', 'it']);

        $keys = [];

        foreach ($by_locale as $locale => $metadata_list) {
            expect(count($metadata_list))->toBeGreaterThan(1)
                ->and(array_column($metadata_list, 'section'))->toBe(range(0, count($metadata_list) - 1));

            $keys[$locale] = array_unique(array_column($metadata_list, 'document_key'));

            expect($keys[$locale])->toHaveCount(1)
                ->and(array_values($keys[$locale])[0])->toMatch('/\Ad_[0-9a-f]{32}\z/');
        }

        expect($keys['en'])->not->toEqual($keys['it']);
    } finally {
        File::deleteDirectory($tmp_dir);
    }
});

it('leaves the store as it is when a full rebuild finds that the embeddings do not answer', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-preflight-docs-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    writeUserDocument($tmp_dir, 'first.md', 'cms/first');
    $store = $tmp_dir . '/store-user.store';
    file_put_contents($store, 'previous index');

    config()->set('ai.features.faq.vector_store', 'filesystem');
    config()->set('ai.features.faq.vector_store_path', $tmp_dir . '/store.store');
    config()->set('ai.features.faq.policy_classification_version', 'in-app-docs-v1');

    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldNotReceive('addDocuments');

    $service = new DocumentationService(
        fn () => $agent_mock,
        embeddingsProbe: static fn () => throw new RuntimeException('connection refused'),
    );

    try {
        expect(fn () => $service->indexDocuments($tmp_dir, true, DocumentationIndexProfile::User))
            ->toThrow(RuntimeException::class, 'the index was left as it is: connection refused')
            ->and(file_get_contents($store))->toBe('previous index');
    } finally {
        unlink($store);
        unlink($tmp_dir . '/first.md');
        rmdir($tmp_dir);
    }
});

it('empties the store of a full rebuild once the embeddings answer', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-preflight-ok-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    writeUserDocument($tmp_dir, 'first.md', 'cms/first');
    $store = $tmp_dir . '/store-user.store';
    file_put_contents($store, 'previous index');

    config()->set('ai.features.faq.vector_store', 'filesystem');
    config()->set('ai.features.faq.vector_store_path', $tmp_dir . '/store.store');
    config()->set('ai.features.faq.policy_classification_version', 'in-app-docs-v1');

    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldReceive('addDocuments')->once();

    $probed = 0;
    $service = new DocumentationService(fn () => $agent_mock, embeddingsProbe: static function () use (&$probed): array {
        $probed++;

        return [0.1];
    });

    try {
        $service->indexDocuments($tmp_dir, true, DocumentationIndexProfile::User);

        expect($probed)->toBe(1)
            ->and(file_exists($store))->toBeFalse();
    } finally {
        unlink($tmp_dir . '/first.md');
        rmdir($tmp_dir);
    }
});

it('fails at once, without writing, when an incremental run finds that the embeddings do not answer', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-preflight-incremental-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    writeUserDocument($tmp_dir, 'first.md', 'cms/first');

    config()->set('ai.features.faq.vector_store', 'filesystem');
    config()->set('ai.features.faq.vector_store_path', $tmp_dir . '/store.store');
    config()->set('ai.features.faq.policy_classification_version', 'in-app-docs-v1');

    $agent_mock = Mockery::mock(DocumentationAgent::class);
    $agent_mock->shouldNotReceive('addDocuments');
    $agent_mock->shouldNotReceive('reindexBySource');

    $service = new DocumentationService(
        fn () => $agent_mock,
        embeddingsProbe: static fn () => throw new RuntimeException('timed out'),
    );

    try {
        expect(fn () => $service->indexDocuments($tmp_dir, false, DocumentationIndexProfile::User))
            ->toThrow(RuntimeException::class, 'timed out');
    } finally {
        unlink($tmp_dir . '/first.md');
        rmdir($tmp_dir);
    }
});

it('answers with the passages found, and never calls a model, when no answer model is set', function (): void {
    config()->set('ai.features.faq.model', 'none');

    $agent_factory_called = false;
    $first = (new Document('Run ai:index-rag-docs to build the index.'))->setSourceName('faq-module-AI/README.md')->setScore(0.91);
    $second = (new Document('The index lives in Elasticsearch.'))->setSourceName('faq-module-AI/rag/MODULE.md')->setScore(0.84);

    $service = new DocumentationService(
        agentFactory: function () use (&$agent_factory_called): never {
            $agent_factory_called = true;

            throw new RuntimeException('a model must not be built');
        },
        developer_retrieval: new DeveloperDocumentationRetrieval(
            new StubDocumentationEmbeddingService,
            static fn (): array => [$first, $second],
        ),
    );

    $result = $service->answerQuestion('How do I build the index?');

    expect($agent_factory_called)->toBeFalse()
        ->and($result['answer'])->toContain('No answer model is set (features.faq.model)')
        ->and($result['answer'])->toContain("faq-module-AI/README.md\nRun ai:index-rag-docs to build the index.")
        ->and($result['answer'])->toContain('faq-module-AI/rag/MODULE.md')
        ->and($result['citations'])->toHaveCount(2)
        ->and($result['citations'][0])->toMatchArray(['source' => 'faq-module-AI/README.md', 'score' => 0.91]);
});

it('shows every passage whole when no answer model is set, and keeps the citation excerpts short', function (): void {
    config()->set('ai.features.faq.model', 'none');

    $texts = array_map(static fn (string $letter): string => str_repeat($letter, 500), ['A', 'B', 'C']);
    $documents = array_map(
        static fn (string $text, int $index): Document => (new Document($text))->setSourceName('faq-module-AI/page-' . $index . '.md')->setScore(0.9 - $index / 100),
        $texts,
        array_keys($texts),
    );

    $service = new DocumentationService(
        developer_retrieval: new DeveloperDocumentationRetrieval(new StubDocumentationEmbeddingService, static fn (): array => $documents),
    );

    $result = $service->answerQuestion('How do I build the index?');

    expect($result['answer'])->toContain($texts[0])
        ->and($result['answer'])->toContain($texts[1])
        ->and($result['answer'])->toContain($texts[2])
        ->and($result['citations'][0]['excerpt'])->toBe(str_repeat('A', 300) . '...')
        ->and($result['citations'])->toHaveCount(3);
});

it('shows the passages of a file once, in the order of the page, and the files in the order of their best passage', function (): void {
    config()->set('ai.features.faq.model', 'none');

    $passage = static fn (string $text, string $source, int $section, float $score): Document => (new Document($text))
        ->setSourceName($source)
        ->setMetadata(['section' => $section])
        ->setScore($score);

    // The search returns them by score: the file B first, then page A out of order.
    $documents = [
        $passage('B-intro', 'faq-module-Core/B.md', 0, 0.95),
        $passage('A-two', 'faq-module-Core/A.md', 2, 0.94),
        $passage('A-zero', 'faq-module-Core/A.md', 0, 0.94),
        $passage('A-one', 'faq-module-Core/A.md', 1, 0.93),
    ];

    $service = new DocumentationService(
        developer_retrieval: new DeveloperDocumentationRetrieval(new StubDocumentationEmbeddingService, static fn (): array => $documents),
    );

    $answer = $service->answerQuestion('Anything?')['answer'];
    $positions = array_map(static fn (string $text): int|false => mb_strpos($answer, $text), ['faq-module-Core/B.md', 'B-intro', 'faq-module-Core/A.md', 'A-zero', 'A-one', 'A-two']);

    expect(mb_substr_count($answer, 'faq-module-Core/A.md'))->toBe(1)
        ->and($positions)->each->not->toBeFalse()
        ->and($positions)->toEqual(collect($positions)->sort()->values()->all());
});

it('keeps the order of the search for a file whose passages carry no position', function (): void {
    config()->set('ai.features.faq.model', 'none');

    $documents = [
        (new Document('first-found'))->setSourceName('faq-app-rag/a.md')->setScore(0.9),
        (new Document('second-found'))->setSourceName('faq-app-rag/a.md')->setMetadata(['section' => 0])->setScore(0.8),
    ];

    $service = new DocumentationService(
        developer_retrieval: new DeveloperDocumentationRetrieval(new StubDocumentationEmbeddingService, static fn (): array => $documents),
    );

    $answer = $service->answerQuestion('Anything?')['answer'];

    expect(mb_strpos($answer, 'first-found'))->toBeLessThan(mb_strpos($answer, 'second-found'));
});

it('says so when no passage matches and no answer model is set', function (): void {
    config()->set('ai.features.faq.model', 'none');

    $service = new DocumentationService(
        developer_retrieval: new DeveloperDocumentationRetrieval(new StubDocumentationEmbeddingService, static fn (): array => []),
    );

    $result = $service->answerQuestion('Something unrelated');

    expect($result['citations'])->toBe([])
        ->and($result['answer'])->toContain('No passage of the documentation matches the question.');
});

it('reports the requirements of the user documents that no permission satisfies', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-user-requirements-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/user.md', <<<'MARKDOWN'
---
audience: user
module: CMS
locale: it
canonical_source: cms/content/editing
safe_source_label: Modifica dei contenuti
required_permissions:
  - cms_contents.*
  - cms_contenst.delete
  - '*.update'
tenant_scope: global
version: '1.0'
policy_classification: user_safe
policy_classification_version: in-app-docs-v1
---
# Modifica

Apri il contenuto e seleziona Modifica.
MARKDOWN);
    file_put_contents($tmp_dir . '/developer.md', "---\naudience: developer\n---\n# Dev\n\nInternal.");

    config()->set('ai.features.faq.policy_classification_version', 'in-app-docs-v1');

    $service = new DocumentationService(permissionNames: fn (): array => [
        'default.cms_contents.select',
        'default.erp_orders.update',
    ]);

    try {
        expect($service->unmatchedPermissionRequirements($tmp_dir))->toBe([
            ['document' => 'cms/content/editing', 'requirement' => 'cms_contenst.delete'],
        ]);
    } finally {
        unlink($tmp_dir . '/user.md');
        unlink($tmp_dir . '/developer.md');
        rmdir($tmp_dir);
    }
});

it('reads the permission names from the permissions table when none are injected', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-user-requirements-db-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/user.md', <<<'MARKDOWN'
---
audience: user
module: CMS
locale: it
canonical_source: cms/content/editing
safe_source_label: Modifica dei contenuti
required_permissions:
  - no_such_table.*
tenant_scope: global
version: '1.0'
policy_classification: user_safe
policy_classification_version: in-app-docs-v1
---
# Modifica

Apri il contenuto.
MARKDOWN);

    config()->set('ai.features.faq.policy_classification_version', 'in-app-docs-v1');

    try {
        expect((new DocumentationService)->unmatchedPermissionRequirements($tmp_dir))->toBe([
            ['document' => 'cms/content/editing', 'requirement' => 'no_such_table.*'],
        ]);
    } finally {
        unlink($tmp_dir . '/user.md');
        rmdir($tmp_dir);
    }
});
