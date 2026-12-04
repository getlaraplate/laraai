<?php

declare(strict_types=1);

namespace Modules\AI\Services\Assistance\Analysis;

use function ai_config_bool;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\AI\Services\ApplicationContent\ApplicationContentToolProvider;
use Modules\AI\Services\Assistance\AssistantAccessContext;
use Modules\Core\ApplicationContent\ApplicationContentRetrievalService;
use Modules\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderRegistryInterface;
use Modules\Core\ApplicationContent\Contracts\ProvidesVariantRetrieval;
use Modules\Core\Search\Services\SearchCostGuard;
use Throwable;

/**
 * Answers a question by perspectives over the one content source the content tool would choose for it:
 * plan the perspectives, retrieve the contents of each, write the answer. Whatever stops it is a reason
 * string, never an exception, so the turn answers normally and says why. One analysis counts as one
 * `deep` search of the person.
 */
final readonly class PerspectiveAnalysisService
{
    public const string DISABLED = 'disabled';

    public const string RATE_LIMITED = 'rate_limited';

    public const string SOURCE_UNAVAILABLE = 'source_unavailable';

    public const string PLANNER_FAILED = 'planner_failed';

    public const string NO_EVIDENCE = 'no_evidence';

    public const string WRITER_FAILED = 'writer_failed';

    public function __construct(
        private ApplicationContentToolProvider $sources,
        private ApplicationContentRetrievalProviderRegistryInterface $providers,
        private ApplicationContentRetrievalService $retrieval,
        private SearchCostGuard $costGuard,
        private AnalysisPlanner $planner,
        private PerspectiveRetriever $retriever,
        private AnalysisWriter $writer,
    ) {}

    /**
     * @return AnalysisAnswer|string the answer, or why there is none: one of the reason constants
     */
    public function analyze(Request $request, AssistantAccessContext $access, string $question): AnalysisAnswer|string
    {
        if (! ai_config_bool('ai.features.analysis.enabled', false)) {
            return self::DISABLED;
        }

        if (! $this->costGuard->allowsDeep($this->person($request, $access))) {
            return self::RATE_LIMITED;
        }

        $source = $this->sources->selectSource($access, $question);

        if ($source === null || ! $this->providers->providerFor($source) instanceof ProvidesVariantRetrieval) {
            return self::SOURCE_UNAVAILABLE;
        }

        try {
            $configured = $this->retrieval->analysisPerspectives($source);
        } catch (Throwable $exception) {
            Log::warning('Analysis perspectives unavailable; the question is answered normally', [
                'source' => $source,
                'exception' => $exception::class,
            ]);

            return self::SOURCE_UNAVAILABLE;
        }

        $plan = $this->planner->plan($question, $access->locale, $configured);

        if (! $plan instanceof AnalysisPlan) {
            return self::PLANNER_FAILED;
        }

        $evidence = $this->retriever->retrieve($request, $source, $question, $access->locale, $plan);

        if (! array_any($evidence, static fn (PerspectiveEvidence $perspective): bool => $perspective->hits !== [])) {
            return self::NO_EVIDENCE;
        }

        $answer = $this->writer->write($question, $access->locale, $evidence);

        if (! $answer instanceof AnalysisAnswer) {
            return self::WRITER_FAILED;
        }

        return new AnalysisAnswer($answer->text, $answer->citations, $answer->coverage, $this->degraded($evidence));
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
