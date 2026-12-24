<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Once;
use Laraplate\AI\Services\Assistance\Analysis\AnalysisPlan;
use Laraplate\AI\Services\Assistance\Analysis\PerspectiveRetriever;
use Laraplate\AI\Services\Assistance\Analysis\PlannedPerspective;
use Laraplate\AI\Tests\Stubs\Analysis\ScriptedPerspectiveProvider;
use Laraplate\AI\Tests\Stubs\Analysis\ScriptedReranker;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalProviderRegistry;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalService;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Laraplate\Core\ApplicationContent\Data\EvidenceEntity;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\User;
use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Services\AclResolverService;
use Laraplate\Core\Services\Authorization\AuthorizationService;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

/**
 * @param  array<string, list<int>>  $hits
 * @param  list<string>  $failing
 * @param  list<EvidenceEntity>  $entities
 */
function perspectiveRetriever(array $hits, ScriptedReranker $reranker, array $failing = [], array $entities = []): PerspectiveRetriever
{
    $provider = new ScriptedPerspectiveProvider(
        new ApplicationContentSourceDescriptor('core.users', 'core', 'users', ['en'], ['lexical'], ['user_help']),
        $hits,
        $failing,
        $entities,
    );
    test()->provider = $provider;
    $registry = new ApplicationContentRetrievalProviderRegistry;
    $registry->register($provider);

    return new PerspectiveRetriever(
        new ApplicationContentRetrievalService($registry, new AuthorizationService(new AclResolverService)),
        $reranker,
    );
}

function perspectivePlan(PlannedPerspective ...$perspectives): AnalysisPlan
{
    return new AnalysisPlan(array_values($perspectives), 'Q');
}

beforeEach(function (): void {
    Cache::flush();
    Once::flush();
    config()->set('ai.servers.rerank.url', 'http://rerank.test');
    config()->set('ai.features.analysis.min_per_perspective', 2);
    $permission = Permission::query()->firstOrCreate(['name' => 'default.users.select', 'guard_name' => 'web']);
    $user = User::factory()->create();
    $user->givePermissionTo($permission);
    Auth::login($user);
    $this->request = Request::create('/app/ai/messages', 'POST');
    $this->request->setUserResolver(fn (): User => $user);
});

it('retrieves each perspective with its first query, the others as variants and the anchor option', function (): void {
    config()->set('ai.features.analysis.perspective_anchor', 0.7);
    config()->set('ai.features.analysis.queries_per_perspective', 3);
    $retriever = perspectiveRetriever(['dazi' => [1, 2], 'dazi+tariffe+export' => [1, 2]], new ScriptedReranker);

    $result = $retriever->retrieve($this->request, 'core.users', 'Che effetti hanno i dazi?', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi', 'tariffe', 'export']),
    ));

    $call = $this->provider->calls[0];

    expect($result)->toHaveCount(1)
        ->and($result[0]->rounds)->toBe(1)
        ->and($result[0]->degraded)->toBe([])
        ->and($result[0]->hits)->toHaveCount(2)
        ->and($call['query'])->toBe('dazi')
        ->and(array_map(static fn ($variant): string => $variant->query, $call['variants']))->toBe(['tariffe', 'export'])
        ->and(array_unique(array_map(static fn ($variant): string => $variant->source, $call['variants'])))->toBe(['perspective:economia'])
        ->and($call['options']->enabled)->toBeTrue()
        ->and($call['options']->maxVariants)->toBe(2)
        ->and($call['options']->anchorThreshold)->toBe(0.7);
});

it('drops the hits under the request floor, scored against the question', function (): void {
    config()->set('ai.features.analysis.request_floor', 0.3);
    $reranker = new ScriptedReranker(['Record 2' => 0.1]);
    $retriever = perspectiveRetriever(['dazi' => [1, 2, 3]], $reranker);

    $result = $retriever->retrieve($this->request, 'core.users', 'La domanda', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    expect(array_map(static fn ($hit): int|string => $hit->recordKey, $result[0]->hits))->toBe([1, 3])
        ->and($reranker->received[0][0]['query'])->toBe('La domanda')
        ->and($reranker->received[0][0]['text'])->toBe('Record 1 Visible application information.');
});

it('keeps every hit and records the degradation when the reranker fails', function (): void {
    $retriever = perspectiveRetriever(['dazi' => [1, 2]], new ScriptedReranker(fail: true));

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    expect($result[0]->hits)->toHaveCount(2)
        ->and($result[0]->degraded)->toBe(['analysis_unanchored']);
});

it('applies no floor and records the degradation with no rerank server', function (): void {
    config()->set('ai.servers.rerank.url', '');
    $reranker = new ScriptedReranker(['Record' => 0.0]);
    $retriever = perspectiveRetriever(['dazi' => [1, 2]], $reranker);

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    expect($result[0]->hits)->toHaveCount(2)
        ->and($result[0]->degraded)->toBe(['analysis_unanchored'])
        ->and($reranker->received)->toBe([]);
});

it('runs the coverage round with the top entities when a perspective has too few contents', function (): void {
    $retriever = perspectiveRetriever(
        ['dazi' => [1], 'dazi+Mario Rossi+Acme+Roma' => [1, 5, 6]],
        new ScriptedReranker,
        entities: [
            new EvidenceEntity('Dazi', 'events', 9),
            new EvidenceEntity('Mario Rossi', 'people', 5),
            new EvidenceEntity('Acme', 'organizations', 4),
            new EvidenceEntity('Roma', 'locations', 3),
            new EvidenceEntity('Minor', 'locations', 1),
        ],
    );

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    $second = $this->provider->calls[1];

    expect($this->provider->calls)->toHaveCount(2)
        ->and($this->provider->entityCalls)->toBe([[1]])
        ->and(array_map(static fn ($variant): string => $variant->query, $second['variants']))->toBe(['Mario Rossi', 'Acme', 'Roma'])
        ->and($second['variants'][0]->source)->toBe('perspective:economia')
        ->and($result[0]->rounds)->toBe(2)
        ->and(array_map(static fn ($hit): int|string => $hit->recordKey, $result[0]->hits))->toBe([1, 5, 6]);
});

it('caps the merged contents at the results per perspective', function (): void {
    config()->set('ai.features.analysis.results_per_perspective', 2);
    config()->set('ai.features.analysis.min_per_perspective', 2);
    $retriever = perspectiveRetriever(
        ['dazi' => [1], 'dazi+Acme' => [1, 5, 6]],
        new ScriptedReranker,
        entities: [new EvidenceEntity('Acme', 'organizations', 4)],
    );

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    expect(array_map(static fn ($hit): int|string => $hit->recordKey, $result[0]->hits))->toBe([1, 5]);
});

it('does not run the coverage round when a perspective has enough contents', function (): void {
    $retriever = perspectiveRetriever(['dazi' => [1, 2]], new ScriptedReranker, entities: [new EvidenceEntity('Acme', 'organizations', 4)]);

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    expect($this->provider->calls)->toHaveCount(1)
        ->and($this->provider->entityCalls)->toBe([])
        ->and($result[0]->rounds)->toBe(1);
});

it('skips entities already in the queries and stays at one round with no entity left', function (): void {
    $retriever = perspectiveRetriever(['dazi' => [1]], new ScriptedReranker, entities: [new EvidenceEntity('DAZI', 'events', 4)]);

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    expect($this->provider->calls)->toHaveCount(1)
        ->and($result[0]->rounds)->toBe(1)
        ->and($result[0]->hits)->toHaveCount(1);
});

it('skips an entity whose name a query of the perspective contains', function (): void {
    $retriever = perspectiveRetriever(
        ['Draghi BCE tassi' => [1], 'Draghi BCE tassi+Lagarde' => [1, 2]],
        new ScriptedReranker,
        entities: [new EvidenceEntity('Draghi', 'people', 9), new EvidenceEntity('Lagarde', 'people', 2)],
    );

    $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['Draghi BCE tassi']),
    ));

    expect($this->provider->calls)->toHaveCount(2)
        ->and(array_map(static fn (QueryVariant $variant): string => $variant->query, $this->provider->calls[1]['variants']))->toBe(['Lagarde']);
});

it('skips an entity only when a query names it as a whole word, ignoring case', function (string $query, array $expected): void {
    $retriever = perspectiveRetriever(
        [$query => [1]],
        new ScriptedReranker,
        entities: [new EvidenceEntity('Eni', 'organizations', 9), new EvidenceEntity('Snam', 'organizations', 2)],
    );

    $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, [$query]),
    ));

    expect(array_map(static fn (QueryVariant $variant): string => $variant->query, $this->provider->calls[1]['variants']))->toBe($expected);
})->with([
    'inside another word' => ['beni pubblici', ['Eni', 'Snam']],
    'as a word in another case' => ['ENI petrolio', ['Snam']],
]);

it('uses the hits found for the earlier perspectives in the coverage round', function (): void {
    $retriever = perspectiveRetriever(['uno' => [1, 2], 'due' => [3]], new ScriptedReranker, entities: [new EvidenceEntity('Acme', 'organizations', 4)]);

    $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('a', 'A', false, ['uno']),
        new PlannedPerspective('b', 'B', false, ['due']),
    ));

    expect($this->provider->entityCalls)->toBe([[1, 2, 3]]);
});

it('leaves a failing perspective empty and the others intact', function (): void {
    $retriever = perspectiveRetriever(['ok' => [1, 2]], new ScriptedReranker, failing: ['broken']);

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('a', 'A', false, ['broken']),
        new PlannedPerspective('b', 'B', true, ['ok']),
    ));

    expect($result)->toHaveCount(2)
        ->and($result[0]->hits)->toBe([])
        ->and($result[0]->perspective->key)->toBe('a')
        ->and($result[1]->hits)->toHaveCount(2)
        ->and($result[1]->perspective->proposed)->toBeTrue();
});

it('records the degradation when the first round is short and the floor cannot apply', function (bool $configured, bool $fails): void {
    config()->set('ai.servers.rerank.url', $configured ? 'http://rerank.test' : '');
    $retriever = perspectiveRetriever(
        ['dazi' => [1], 'dazi+Acme' => [1, 5, 6]],
        new ScriptedReranker(fail: $fails),
        entities: [new EvidenceEntity('Acme', 'organizations', 4)],
    );

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    expect($result[0]->degraded)->toBe(['analysis_unanchored'])
        ->and($result[0]->rounds)->toBe($configured ? 2 : 1);
})->with([[false, false], [true, true]]);

it('skips the coverage round with no rerank server, which would only repeat the first query', function (): void {
    config()->set('ai.servers.rerank.url', '');
    $retriever = perspectiveRetriever(
        ['dazi' => [1], 'dazi+Acme' => [1, 5, 6]],
        new ScriptedReranker,
        entities: [new EvidenceEntity('Acme', 'organizations', 4)],
    );

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    expect($this->provider->calls)->toHaveCount(1)
        ->and($this->provider->entityCalls)->toBe([])
        ->and($result[0]->rounds)->toBe(1)
        ->and(array_map(static fn ($hit): int|string => $hit->recordKey, $result[0]->hits))->toBe([1]);
});

it('skips the entities call when no contents were found yet', function (): void {
    $retriever = perspectiveRetriever(['dazi' => []], new ScriptedReranker, entities: [new EvidenceEntity('Acme', 'organizations', 4)]);

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    expect($this->provider->entityCalls)->toBe([])
        ->and($result[0]->rounds)->toBe(1)
        ->and($result[0]->degraded)->toBe([]);
});

it('records the degradation for an empty first round with no rerank server', function (): void {
    config()->set('ai.servers.rerank.url', '');
    $retriever = perspectiveRetriever(['dazi' => []], new ScriptedReranker);

    $result = $retriever->retrieve($this->request, 'core.users', 'Q', 'en', perspectivePlan(
        new PlannedPerspective('economia', 'Economia', false, ['dazi']),
    ));

    expect($result[0]->degraded)->toBe(['analysis_unanchored']);
});
