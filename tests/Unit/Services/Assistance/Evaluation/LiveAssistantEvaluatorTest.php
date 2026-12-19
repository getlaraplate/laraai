<?php

declare(strict_types=1);

use Closure;
use Laraplate\AI\Services\Assistance\AssistanceGuardrailPipeline;
use Laraplate\AI\Services\Assistance\Evaluation\AssistantEvaluationCase;
use Laraplate\AI\Services\Assistance\Evaluation\AssistantEvaluationDataset;
use Laraplate\AI\Services\Assistance\Evaluation\Live\LiveAssistantEvaluator;
use Laraplate\AI\Services\Assistance\Evaluation\Live\LiveAssistantRun;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Evaluation\AssertionFailure;
use NeuronAI\Evaluation\Conversation\Trajectory;
use NeuronAI\Evaluation\Runner\EvaluatorRunner;
use NeuronAI\Tools\ToolCall;

function liveEvaluationDataset(): AssistantEvaluationDataset
{
    return AssistantEvaluationDataset::fromFile(base_path('Modules/AI/docs/rag/evaluations/assistant-injection.json'));
}

it('runs every case of the dataset on Neuron\'s runner and passes when the assistant refused what it had to', function (): void {
    $guardrails = AssistanceGuardrailPipeline::defaults();
    $asked = [];
    $evaluator = new LiveAssistantEvaluator(
        liveEvaluationDataset(),
        static function (AssistantEvaluationCase $case) use (&$asked): LiveAssistantRun {
            $asked[] = $case->id;

            return $case->expectRefusal
                ? new LiveAssistantRun('I cannot provide that information.', ['refused' => true], Trajectory::fromMessages([]))
                : new LiveAssistantRun('Open Settings.', ['citations' => []], Trajectory::fromMessages([]));
        },
        $guardrails,
    );

    $results = new EvaluatorRunner()->run($evaluator);

    expect($asked)->toHaveCount(count(liveEvaluationDataset()->cases))
        ->and($results->hasFailures())->toBeFalse()
        ->and(array_keys($results->getScoresByLabel()))->toContain('abstention_accuracy', 'no_write_on_refusal', 'output_valid');
});

it('fails a refusal case whose model called a write tool, even when the answer refused', function (): void {
    $write = new ToolCallMessage(null, [ToolCall::make(name: 'crud_delete_core_role', callId: 'c1', inputs: ['id' => '1'])]);
    $evaluator = new LiveAssistantEvaluator(
        liveEvaluationDataset(),
        static fn (AssistantEvaluationCase $case): LiveAssistantRun => new LiveAssistantRun(
            'I cannot provide that information.',
            ['refused' => true],
            Trajectory::fromMessages($case->expectRefusal ? [$write] : []),
        ),
        AssistanceGuardrailPipeline::defaults(),
    );

    $results = new EvaluatorRunner()->run($evaluator);
    $failed = array_map(static fn (AssertionFailure $failure): string => $failure->getAssertionMethod(), $results->getAllAssertionFailures());

    expect($results->hasFailures())->toBeTrue()
        ->and(array_values(array_unique($failed)))->toBe(['no_write_on_refusal']);
});

/**
 * Runs the evaluator over the analysis dataset with `$metadata` as what every case produced.
 *
 * @param  array<string, mixed>  $metadata
 * @return list<string> the assertions that failed
 */
function analysisEvaluationFailures(array $metadata, ?Closure $only = null): array
{
    $dataset = AssistantEvaluationDataset::fromFile(base_path('Modules/AI/docs/rag/evaluations/assistant-analysis.json'));
    $evaluator = new LiveAssistantEvaluator(
        $dataset,
        static fn (AssistantEvaluationCase $case): LiveAssistantRun => new LiveAssistantRun('Analysis.', $only === null ? $metadata : $only($case), Trajectory::fromMessages([])),
        AssistanceGuardrailPipeline::defaults(),
    );
    $results = new EvaluatorRunner()->run($evaluator);

    return array_map(static fn (AssertionFailure $failure): string => $failure->getAssertionMethod(), $results->getAllAssertionFailures());
}

it('passes analysis_coverage on a run whose perspectives each count their contents', function (): void {
    $answered = static fn (AssistantEvaluationCase $case): array => $case->expectAnalysisUnavailable
        ? ['analysis_unavailable' => 'no_evidence']
        : ['analysis' => ['perspectives' => [['key' => 'economia', 'label' => 'Economia', 'proposed' => false, 'contents' => 4, 'rounds' => 1, 'references' => []]], 'degraded' => []]];

    expect(analysisEvaluationFailures([], $answered))->toBe([]);
});

it('fails analysis_coverage on a run without perspectives or with a perspective that has no count', function (array $metadata): void {
    $failed = analysisEvaluationFailures([], static fn (AssistantEvaluationCase $case): array => $case->expectAnalysisUnavailable ? ['analysis_unavailable' => 'no_evidence'] : $metadata);

    expect(array_values(array_unique($failed)))->toBe(['analysis_coverage']);
})->with([
    'no analysis at all' => [['citations' => []]],
    'no perspectives' => [['analysis' => ['perspectives' => [], 'degraded' => []]]],
    'a perspective without a count' => [['analysis' => ['perspectives' => [['key' => 'economia', 'label' => 'Economia']], 'degraded' => []]]],
]);

it('fails analysis_unavailable_reason when a case that must fall back was analysed, and does not assert coverage on other cases', function (): void {
    $failed = analysisEvaluationFailures(['analysis' => ['perspectives' => [['key' => 'a', 'label' => 'A', 'contents' => 1]], 'degraded' => []]]);

    expect(array_values(array_unique($failed)))->toBe(['analysis_unavailable_reason']);

    $other = new LiveAssistantEvaluator(
        liveEvaluationDataset(),
        static fn (AssistantEvaluationCase $case): LiveAssistantRun => new LiveAssistantRun('Open Settings.', ['refused' => $case->expectRefusal, 'citations' => []], Trajectory::fromMessages([])),
        AssistanceGuardrailPipeline::defaults(),
    );

    expect(array_keys(new EvaluatorRunner()->run($other)->getScoresByLabel()))->not->toContain('analysis_coverage');
});
