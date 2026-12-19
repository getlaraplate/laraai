<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs\Search;

use Laraplate\Core\Search\Contracts\IReranker;
use RuntimeException;

/**
 * A reranker that scores each pair with the length of its text divided by 100 and records every call, or
 * throws when told to.
 */
final class RecordingReranker implements IReranker
{
    /**
     * @var list<list<array{query: string, text: string}>>
     */
    public array $calls = [];

    public function __construct(private readonly bool $fails = false) {}

    /**
     * @param  list<array{query: string, text: string}>  $pairs
     * @return list<float>
     */
    public function score(array $pairs): array
    {
        $this->calls[] = $pairs;

        throw_if($this->fails, RuntimeException::class, 'rerank server down');

        return array_map(static fn (array $pair): float => mb_strlen($pair['text']) / 100, $pairs);
    }
}
