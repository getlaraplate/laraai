<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs\Translation;

use Laraplate\AI\Services\Translation\TranslationServiceInterface;
use Override;

/**
 * A provider double that echoes its input as `[to] text` and counts the requests it receives.
 */
final class EchoTranslationService implements TranslationServiceInterface
{
    public int $singleCalls = 0;

    /**
     * The size of each batch request, in order.
     *
     * @var list<int>
     */
    public array $batchSizes = [];

    #[Override]
    public function translate(string $text, string $from_locale, string $to_locale): string
    {
        $this->singleCalls++;

        return "[{$to_locale}] {$text}";
    }

    #[Override]
    public function translateBatch(array $texts, string $from_locale, string $to_locale): array
    {
        $this->batchSizes[] = count($texts);

        return array_map(static fn (string $text): string => "[{$to_locale}] {$text}", array_values($texts));
    }
}
