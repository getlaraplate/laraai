<?php

declare(strict_types=1);

namespace Modules\AI\Tests\Stubs\Analysis;

use Modules\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderInterface;
use Modules\Core\ApplicationContent\Contracts\ProvidesEvidenceEntities;
use Modules\Core\ApplicationContent\Contracts\ProvidesVariantRetrieval;
use Modules\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Modules\Core\ApplicationContent\Data\ApplicationContentHit;
use Modules\Core\ApplicationContent\Data\ApplicationContentQuery;
use Modules\Core\ApplicationContent\Data\ApplicationContentResult;
use Modules\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Modules\Core\ApplicationContent\Data\EvidenceEntity;
use Modules\Core\Search\DTOs\VariantFusionOptions;
use RuntimeException;

/**
 * A provider with scripted hits per query text that records every variant retrieval and entity call.
 */
final class ScriptedPerspectiveProvider implements ApplicationContentRetrievalProviderInterface, ProvidesEvidenceEntities, ProvidesVariantRetrieval
{
    /**
     * @var list<array{query: string, variants: list<\Modules\Core\Search\DTOs\QueryVariant>, options: VariantFusionOptions}>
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
     */
    public function __construct(
        private readonly ApplicationContentSourceDescriptor $source,
        private readonly array $hitsByQuery = [],
        private readonly array $failingQueries = [],
        private readonly array $entities = [],
    ) {}

    public static function hit(int $key, string $excerpt = 'Visible application information.'): ApplicationContentHit
    {
        return new ApplicationContentHit(
            'content-' . $key,
            'core.users',
            'core',
            'users',
            $key,
            $excerpt,
            'Record ' . $key,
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

        return new ApplicationContentResult($query->source, array_map(self::hit(...), array_slice($keys, 0, $query->limit)), 'lexical', false);
    }

    public function evidenceEntities(array $recordKeys, string $locale, ApplicationContentAuthorization $authorization): array
    {
        $this->entityCalls[] = $recordKeys;

        return $this->entities;
    }
}
