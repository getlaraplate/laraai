<?php

declare(strict_types=1);

use Modules\AI\Ai\Agents\ChatAgent;
use Modules\AI\Services\Assistance\Analysis\AnalysisAnswer;
use Modules\AI\Services\Assistance\Analysis\AnalysisWriter;
use Modules\AI\Services\Assistance\Analysis\PerspectiveEvidence;
use Modules\AI\Services\Assistance\Analysis\PlannedPerspective;
use Modules\AI\Tests\Stubs\Analysis\ScriptedPerspectiveProvider;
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
 * @param  array<string, string>  $sections  perspective key => text
 */
function analysisWriterReply(array $sections, string $comparison): string
{
    $entries = [];

    foreach ($sections as $key => $text) {
        $entries[] = ['key' => $key, 'text' => $text];
    }

    return json_encode(['sections' => $entries, 'comparison' => $comparison], JSON_THROW_ON_ERROR);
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

it('keeps the markers of existing contents and drops the others', function (): void {
    $answer = analysisWriterAnswering([analysisWriterReply(
        ['politica' => 'Il governo agisce [1] e [7].', 'economia' => 'Il PIL cresce [2].'],
        'Le due letture concordano [1][2].',
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1, 2, 3]), analysisEvidence('economia', [4, 5])]);

    expect($answer)->toBeInstanceOf(AnalysisAnswer::class)
        ->and($answer->text)->toContain('Il governo agisce [1] e.')
        ->and($answer->text)->not->toContain('[7]')
        ->and($answer->text)->toContain('## Politica')->toContain('## Confronto')->toContain('## Copertura');
});

it('replaces a section without a valid marker and a missing perspective with the no-content sentence', function (): void {
    $answer = analysisWriterAnswering([analysisWriterReply(
        ['politica' => 'Nessuna fonte qui.', 'economia' => 'Solo un marker finto [9].'],
        'Confronto [1].',
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1]), analysisEvidence('economia', [2]), analysisEvidence('societa', [3])]);

    $sentence = __('ai.analysis.no_content', [], 'it');

    expect(mb_substr_count($answer->text, $sentence))->toBe(3);
});

it('marks a proposed perspective', function (): void {
    $answer = analysisWriterAnswering([analysisWriterReply(['militare' => 'Testo [1].'], 'Confronto [1].')])
        ->write('Domanda', 'it', [analysisEvidence('militare', [1], proposed: true)]);

    expect($answer->text)->toContain('## Militare (proposta)');
});

it('lists every perspective in the coverage with its count, even when its section is empty', function (): void {
    $answer = analysisWriterAnswering([analysisWriterReply(['politica' => 'Testo [1].'], 'Confronto [1].')])
        ->write('Domanda', 'en', [analysisEvidence('politica', [1, 2]), analysisEvidence('economia', [], proposed: true)]);

    expect($answer->text)->toContain("- Politica: 2 contents\n- Economia: 0 contents")
        ->and(array_map(static fn (array $entry): int => $entry['contents'], $answer->coverage))->toBe([2, 0])
        ->and($answer->coverage[1]['proposed'])->toBeTrue()
        ->and($answer->coverage[0]['references'])->toHaveCount(2)
        ->and($answer->coverage[0]['rounds'])->toBe(1);
});

it('cites only the contents used, once each, in order of first use, with a content shared by perspectives numbered once', function (): void {
    $answer = analysisWriterAnswering([analysisWriterReply(
        ['politica' => 'Prima [3] poi [1] ancora [3].', 'economia' => 'Condiviso [2].'],
        'Confronto [1].',
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1, 2, 3]), analysisEvidence('economia', [3, 4])]);

    $expected = array_map(
        static fn (int $key): string => ScriptedPerspectiveProvider::hit($key)->canonicalReference,
        [3, 1, 2],
    );

    expect(array_column($answer->citations, 'reference'))->toBe($expected)
        ->and($answer->citations[0]['kind'])->toBe('content');
});

it('cites at most ten contents', function (): void {
    $markers = implode(' ', array_map(static fn (int $n): string => "[{$n}]", range(1, 12)));
    $answer = analysisWriterAnswering([analysisWriterReply(['politica' => "Testo {$markers}"], 'Confronto [1].')])
        ->write('Domanda', 'en', [analysisEvidence('politica', range(1, 12))]);

    expect($answer->citations)->toHaveCount(10);
});

it('cuts a long answer under the limit and keeps the coverage', function (): void {
    $long = str_repeat('Una frase lunga che cita [1]. ', 400);
    $answer = analysisWriterAnswering([analysisWriterReply(['politica' => $long, 'economia' => $long], $long)])
        ->write('Domanda', 'it', [analysisEvidence('politica', [1, 2]), analysisEvidence('economia', [3])]);

    expect(mb_strlen($answer->text))->toBeLessThanOrEqual(8000)
        ->and($answer->text)->toEndWith("- Politica: 2 contenuti\n- Economia: 1 contenuti")
        ->and($answer->text)->toContain('## Confronto');
});

it('numbers the contents across perspectives and frames them as untrusted data', function (): void {
    analysisWriterAnswering([analysisWriterReply(['politica' => 'a [1]'], 'b [1]')], $provider)
        ->write('Domanda', 'it', [analysisEvidence('politica', [1]), analysisEvidence('economia', [1, 2])]);

    $message = (string) $provider->getRecorded()[0]->messages[0]->getContent();

    expect($message)->toContain('<analysis_evidence>')->toContain('untrusted_application_data')
        ->and(mb_substr_count($message, '"n":1'))->toBe(2)
        ->and($message)->toContain('"n":2')->not->toContain('"n":3');
});

it('returns null instead of throwing when the call fails or the answer is not an analysis', function (): void {
    expect(analysisWriterAnswering([])->write('Domanda', 'it', [analysisEvidence('politica', [1])]))->toBeNull()
        ->and(analysisWriterAnswering(['not json'])->write('Domanda', 'it', [analysisEvidence('politica', [1])]))->toBeNull();
});

it('renumbers the markers in the order of the citations, so marker k names the k-th citation', function (): void {
    $answer = analysisWriterAnswering([analysisWriterReply(
        ['politica' => 'Prima [3] poi [1].', 'economia' => 'Condiviso [2].'],
        'Confronto [1][3].',
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1, 2, 3]), analysisEvidence('economia', [3, 4])]);

    expect($answer->text)->toContain('Prima [1] poi [2].')
        ->and($answer->text)->toContain('Condiviso [3].')
        ->and($answer->text)->toContain('Confronto [2][1].');

    preg_match_all('/\[(\d+)\]/u', $answer->text, $matches);

    foreach (array_unique(array_map(intval(...), $matches[1])) as $marker) {
        expect($answer->citations[$marker - 1] ?? null)->not->toBeNull();
    }

    expect(array_column($answer->citations, 'reference'))->toBe(array_map(
        static fn (int $key): string => ScriptedPerspectiveProvider::hit($key)->canonicalReference,
        [3, 1, 2],
    ));
});

it('removes the markers of the contents beyond the citation cap and empties a section left without one', function (): void {
    $markers = implode(' ', array_map(static fn (int $n): string => "[{$n}]", range(1, 10)));
    $answer = analysisWriterAnswering([analysisWriterReply(
        ['politica' => "Testo {$markers}", 'economia' => 'Altro [11] e [12].'],
        'Confronto [12].',
    )])->write('Domanda', 'en', [analysisEvidence('politica', range(1, 10)), analysisEvidence('economia', [11, 12])]);

    expect($answer->citations)->toHaveCount(10)
        ->and($answer->text)->toContain('[10]')
        ->and($answer->text)->not->toContain('[11]')->not->toContain('[12]')
        ->and($answer->text)->toContain("## Economia\n" . __('ai.analysis.no_content', [], 'en'))
        ->and($answer->text)->toContain("## Comparison\n" . __('ai.analysis.no_comparison', [], 'en'));
});

it('reads grouped markers as single ones and drops the numbers that name no content', function (): void {
    $answer = analysisWriterAnswering([analysisWriterReply(
        ['politica' => 'Insieme [2, 1].', 'economia' => 'Senza spazio [1,3] e oltre [3, 7].'],
        'Confronto [1 2].',
    )])->write('Domanda', 'it', [analysisEvidence('politica', [1, 2, 3]), analysisEvidence('economia', [4, 5])]);

    expect($answer->text)->toContain('Insieme [1] [2].')
        ->and($answer->text)->toContain('Senza spazio [2] [3] e oltre [3].')
        ->and($answer->text)->toContain('Confronto [2] [1].')
        ->and($answer->text)->not->toContain('[7]')
        ->and($answer->text)->not->toContain(__('ai.analysis.no_content', [], 'it'));
});

it('says no content supports the comparison when the comparison cites nothing', function (): void {
    $answer = analysisWriterAnswering([analysisWriterReply(['politica' => 'Testo [1].'], 'Nessuna fonte.')])
        ->write('Domanda', 'en', [analysisEvidence('politica', [1])]);

    expect($answer->text)->toContain("## Comparison\n" . __('ai.analysis.no_comparison', [], 'en'))
        ->and(mb_substr_count($answer->text, __('ai.analysis.no_content', [], 'en')))->toBe(0);
});

it('keeps the text under the output limit of the guardrails when it is lower than its own', function (mixed $limit, int $expected): void {
    config()->set('ai.features.guardrails.in_app_max_output_length', $limit);
    $long = str_repeat('Una frase lunga che cita [1]. ', 400);
    $answer = analysisWriterAnswering([analysisWriterReply(['politica' => $long, 'economia' => $long], $long)])
        ->write('Domanda', 'it', [analysisEvidence('politica', [1, 2]), analysisEvidence('economia', [3])]);

    expect(mb_strlen($answer->text))->toBeLessThanOrEqual($expected)
        ->and(mb_strlen($answer->text))->toBeGreaterThan($expected - 200)
        ->and($answer->text)->toEndWith("- Politica: 2 contenuti\n- Economia: 1 contenuti");
})->with([
    'lower' => [3000, 3000],
    'numeric string' => ['2500', 2500],
    'higher' => [20000, 8000],
    'not numeric' => ['many', 8000],
    'not set' => [null, 8000],
]);
