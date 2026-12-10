<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\AI\Enums\MediaAnalysisStatus;
use Modules\AI\Models\MediaAnalysis;
use Modules\Core\Models\Media;

function hashedMedia(?string $json_hash, ?string $column_hash): Media
{
    $media = new Media();
    $media->forceFill([
        'collection_name' => 'default',
        'name' => 'm',
        'file_name' => 'm.jpg',
        'mime_type' => 'image/jpeg',
        'disk' => 'public',
        'size' => 10,
        'manipulations' => [],
        'custom_properties' => $json_hash === null ? [] : ['content_hash' => $json_hash],
        'generated_conversions' => [],
        'responsive_images' => [],
        'model_type' => 'Modules\\Nowhere\\Owner',
        'model_id' => 1,
        'content_hash' => $column_hash,
    ]);
    $media->saveQuietly();

    return $media;
}

it('backfills the column from custom_properties and leaves filled and hashless rows alone', function (): void {
    $legacy = hashedMedia('legacy-hash', null);
    $filled = hashedMedia('json-hash', 'column-hash');
    $hashless = hashedMedia(null, null);

    $migration = require base_path('Modules/Core/database/migrations/2026_12_10_000500_add_media_content_hash_column.php');
    $migration->up();

    expect($legacy->fresh()->content_hash)->toBe('legacy-hash')
        ->and($filled->fresh()->content_hash)->toBe('column-hash')
        ->and($hashless->fresh()->content_hash)->toBeNull();
});

it('finds the remaining references by column, without a JSON lookup', function (): void {
    MediaAnalysis::query()->create(['content_hash' => 'shared', 'analysis_status' => MediaAnalysisStatus::Completed]);
    $first = hashedMedia('shared', 'shared');
    hashedMedia('shared', 'shared');

    DB::connection($first->getConnectionName())->enableQueryLog();
    $first->forceDelete();
    $queries = collect(DB::connection($first->getConnectionName())->getQueryLog())->pluck('query')->implode("\n");

    expect($queries)->not->toContain('->>')
        ->and(mb_strtolower($queries))->not->toContain('json_extract')
        ->and(MediaAnalysis::query()->where('content_hash', 'shared')->exists())->toBeTrue();
});

it('keeps the shared analysis alive while a legacy sibling only has the JSON hash', function (): void {
    MediaAnalysis::query()->create(['content_hash' => 'legacy', 'analysis_status' => MediaAnalysisStatus::Completed]);
    $first = hashedMedia('legacy', 'legacy');
    hashedMedia('legacy', null);

    $first->forceDelete();

    expect(MediaAnalysis::query()->where('content_hash', 'legacy')->exists())->toBeTrue();
});
