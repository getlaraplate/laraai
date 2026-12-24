<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs\Analysis;

use Laraplate\Core\Search\Contracts\IReranker;
use Override;
use RuntimeException;

/**
 * A reranker that scores a text by the first scripted fragment it contains, and can fail.
 */
final class ScriptedReranker implements IReranker
{
    /**
     * @var list<list<array{query: string, text: string}>>
     */
    public array $received = [];

    /**
     * @param  array<string, float>  $scoresByFragment
     */
    public function __construct(private readonly array $scoresByFragment = [], private readonly bool $fail = false) {}

    /**
     * @param  list<array{query: string, text: string}>  $pairs
     * @return list<float>
     */
    #[Override]
    public function score(array $pairs): array
    {
        $this->received[] = $pairs;

        if ($this->fail) {
            throw new RuntimeException('scripted reranker failure');
        }

        return array_map(function (array $pair): float {
            foreach ($this->scoresByFragment as $fragment => $score) {
                if (str_contains($pair['text'], (string) $fragment)) {
                    return $score;
                }
            }

            return 1.0;
        }, $pairs);
    }
}
