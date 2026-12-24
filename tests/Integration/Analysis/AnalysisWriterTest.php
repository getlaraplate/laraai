<?php

declare(strict_types=1);

use Laraplate\AI\Ai\Agents\ChatAgent;
use Laraplate\AI\Services\Assistance\Analysis\AnalysisAnswer;
use Laraplate\AI\Services\Assistance\Analysis\AnalysisWriter;
use Laraplate\AI\Services\Assistance\Analysis\PerspectiveEvidence;
use Laraplate\AI\Services\Assistance\Analysis\PlannedPerspective;
use Laraplate\AI\Tests\Stubs\Analysis\PerspectiveAnalysisFixtures;
use Laraplate\AI\Tests\Stubs\Analysis\ScriptedPerspectiveProvider;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Testing\FakeAIProvider;

/**
 * A writer whose model is Neuron's fake provider answering with the given replies; with none, it fails
 * like a provider that is down. What it was asked is read from $provider.
 *
 * @param  list<string>  $replies
 */
function analysisWriterAnswering(array $replies, ?FakeAIProvider &$provider = null): AnalysisWriter
{
    $provider = new FakeAIProvider(...array_map(static fn (string $reply): AssistantMessage => new AssistantMessage($reply), $replies));

    return new AnalysisWriter(chatAgentFactory: static fn (string $system): ChatAgent => ChatAgent::make(systemPrompt: $system)->setAiProvider($provider));
}

/**
 * @param  list<int>  $keys
 */
function analysisEvidence(string $key, array $keys, bool $proposed = false): PerspectiveEvidence
{
    return new PerspectiveEvidence(
        new PlannedPerspective($key, ucfirst($key), $proposed, ['query']),
        array_map(static fn (int $content): mixed => ScriptedPerspectiveProvider::hit($content), $keys),
        1,
    );
}

/**
 * Every marker of the text names a citation and every citation is named by a marker.
 */
function expectAnalysisMarkersResolve(AnalysisAnswer $answer): void
{
    preg_match_all('/\[(\d+)\]/u', $answer->text, $matches);
    $markers = array_values(array_unique(array_map(intval(...), $matches[1])));
    sort($markers);

    expect($markers)->toBe($answer->citations === [] ? [] : range(1, count($answer->citations)));
}

/**
 * @param  list<int>  $keys
 * @return list<string>
 */
function analysisReferences(array $keys): array
{
    return array_map(static fn (int $key): string => ScriptedPerspectiveProvider::hit($key)->canonicalReference, $keys);
}

it('keeps the sources of existing contents and drops the others and the repeated ones', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        ['politica' => [['Il governo agisce.', [1, 7, 0, 1, '2']]], 'economia' => [['Il PIL cresce.', [-3, 4]]]],
        [['Le due letture concordano.', [1, 4]]],
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1, 2, 3]), analysisEvidence('economia', [4, 5])]);

    expect($answer)->toBeInstanceOf(AnalysisAnswer::class)
        ->and($answer->text)->toContain('Il governo agisce. [1] [2]')
        ->and($answer->text)->toContain('Il PIL cresce. [3]')
        ->and($answer->text)->toContain('Le due letture concordano. [1] [3]')
        ->and($answer->text)->toContain('## Politica')->toContain('## Confronto')->toContain('## Copertura')
        ->and(array_column($answer->citations, 'reference'))->toBe(analysisReferences([1, 2, 4]));

    expectAnalysisMarkersResolve($answer);
});

it('turns the brackets of a number the model wrote in the text into round ones', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        ['politica' => [['Nel [2023] i dazi [7-9] e [1, 2] salgono [ 3 ].', [1]]]],
        [['Confronto [1].', [1]]],
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1, 2, 3])]);

    expect($answer->text)->toContain('Nel (2023) i dazi (7-9) e (1, 2) salgono ( 3 ). [1]')
        ->and($answer->text)->toContain('Confronto (1). [1]')
        ->and($answer->citations)->toHaveCount(1);

    expectAnalysisMarkersResolve($answer);
});

it('turns the brackets of a number in a perspective label into round ones, in the heading and the coverage', function (): void {
    $evidence = new PerspectiveEvidence(new PlannedPerspective('scenario', 'Scenario [2024]', true, ['query']), [ScriptedPerspectiveProvider::hit(1)], 1);
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(['scenario' => [['Testo.', [1]]]], [['Confronto.', [1]]])])
        ->write('Domanda', 'en', [$evidence]);

    expect($answer->text)->toContain('## Scenario (2024)')->toContain('- Scenario (2024): 1 contents')
        ->and($answer->coverage[0]['label'])->toBe('Scenario [2024]');

    expectAnalysisMarkersResolve($answer);
});

it('says a perspective has no content when no sentence of it relies on a valid source, or it is missing', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        ['politica' => [['Nessuna fonte qui.']], 'economia' => [['Solo un numero finto.', [9]], ['', [2]]]],
        [['Confronto.', [1]]],
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1]), analysisEvidence('economia', [2]), analysisEvidence('societa', [3])]);

    $sentence = __('ai.analysis.no_content', [], 'it');

    expect(mb_substr_count($answer->text, $sentence))->toBe(3)
        ->and($answer->text)->not->toContain('Nessuna fonte qui.')->not->toContain('Solo un numero finto.');
});

it('says no content supports the comparison when no sentence of it relies on a valid source', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        ['politica' => [['Testo.', [1]]]],
        [['Nessuna fonte.'], ['Fonte finta.', [5]]],
    )])->write('Domanda', 'en', [analysisEvidence('politica', [1])]);

    expect($answer->text)->toContain("## Comparison\n" . __('ai.analysis.no_comparison', [], 'en'))
        ->and(mb_substr_count($answer->text, __('ai.analysis.no_content', [], 'en')))->toBe(0);
});

it('keeps a sentence without sources in a section that relies on a content', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        ['politica' => [['Il governo agisce.', [1]], ['Resta da vedere.']]],
        [['Confronto.', [1]]],
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1])]);

    expect($answer->text)->toContain("## Politica\nIl governo agisce. [1] Resta da vedere.");
});

it('matches the section keys of the model to the perspectives as slugs', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        ['Economia' => [['Il PIL cresce.', [1]]], ' Politica estera ' => [['La diplomazia tratta.', [2]]]],
        [['Confronto.', [1, 2]]],
    )])->write('Domanda', 'it', [analysisEvidence('economia', [1]), analysisEvidence('politica-estera', [2])]);

    expect($answer->text)->toContain('Il PIL cresce. [1]')
        ->and($answer->text)->toContain('La diplomazia tratta. [2]')
        ->and($answer->text)->not->toContain(__('ai.analysis.no_content', [], 'it'));
});

it('marks a proposed perspective', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(['militare' => [['Testo.', [1]]]], [['Confronto.', [1]]])])
        ->write('Domanda', 'it', [analysisEvidence('militare', [1], proposed: true)]);

    expect($answer->text)->toContain('## Militare (proposta)');
});

it('lists every perspective in the coverage with its count, even when its section is empty', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(['politica' => [['Testo.', [1]]]], [['Confronto.', [1]]])])
        ->write('Domanda', 'en', [analysisEvidence('politica', [1, 2]), analysisEvidence('economia', [], proposed: true)]);

    expect($answer->text)->toContain("- Politica: 2 contents\n- Economia: 0 contents")
        ->and(array_map(static fn (array $entry): int => $entry['contents'], $answer->coverage))->toBe([2, 0])
        ->and($answer->coverage[1]['proposed'])->toBeTrue()
        ->and($answer->coverage[0]['references'])->toHaveCount(2)
        ->and($answer->coverage[0]['rounds'])->toBe(1);
});

it('numbers the cited contents in order of first appearance, a content shared by perspectives once', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        ['politica' => [['Prima.', [3]], ['Poi.', [1]], ['Ancora.', [3]]], 'economia' => [['Condiviso.', [2]]]],
        [['Confronto.', [1, 3]]],
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1, 2, 3]), analysisEvidence('economia', [3, 4])]);

    expect($answer->text)->toContain('Prima. [1] Poi. [2] Ancora. [1]')
        ->and($answer->text)->toContain('Condiviso. [3]')
        ->and($answer->text)->toContain('Confronto. [2] [1]')
        ->and(array_column($answer->citations, 'reference'))->toBe(analysisReferences([3, 1, 2]))
        ->and($answer->citations[0]['kind'])->toBe('content');

    expectAnalysisMarkersResolve($answer);
});

it('cites at most ten contents', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(['politica' => [['Testo.', range(1, 12)]]], [['Confronto.', [1]]])])
        ->write('Domanda', 'en', [analysisEvidence('politica', range(1, 12))]);

    expect($answer->citations)->toHaveCount(10)
        ->and($answer->text)->toContain('[10]')->not->toContain('[11]');

    expectAnalysisMarkersResolve($answer);
});

it('gives every text a citation before a text gets its second, so a late perspective keeps its text', function (): void {
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        [
            'uno' => array_map(static fn (int $n): array => ["Fatto {$n}.", [$n]], range(1, 8)),
            'due' => array_map(static fn (int $n): array => ["Fatto {$n}.", [$n]], range(9, 16)),
            'tre' => [['Solo contenuti tardivi.', [20, 21]]],
        ],
        [['Confronto.', [1, 9]]],
    )])->write('Domanda', 'it', [analysisEvidence('uno', range(1, 8)), analysisEvidence('due', range(9, 16)), analysisEvidence('tre', range(17, 24))]);

    expect($answer->citations)->toHaveCount(10)
        ->and($answer->text)->toMatch('/## Tre\nSolo contenuti tardivi\. \[\d+\] \[\d+\]/u')
        ->and($answer->text)->toContain('Fatto 8.')->not->toContain('Fatto 8. [')
        ->and($answer->text)->not->toContain(__('ai.analysis.no_content', [], 'it'))
        ->and(array_column($answer->citations, 'reference'))->toBe(analysisReferences([1, 2, 3, 4, 9, 10, 11, 12, 20, 21]));

    expectAnalysisMarkersResolve($answer);
});

it('drops whole trailing sentences to fit the limit, keeps the coverage and cites only what is shown', function (): void {
    $sentences = array_map(static fn (int $n): array => ["Una frase lunga numero {$n} che spiega il punto.", [1 + $n % 3]], range(1, 200));
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        ['politica' => $sentences, 'economia' => array_map(static fn (array $sentence): array => [$sentence[0], [4]], $sentences)],
        $sentences,
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1, 2, 3]), analysisEvidence('economia', [4])]);

    expect(mb_strlen($answer->text))->toBeLessThanOrEqual(8000)
        ->and(mb_strlen($answer->text))->toBeGreaterThan(7800)
        ->and($answer->text)->not->toContain('…')
        ->and($answer->text)->toContain('Una frase lunga numero 1 che spiega il punto. [1]')
        ->and($answer->text)->not->toContain('numero 200 ')
        ->and($answer->text)->toEndWith("- Politica: 3 contenuti\n- Economia: 1 contenuti")
        ->and($answer->text)->toContain('## Confronto');

    expectAnalysisMarkersResolve($answer);
});

it('cuts a single sentence longer than its share and keeps its sources', function (): void {
    $long = str_repeat('parola ', 2000);
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        ['politica' => [[$long, [1, 2]]], 'economia' => [['Breve.', [3]]]],
        [['Confronto.', [3]]],
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1, 2]), analysisEvidence('economia', [3])]);

    expect(mb_strlen($answer->text))->toBeLessThanOrEqual(8000)
        ->and($answer->text)->toMatch('/[a-z]… \[1\] \[2\]\n\n## Economia/u')
        ->and($answer->text)->toContain('Breve. [3]')
        ->and($answer->citations)->toHaveCount(3);

    expectAnalysisMarkersResolve($answer);
});

it('never drops the sentences a text relies on, under a tight limit', function (): void {
    config()->set('ai.features.guardrails.in_app_max_output_length', 230);
    $politica = array_map(static fn (int $n): array => ["Una frase lunga numero {$n} sulla politica.", [1]], range(1, 50));
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        [
            'politica' => $politica,
            'economia' => [['From an economic angle the picture is mixed.', []], ['Tariffs cut exports.', [4]]],
        ],
        [['Overall the readings differ.', []], ['Both see trade effects.', [1, 4]]],
    )])->write('Question', 'en', [analysisEvidence('politica', [1, 2, 3]), analysisEvidence('economia', [4])]);

    expect(mb_strlen($answer->text))->toBeLessThanOrEqual(230)
        ->and($answer->text)->toMatch('/## Economia\n[^\n]*\[\d+\]/u')
        ->and($answer->text)->toMatch('/## Comparison\n[^\n]*\[\d+\]/u')
        ->and($answer->text)->toContain('Tariffs cut exports.')
        ->and($answer->text)->not->toContain(__('ai.analysis.no_content', [], 'en'));

    expectAnalysisMarkersResolve($answer);
});

it('drops sentences of a text that still has some before cutting a single long sentence', function (): void {
    $long = mb_rtrim(str_repeat('parola ', 1000));
    $many = array_map(static fn (int $n): array => ["Frase breve numero {$n} qui.", [2]], range(1, 120));
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(
        ['politica' => [[$long, [1]]], 'economia' => $many],
        [['Confronto.', [1, 2]]],
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1]), analysisEvidence('economia', [2])]);

    expect(mb_strlen($answer->text))->toBeLessThanOrEqual(8000)
        ->and($answer->text)->toContain($long . ' [1]')
        ->and($answer->text)->not->toContain('…')
        ->and($answer->text)->toContain('Frase breve numero 1 qui. [2]')
        ->and($answer->text)->not->toContain('numero 120 ');

    expectAnalysisMarkersResolve($answer);
});

it('numbers the contents across perspectives and frames them as untrusted data', function (): void {
    analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(['politica' => [['a', [1]]]], [['b', [1]]])], $provider)
        ->write('Domanda', 'it', [analysisEvidence('politica', [1]), analysisEvidence('economia', [1, 2])]);

    $message = (string) $provider->getRecorded()[0]->messages[0]->getContent();

    expect($message)->toContain('<analysis_evidence>')->toContain('untrusted_application_data')->toContain('Question: Domanda')
        ->and(mb_substr_count($message, '"n":1'))->toBe(2)
        ->and($message)->toContain('"n":2')->not->toContain('"n":3');
});

it('returns null instead of throwing when the call fails or the answer is not an analysis', function (string ...$replies): void {
    expect(analysisWriterAnswering(array_values($replies))->write('Domanda', 'it', [analysisEvidence('politica', [1])]))->toBeNull();
})->with([
    'the model is down' => [],
    'not json' => ['not json'],
    'a section whose sentences are plain strings' => ['{"sections":[{"key":"politica","sentences":["Testo [1]."]}],"comparison":[]}'],
]);

it('keeps the text under the output limit of the guardrails when it is lower than its own', function (mixed $limit, int $expected): void {
    config()->set('ai.features.guardrails.in_app_max_output_length', $limit);
    $sentences = array_map(static fn (int $n): array => ["Una frase lunga che cita {$n}.", [1]], range(1, 400));
    $answer = analysisWriterAnswering([PerspectiveAnalysisFixtures::writerReply(['politica' => $sentences, 'economia' => $sentences], $sentences)])
        ->write('Domanda', 'it', [analysisEvidence('politica', [1, 2]), analysisEvidence('economia', [3])]);

    expect(mb_strlen($answer->text))->toBeLessThanOrEqual($expected)
        ->and(mb_strlen($answer->text))->toBeGreaterThan($expected - 200)
        ->and($answer->text)->toEndWith("- Politica: 2 contenuti\n- Economia: 1 contenuti");

    expectAnalysisMarkersResolve($answer);
})->with([
    'lower' => [3000, 3000],
    'numeric string' => ['2500', 2500],
    'higher' => [20000, 8000],
    'not numeric' => ['many', 8000],
    'not set' => [null, 8000],
]);
