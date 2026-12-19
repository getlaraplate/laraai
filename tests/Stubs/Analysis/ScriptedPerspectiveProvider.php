<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs\Analysis;

use Laraplate\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderInterface;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesAnalysisPerspectives;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesEvidenceEntities;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesVariantRetrieval;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentHit;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentQuery;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentResult;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Laraplate\Core\ApplicationContent\Data\EvidenceEntity;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;
use RuntimeException;

/**
 * A provider with scripted hits per query text that records every variant retrieval and entity call. A
 * record may carry its own excerpt and label; the perspectives it declares are none, or a failure.
 */
final class ScriptedPerspectiveProvider implements ApplicationContentRetrievalProviderInterface, ProvidesAnalysisPerspectives, ProvidesEvidenceEntities, ProvidesVariantRetrieval
{
    /**
     * @var list<array{query: string, variants: list<\Laraplate\Core\Search\DTOs\QueryVariant>, options: VariantFusionOptions}>
     */
    public array $calls = [];

    /**
     * @var list<list<int|string>>
     */
    public array $entityCalls = [];

    /**
     * @param  array<string, list<int>>  $hitsByQuery  record keys returned for a query text
     * @param  list<string>  $failingQueries
     * @param  list<EvidenceEntity>  $entities
     * @param  array<int, string>  $excerpts  the excerpt of a record key, when not the default one
     * @param  array<int, string>  $labels  the label of a record key, when not `Record <key>`
     */
    public function __construct(
        private readonly ApplicationContentSourceDescriptor $source,
        private readonly array $hitsByQuery = [],
        private readonly array $failingQueries = [],
        private readonly array $entities = [],
        private readonly array $excerpts = [],
        private readonly array $labels = [],
        private readonly bool $failingPerspectives = false,
    ) {}

    public static function hit(int $key, string $excerpt = 'Visible application information.', ?string $label = null): ApplicationContentHit
    {
        return new ApplicationContentHit(
            'content-' . $key,
            'core.users',
            'core',
            'users',
            $key,
            $excerpt,
            $label ?? 'Record ' . $key,
            '/app/core/users/' . $key,
            'en',
            'lexical',
            0.8,
            null,
            false,
        );
    }

    public function descriptor(): ApplicationContentSourceDescriptor
    {
        return $this->source;
    }

    public function retrieve(ApplicationContentQuery $query, ApplicationContentAuthorization $authorization): ApplicationContentResult
    {
        return new ApplicationContentResult($query->source, [], 'lexical', false);
    }

    public function retrieveWithVariants(
        ApplicationContentQuery $query,
        array $variants,
        VariantFusionOptions $options,
        ApplicationContentAuthorization $authorization,
    ): ApplicationContentResult {
        $this->calls[] = ['query' => $query->query, 'variants' => $variants, 'options' => $options];

        if (in_array($query->query, $this->failingQueries, true)) {
            throw new RuntimeException('scripted failure');
        }

        $key = $variants === [] ? $query->query : $query->query . '+' . implode('+', array_map(static fn ($variant): string => $variant->query, $variants));
        $keys = $this->hitsByQuery[$key] ?? $this->hitsByQuery[$query->query] ?? [];

        return new ApplicationContentResult($query->source, array_map(
            fn (int $record): ApplicationContentHit => self::hit($record, $this->excerpts[$record] ?? 'Visible application information.', $this->labels[$record] ?? null),
            array_slice($keys, 0, $query->limit),
        ), 'lexical', false);
    }

    public function analysisPerspectives(): array
    {
        if ($this->failingPerspectives) {
            throw new RuntimeException('scripted perspectives failure');
        }

        return [];
    }

    public function evidenceEntities(array $recordKeys, string $locale, ApplicationContentAuthorization $authorization): array
    {
        $this->entityCalls[] = $recordKeys;

        return $this->entities;
    }
}
