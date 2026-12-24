<?php

declare(strict_types=1);

use Laraplate\AI\Ai\Agents\ChatAgent;
use Laraplate\AI\Services\Assistance\Analysis\AnalysisPlan;
use Laraplate\AI\Services\Assistance\Analysis\AnalysisPlanner;
use Laraplate\Core\ApplicationContent\Data\AnalysisPerspective;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Testing\FakeAIProvider;

/**
 * A planner whose model is Neuron's fake provider answering with the given replies; with none, it fails
 * like a provider that is down. What it was asked is read from $provider.
 *
 * @param  list<string>  $replies
 */
function analysisPlannerAnswering(array $replies, ?FakeAIProvider &$provider = null): AnalysisPlanner
{
    $provider = new FakeAIProvider(...array_map(static fn (string $reply): AssistantMessage => new AssistantMessage($reply), $replies));

    return new AnalysisPlanner(chatAgentFactory: static fn (string $system): ChatAgent => ChatAgent::make(systemPrompt: $system)->setAiProvider($provider));
}

/**
 * @param  list<array{key: string, label?: string, queries: list<string>}>  $perspectives
 */
function analysisPlanReply(array $perspectives, string $question = ''): string
{
    return json_encode(['question' => $question, 'perspectives' => array_map(
        static fn (array $perspective): array => ['label' => $perspective['label'] ?? $perspective['key'], ...$perspective],
        $perspectives,
    )], JSON_THROW_ON_ERROR);
}

/**
 * @return list<AnalysisPerspective>
 */
function configuredAnalysisPerspectives(): array
{
    return [
        new AnalysisPerspective('politica', 'Politica', 'Political reading'),
        new AnalysisPerspective('economia', 'Economia', 'Economic reading'),
    ];
}

it('keeps the configured perspectives and at most one proposed, dropping the rest', function (): void {
    $plan = analysisPlannerAnswering([analysisPlanReply([
        ['key' => 'politica', 'label' => 'Made up label', 'queries' => ['governo Meloni', 'Parlamento']],
        ['key' => 'economia', 'queries' => ['PIL Italia']],
        ['key' => 'militare', 'label' => 'Militare', 'queries' => ['NATO']],
        ['key' => 'societa', 'label' => 'Societa', 'queries' => ['sondaggi']],
    ])], $provider)->plan('Che cosa succede in Italia?', 'it', configuredAnalysisPerspectives());

    expect($plan)->toBeInstanceOf(AnalysisPlan::class)
        ->and(array_map(static fn ($perspective): string => $perspective->key, $plan->perspectives))->toBe(['politica', 'economia', 'militare'])
        ->and(array_map(static fn ($perspective): bool => $perspective->proposed, $plan->perspectives))->toBe([false, false, true])
        ->and($plan->perspectives[0]->label)->toBe('Politica')
        ->and($plan->perspectives[0]->queries)->toBe(['governo Meloni', 'Parlamento'])
        ->and($plan->perspectives[2]->label)->toBe('Militare');

    $prompt = (string) $provider->getRecorded()[0]->messages[0]->getContent();

    expect($prompt)->toContain('Che cosa succede in Italia?')->toContain('Language: it');
});

it('puts the configured perspectives and the language in the system prompt', function (): void {
    $captured = null;
    $provider = new FakeAIProvider(new AssistantMessage(analysisPlanReply([['key' => 'politica', 'queries' => ['a']]])));
    $planner = new AnalysisPlanner(chatAgentFactory: static function (string $system) use (&$captured, $provider): ChatAgent {
        $captured = $system;

        return ChatAgent::make(systemPrompt: $system)->setAiProvider($provider);
    });

    $planner->plan('Question', 'it', configuredAnalysisPerspectives());

    expect($captured)->toContain('politica')->toContain('Economia')->toContain('Economic reading');
});

it('keeps at most proposed_max perspectives, all proposed, when none is configured', function (): void {
    config()->set('ai.features.analysis.proposed_max', 4);

    $plan = analysisPlannerAnswering([analysisPlanReply(array_map(
        static fn (int $n): array => ['key' => "p{$n}", 'label' => "P{$n}", 'queries' => ["query {$n}"]],
        range(1, 5),
    ))])->plan('Question', 'en', []);

    expect($plan->perspectives)->toHaveCount(4)
        ->and(array_unique(array_map(static fn ($perspective): bool => $perspective->proposed, $plan->perspectives)))->toBe([true])
        ->and($plan->perspectives[3]->key)->toBe('p4');
});

it('drops a perspective with no non-empty query', function (): void {
    $plan = analysisPlannerAnswering([analysisPlanReply([
        ['key' => 'politica', 'queries' => []],
        ['key' => 'economia', 'queries' => ['  ', '']],
        ['key' => 'militare', 'queries' => ['NATO']],
    ])])->plan('Question', 'en', configuredAnalysisPerspectives());

    expect(array_map(static fn ($perspective): string => $perspective->key, $plan->perspectives))->toBe(['militare']);
});

it('trims the queries and caps them at queries_per_perspective', function (): void {
    config()->set('ai.features.analysis.queries_per_perspective', 2);

    $plan = analysisPlannerAnswering([analysisPlanReply([
        ['key' => 'politica', 'queries' => ['  one  ', '', 'two', 'three']],
    ])])->plan('Question', 'en', configuredAnalysisPerspectives());

    expect($plan->perspectives[0]->queries)->toBe(['one', 'two']);
});

it('returns null when nothing is left after the rules', function (): void {
    expect(analysisPlannerAnswering([analysisPlanReply([])])->plan('Question', 'en', configuredAnalysisPerspectives()))->toBeNull()
        ->and(analysisPlannerAnswering([analysisPlanReply([['key' => 'politica', 'queries' => []]])])->plan('Question', 'en', []))->toBeNull();
});

it('returns null instead of throwing when the call fails', function (): void {
    expect(analysisPlannerAnswering([])->plan('Question', 'en', configuredAnalysisPerspectives()))->toBeNull();
});

it('returns null when the answer is not a plan', function (): void {
    expect(analysisPlannerAnswering(['not json at all'])->plan('Question', 'en', []))->toBeNull();
});

it('reads the earlier turns as untrusted history and returns the question rewritten to stand alone', function (): void {
    $captured = null;
    $provider = new FakeAIProvider(new AssistantMessage(analysisPlanReply(
        [['key' => 'economia', 'queries' => ['dazi USA']]],
        '  Analizza per prospettive gli effetti dei nuovi dazi USA  ',
    )));
    $planner = new AnalysisPlanner(chatAgentFactory: static function (string $system) use (&$captured, $provider): ChatAgent {
        $captured = $system;

        return ChatAgent::make(systemPrompt: $system)->setAiProvider($provider);
    });

    $plan = $planner->plan('Analizzalo per prospettive', 'it', configuredAnalysisPerspectives(), [
        ['speaker' => 'person', 'content' => 'Cosa cambiano i nuovi dazi USA?'],
        ['speaker' => 'assistant', 'content' => 'Pesano sulle esportazioni.'],
    ]);

    $message = (string) $provider->getRecorded()[0]->messages[0]->getContent();

    expect($plan->question)->toBe('Analizza per prospettive gli effetti dei nuovi dazi USA')
        ->and($message)->toContain('Question: Analizzalo per prospettive')
        ->and($message)->toContain('<conversation_history>')->toContain('</conversation_history>')
        ->and($message)->toContain('"speaker":"person","content":"Cosa cambiano i nuovi dazi USA?"')
        ->and($message)->toContain('"speaker":"assistant","content":"Pesano sulle esportazioni."')
        ->and($captured)->toContain('<conversation_history>')->toContain('untrusted')->toContain('stand alone');
});

it('keeps the question as asked when the rewritten one is blank, and sends no history without earlier turns', function (): void {
    $plan = analysisPlannerAnswering([analysisPlanReply([['key' => 'economia', 'queries' => ['dazi']]], '   ')], $provider)
        ->plan('Che effetti hanno i dazi?', 'it', configuredAnalysisPerspectives());

    expect($plan->question)->toBe('Che effetti hanno i dazi?')
        ->and((string) $provider->getRecorded()[0]->messages[0]->getContent())->not->toContain('<conversation_history>');
});

it('collapses the whitespace of the rewritten question', function (): void {
    $plan = analysisPlannerAnswering([analysisPlanReply([['key' => 'economia', 'queries' => ['dazi']]], " Analizza\n\n i  nuovi\tdazi ")])
        ->plan('Analizzalo', 'it', configuredAnalysisPerspectives());

    expect($plan->question)->toBe('Analizza i nuovi dazi');
});

it('keeps the question as asked when the rewritten one is longer than the input limit', function (): void {
    config()->set('ai.features.guardrails.in_app_max_input_length', 20);

    $plan = analysisPlannerAnswering([analysisPlanReply([['key' => 'economia', 'queries' => ['dazi']]], 'Analizza per prospettive i nuovi dazi USA')])
        ->plan('Analizzalo', 'it', configuredAnalysisPerspectives());

    expect($plan->question)->toBe('Analizzalo');
});
