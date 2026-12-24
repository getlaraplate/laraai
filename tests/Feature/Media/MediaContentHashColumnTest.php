<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laraplate\AI\Enums\MediaAnalysisStatus;
use Laraplate\AI\Models\MediaAnalysis;
use Laraplate\Core\Models\Media;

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
