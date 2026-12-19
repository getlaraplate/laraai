<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance\Analysis;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laraplate\AI\Ai\SelfHosted\AiServers;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalService;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentHit;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentQuery;
use Laraplate\Core\Search\Contracts\IReranker;
use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;
use Throwable;

/**
 * Retrieves the contents of each perspective of a plan with the variant retrieval of the source, keeps
 * the ones that pass a floor against the person's question, and runs one more round for a perspective
 * with too few contents, with the most frequent entities of everything found so far that no query of the
 * perspective already names (an entity is skipped when one contains its name as a whole word, ignoring
 * case). A perspective whose
 * retrieval fails stays empty and the others go on. With no rerank server, or a reranker that fails, no
 * floor is applied and the perspective records `analysis_unanchored`. With no rerank server the coverage
 * round does not run either: the retrieval drops the variants it cannot anchor, so the round would only
 * repeat the first query.
 */
final readonly class PerspectiveRetriever
{
    public const string UNANCHORED = 'analysis_unanchored';

    /**
     * Entities of the contents found that become the variants of the coverage round.
     */
    private const int COVERAGE_ENTITIES = 3;

    private const int SCORE_BATCH_SIZE = 64;

    public function __construct(
        private ApplicationContentRetrievalService $retrieval,
        private IReranker $reranker,
    ) {}

    /**
     * @return list<PerspectiveEvidence>
     */
    public function retrieve(Request $request, string $source, string $question, string $locale, AnalysisPlan $plan): array
    {
        $evidence = [];
        $found = [];

        foreach ($plan->perspectives as $perspective) {
            $result = $this->retrievePerspective($request, $source, $question, $locale, $perspective, $found);

            foreach ($result->hits as $hit) {
                $found[$hit->id] = $hit;
            }

            $evidence[] = $result;
        }

        return $evidence;
    }

    private static function integer(string $name, int $default): int
    {
        $value = config('ai.features.analysis.' . $name, $default);

        return is_numeric($value) ? (int) $value : $default;
    }

    private static function number(string $name, float $default): float
    {
        $value = config('ai.features.analysis.' . $name, $default);

        return is_numeric($value) ? (float) $value : $default;
    }

    /**
     * @param  array<string, ApplicationContentHit>  $found  hits kept for the perspectives before this one
     */
    private function retrievePerspective(
        Request $request,
        string $source,
        string $question,
        string $locale,
        PlannedPerspective $perspective,
        array $found,
    ): PerspectiveEvidence {
        $limit = max(1, self::integer('results_per_perspective', 8));
        $queries = $perspective->queries;
        $first = array_shift($queries);
        $variant_source = 'perspective:' . $perspective->key;
        $options = $this->options(max(1, self::integer('queries_per_perspective', 3)) - 1);

        if ($first === null) {
            return new PerspectiveEvidence($perspective, [], 1);
        }

        $variants = array_map(static fn (string $query): QueryVariant => new QueryVariant($query, $variant_source), $queries);
        $hits = $this->search($request, $source, $locale, $first, $variants, $options, $limit);

        if ($hits === null) {
            return new PerspectiveEvidence($perspective, [], 1);
        }

        [$hits, $anchored] = $this->applyFloor($question, $hits);
        $rounds = 1;

        if (count($hits) < max(0, self::integer('min_per_perspective', 3)) && new AiServers()->rerank()->isConfigured()) {
            $extra = $this->coverageRound($request, $source, $question, $locale, $perspective, $first, $hits, $found, $options, $limit, $anchored);

            if ($extra !== null) {
                [$hits, $extra_anchored] = $extra;
                $anchored = $anchored && $extra_anchored;
                $rounds = 2;
            }
        }

        return new PerspectiveEvidence($perspective, $hits, $rounds, $anchored ? [] : [self::UNANCHORED]);
    }

    /**
     * @param  list<ApplicationContentHit>  $hits  the hits kept by the first round
     * @param  array<string, ApplicationContentHit>  $found
     * @return array{0: list<ApplicationContentHit>, 1: bool}|null the merged hits and whether the floor applied to the new ones; null when the round did not run or failed
     */
    private function coverageRound(
        Request $request,
        string $source,
        string $question,
        string $locale,
        PlannedPerspective $perspective,
        string $first,
        array $hits,
        array $found,
        VariantFusionOptions $options,
        int $limit,
        bool $anchored,
    ): ?array {
        $keys = [];

        foreach ([...array_values($found), ...$hits] as $hit) {
            $keys[(string) $hit->recordKey] = $hit->recordKey;
        }

        $names = $keys === [] ? [] : $this->entityNames($request, $source, array_values($keys), $locale, $perspective->queries);

        if ($keys === [] || $names === []) {
            return null;
        }

        $variants = array_map(
            static fn (string $name): QueryVariant => new QueryVariant($name, 'perspective:' . $perspective->key),
            $names,
        );
        $more = $this->search(
            $request,
            $source,
            $locale,
            $first,
            $variants,
            new VariantFusionOptions(true, self::COVERAGE_ENTITIES, $options->originalWeight, $options->variantWeight, $options->perVariantCap, $options->anchorThreshold, $options->depth),
            $limit,
        );

        if ($more === null) {
            return null;
        }

        $more_anchored = true;

        if ($anchored) {
            [$more, $more_anchored] = $this->applyFloor($question, $more);
        }

        $merged = [];

        foreach ([...$hits, ...$more] as $hit) {
            $merged[$hit->id] ??= $hit;
        }

        return [array_slice(array_values($merged), 0, $limit), $more_anchored];
    }

    /**
     * @param  list<int|string>  $record_keys
     * @param  list<string>  $queries
     * @return list<string>
     */
    private function entityNames(Request $request, string $source, array $record_keys, string $locale, array $queries): array
    {
        try {
            $entities = $this->retrieval->evidenceEntities($request, $source, $record_keys, $locale);
        } catch (Throwable $exception) {
            Log::notice('Analysis coverage round skipped: entities unavailable', ['exception' => $exception::class]);

            return [];
        }

        $counts = [];

        foreach ($entities as $entity) {
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($entity->name, '/') . '(?![\p{L}\p{N}])/iu';

            if (! array_any($queries, static fn (string $query): bool => preg_match($pattern, $query) === 1)) {
                $counts[$entity->name] = ($counts[$entity->name] ?? 0) + $entity->count;
            }
        }

        arsort($counts);

        return array_slice(array_map(strval(...), array_keys($counts)), 0, self::COVERAGE_ENTITIES);
    }

    /**
     * @param  list<QueryVariant>  $variants
     * @return list<ApplicationContentHit>|null null when the retrieval failed
     */
    private function search(
        Request $request,
        string $source,
        string $locale,
        string $query,
        array $variants,
        VariantFusionOptions $options,
        int $limit,
    ): ?array {
        try {
            return $this->retrieval->retrieveWithVariants(
                $request,
                new ApplicationContentQuery($source, $query, $locale, $limit),
                $variants,
                $options,
            )->hits;
        } catch (Throwable $exception) {
            Log::notice('Analysis retrieval failed for a perspective', ['exception' => $exception::class]);

            return null;
        }
    }

    private function options(int $max_variants): VariantFusionOptions
    {
        $base = VariantFusionOptions::fromConfig();

        return new VariantFusionOptions(
            true,
            max(0, $max_variants),
            $base->originalWeight,
            $base->variantWeight,
            $base->perVariantCap,
            self::number('perspective_anchor', 0.5),
            $base->depth,
        );
    }

    /**
     * @param  list<ApplicationContentHit>  $hits
     * @return array{0: list<ApplicationContentHit>, 1: bool} the hits over the floor and whether the floor applied
     */
    private function applyFloor(string $question, array $hits): array
    {
        if ($hits === []) {
            return [[], new AiServers()->rerank()->isConfigured()];
        }

        $scores = $this->scores($question, $hits);

        if ($scores === null) {
            return [$hits, false];
        }

        $floor = self::number('request_floor', 0.2);
        $kept = [];

        foreach ($hits as $position => $hit) {
            if ($scores[$position] >= $floor) {
                $kept[] = $hit;
            }
        }

        return [$kept, true];
    }

    /**
     * @param  list<ApplicationContentHit>  $hits
     * @return list<float>|null null when there is no rerank server or the reranker failed
     */
    private function scores(string $question, array $hits): ?array
    {
        if (! new AiServers()->rerank()->isConfigured()) {
            return null;
        }

        try {
            $scores = [];

            foreach (array_chunk($hits, self::SCORE_BATCH_SIZE) as $batch) {
                $pairs = array_map(
                    static fn (ApplicationContentHit $hit): array => ['query' => $question, 'text' => $hit->label . ' ' . $hit->excerpt],
                    $batch,
                );
                $batch_scores = $this->reranker->score($pairs);

                if (count($batch_scores) !== count($batch)) {
                    return null;
                }

                array_push($scores, ...$batch_scores);
            }

            return $scores;
        } catch (Throwable $exception) {
            Log::notice('Analysis floor scoring failed; the contents are not filtered', ['exception' => $exception::class]);

            return null;
        }
    }
}
