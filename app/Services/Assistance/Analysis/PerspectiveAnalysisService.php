<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance\Analysis;

use function ai_config_bool;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentCitationMapper;
use Laraplate\AI\Services\ApplicationContent\ApplicationContentToolProvider;
use Laraplate\AI\Services\Assistance\AssistanceGuardrailPipeline;
use Laraplate\AI\Services\Assistance\AssistantAccessContext;
use Laraplate\AI\Services\Assistance\AssistantPromptContext;
use Laraplate\AI\Services\Assistance\History\ConversationHistory;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalService;
use Laraplate\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderRegistryInterface;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesVariantRetrieval;
use Laraplate\Core\ApplicationContent\Data\AnalysisPerspective;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentHit;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentResult;
use Laraplate\Core\Search\Services\SearchCostGuard;
use Throwable;

/**
 * Answers a question by perspectives over the one content source the content tool would choose for it:
 * plan the perspectives, retrieve the contents of each, write the answer. Every content found passes the
 * context guardrails as the content tool's result does before the model reads it, and a content they
 * refuse is dropped. Whatever stops it is a reason string, never an exception, so the turn answers
 * normally and says why. One analysis counts as one `deep` search of the person.
 *
 * The reasons: `disabled` (the setting is off), `rate_limited` (no `deep` search left, or the allowance
 * could not be read), `source_unavailable` (no source the person may read supports it, or choosing it
 * failed), `planner_failed`, `no_evidence` (no perspective kept a content), `writer_failed`, and
 * `unsafe_output`, which the caller gives when the written analysis fails the output or citation
 * guardrails.
 */
final readonly class PerspectiveAnalysisService
{
    public const string DISABLED = 'disabled';

    public const string RATE_LIMITED = 'rate_limited';

    public const string SOURCE_UNAVAILABLE = 'source_unavailable';

    public const string PLANNER_FAILED = 'planner_failed';

    public const string NO_EVIDENCE = 'no_evidence';

    public const string WRITER_FAILED = 'writer_failed';

    /**
     * The written analysis failed the guardrails of the answer; given by the caller that validates it.
     */
    public const string UNSAFE_OUTPUT = 'unsafe_output';

    private const string POLICY_VERSION = 'perspective-analysis-v1';

    public function __construct(
        private ApplicationContentToolProvider $sources,
        private ApplicationContentRetrievalProviderRegistryInterface $providers,
        private ApplicationContentRetrievalService $retrieval,
        private SearchCostGuard $costGuard,
        private AnalysisPlanner $planner,
        private PerspectiveRetriever $retriever,
        private AnalysisWriter $writer,
        private AssistanceGuardrailPipeline $guardrails,
        private ApplicationContentCitationMapper $citations,
    ) {}

    /**
     * The source is chosen for the question as asked, or, when that names none, for the latest earlier
     * question of the person that does; the floor of the retrieval and the writer use the question the
     * planner rewrote to stand alone from `$recentTurns`.
     *
     * @param  list<array{speaker: string, content: string}>  $recentTurns  the earlier turns of the conversation, as {@see ConversationHistory::recentTurns()} gives them; empty when conversation memory is off
     * @return AnalysisAnswer|string the answer, or why there is none: one of the reason constants
     */
    public function analyze(Request $request, AssistantAccessContext $access, string $question, array $recentTurns = []): AnalysisAnswer|string
    {
        if (! ai_config_bool('ai.features.analysis.enabled', false)) {
            return self::DISABLED;
        }

        try {
            $allowed = $this->costGuard->allowsDeep($this->person($request, $access));
        } catch (Throwable $exception) {
            report($exception);

            return self::RATE_LIMITED;
        }

        if (! $allowed) {
            return self::RATE_LIMITED;
        }

        $selected = $this->selectSource($access, $question, $recentTurns);

        if (! is_array($selected)) {
            return self::SOURCE_UNAVAILABLE;
        }

        [$source, $configured] = $selected;
        $plan = $this->planner->plan($question, $access->locale, $configured, $recentTurns);

        if (! $plan instanceof AnalysisPlan) {
            return self::PLANNER_FAILED;
        }

        $evidence = $this->screened($this->retriever->retrieve($request, $source, $plan->question, $access->locale, $plan));

        if (! array_any($evidence, static fn (PerspectiveEvidence $perspective): bool => $perspective->hits !== [])) {
            return self::NO_EVIDENCE;
        }

        $answer = $this->writer->write($plan->question, $access->locale, $evidence);

        if (! $answer instanceof AnalysisAnswer) {
            return self::WRITER_FAILED;
        }

        return new AnalysisAnswer($answer->text, $answer->citations, $answer->coverage, $this->degraded($evidence));
    }

    /**
     * The source the content tool would choose and the perspectives it declares; null when there is none
     * that retrieves with variants, or choosing it failed. When the question chooses none, the earlier
     * questions of the person are tried, the latest first, and the first that chooses a source wins.
     *
     * @param  list<array{speaker: string, content: string}>  $recent_turns
     * @return array{0: string, 1: list<AnalysisPerspective>}|null
     */
    private function selectSource(AssistantAccessContext $access, string $question, array $recent_turns): ?array
    {
        try {
            $source = $this->sources->selectSource($access, $question);

            foreach (array_reverse($recent_turns) as $turn) {
                if ($source !== null) {
                    break;
                }

                if ($turn['speaker'] === 'person') {
                    $source = $this->sources->selectSource($access, $turn['content']);
                }
            }

            if ($source === null || ! $this->providers->providerFor($source) instanceof ProvidesVariantRetrieval) {
                return null;
            }

            return [$source, $this->retrieval->analysisPerspectives($source)];
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * The evidence with the contents the context guardrails refuse dropped: each content is checked as the
     * citation and the result the content tool would give the model for it.
     *
     * @param  list<PerspectiveEvidence>  $evidence
     * @return list<PerspectiveEvidence>
     */
    private function screened(array $evidence): array
    {
        $safe = [];
        $screened = [];

        foreach ($evidence as $item) {
            $hits = [];

            foreach ($item->hits as $hit) {
                $safe[$hit->id] ??= $this->isSafe($hit);

                if ($safe[$hit->id]) {
                    $hits[] = $hit;
                }
            }

            $screened[] = new PerspectiveEvidence($item->perspective, $hits, $item->rounds, $item->degraded);
        }

        return $screened;
    }

    private function isSafe(ApplicationContentHit $hit): bool
    {
        $result = new ApplicationContentResult($hit->source, [$hit], $hit->strategy, false);

        try {
            $this->guardrails->validateContext(new AssistantPromptContext(
                policyVersion: self::POLICY_VERSION,
                presentationPreferences: [],
                safeCitations: $this->citations->citationsFor($result),
                authorizedResults: $this->citations->resultsFor($result),
            ));

            return true;
        } catch (Throwable $exception) {
            Log::notice('Analysis content dropped by the context guardrails', [
                'source' => $hit->source,
                'exception' => $exception::class,
            ]);

            return false;
        }
    }

    /**
     * The person whose `deep` allowance the analysis spends, keyed as a search keys it.
     */
    private function person(Request $request, AssistantAccessContext $access): string
    {
        $identifier = $request->user()?->getAuthIdentifier();

        return 'user:' . (is_scalar($identifier) ? (string) $identifier : (string) $access->userId);
    }

    /**
     * Every degradation of the perspectives, once, in the order first seen.
     *
     * @param  list<PerspectiveEvidence>  $evidence
     * @return list<string>
     */
    private function degraded(array $evidence): array
    {
        $degraded = array_merge([], ...array_map(static fn (PerspectiveEvidence $perspective): array => $perspective->degraded, $evidence));

        return array_values(array_unique($degraded));
    }
}
