<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs\ApplicationContent;

use Laraplate\Core\Search\Contracts\IReportsVectorSimilarity;
use Laraplate\Core\Search\DTOs\VectorProfile;

/**
 * An engine whose vector score is the similarity itself, for a `cosine` profile only, so a test reads
 * the floor recommendation straight from the scores it hands in.
 */
final class ScoreIsSimilarityEngine implements IReportsVectorSimilarity
{
    public function vectorSimilarity(float $score, VectorProfile $profile): ?float
    {
        return $profile->similarity === 'cosine' ? $score : null;
    }
}
