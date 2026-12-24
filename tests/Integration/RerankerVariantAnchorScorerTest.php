<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Laraplate\AI\Search\RerankerVariantAnchorScorer;
use Laraplate\AI\Services\CrossEncoderService;
use Laraplate\AI\Tests\Stubs\PlainTestModel;
use Laraplate\AI\Tests\Stubs\Search\RecordingReranker;
use Laraplate\Core\Search\Contracts\IVariantAnchorScorer;

/**
 * @return list<array{id: int, source: array<string, mixed>}>
 */
function anchor_hits(int $count, bool $withText = true): array
{
    return array_map(static fn (int $i): array => [
        'id' => $i,
        'source' => $withText ? ['title' => str_repeat('a', $i)] : [],
    ], range(1, $count));
}

it('scores the hits by id with the reranker', function (): void {
    $reranker = new RecordingReranker;

    $scores = new RerankerVariantAnchorScorer($reranker)->score(new PlainTestModel, 'query', anchor_hits(3));

    expect($scores)->toBe(['1' => 0.01, '2' => 0.02, '3' => 0.03])
        ->and($reranker->calls)->toHaveCount(1)
        ->and($reranker->calls[0][0]['query'])->toBe('query');
});

it('leaves out a hit with no text', function (): void {
    $hits = [...anchor_hits(2), ['id' => 9, 'source' => []]];

    $scores = new RerankerVariantAnchorScorer(new RecordingReranker)->score(new PlainTestModel, 'query', $hits);

    expect(array_map(strval(...), array_keys($scores)))->toBe(['1', '2']);
});

it('scores 70 hits in two reranker calls', function (): void {
    $reranker = new RecordingReranker;

    $scores = new RerankerVariantAnchorScorer($reranker)->score(new PlainTestModel, 'query', anchor_hits(70));

    expect($reranker->calls)->toHaveCount(2)
        ->and($reranker->calls[0])->toHaveCount(64)
        ->and($reranker->calls[1])->toHaveCount(6)
        ->and($scores)->toHaveCount(70);
});

it('answers null and logs once at notice level when the reranker fails', function (): void {
    Log::spy();

    $scores = new RerankerVariantAnchorScorer(new RecordingReranker(true))->score(new PlainTestModel, 'query', anchor_hits(70));

    expect($scores)->toBeNull();
    Log::shouldHaveReceived('notice')->once();
});

it('does not call the reranker when there are no hits and a rerank server is configured', function (): void {
    config(['ai.servers.rerank.url' => 'http://rerank.test:8081']);
    $reranker = new RecordingReranker;

    expect(new RerankerVariantAnchorScorer($reranker)->score(new PlainTestModel, 'query', []))->toBe([])
        ->and($reranker->calls)->toBe([]);
});

it('answers null to the availability probe when no rerank server is configured', function (): void {
    config(['ai.servers.rerank.url' => '']);
    $reranker = new RecordingReranker;

    expect(new RerankerVariantAnchorScorer($reranker)->score(new PlainTestModel, 'query', []))->toBeNull()
        ->and($reranker->calls)->toBe([]);
});

it('resolves the anchor scorer on the cross-encoder when the AI module is loaded', function (): void {
    $scorer = app(IVariantAnchorScorer::class);

    expect($scorer)->toBeInstanceOf(RerankerVariantAnchorScorer::class)
        ->and(new ReflectionProperty($scorer, 'reranker')->getValue($scorer))->toBeInstanceOf(CrossEncoderService::class);
});
