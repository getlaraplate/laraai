<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance;

/**
 * The CRUD exports one assistant turn stored, by reference. The reply keeps them in its metadata (`exports`),
 * so the download link reaches the person whatever the model writes. Bound per request.
 */
final class ExportReferenceCollector
{
    /**
     * @var list<array{filename: string, rows: int, truncated: bool, download_url: string}>
     */
    private array $exports = [];

    public function reset(): void
    {
        $this->exports = [];
    }

    public function record(string $filename, int $rows, bool $truncated, string $downloadUrl): void
    {
        $this->exports[] = ['filename' => $filename, 'rows' => $rows, 'truncated' => $truncated, 'download_url' => $downloadUrl];
    }

    /**
     * @return list<array{filename: string, rows: int, truncated: bool, download_url: string}>
     */
    public function exports(): array
    {
        return $this->exports;
    }
}
