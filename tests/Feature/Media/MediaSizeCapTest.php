<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laraplate\AI\Ai\MediaAnalysis\Contracts\MediaTranscriber;
use Laraplate\AI\Ai\MediaAnalysis\Contracts\MediaVisionAnalyzer;
use Laraplate\AI\Ai\MediaAnalysis\MediaAnalysisModelProfile;
use Laraplate\AI\Ai\MediaAnalysis\MediaVisionResult;
use Laraplate\AI\Ai\MediaAnalysis\Transcription\OpenAiTranscriber;
use Laraplate\AI\Ai\MediaAnalysis\Vision\NeuronVisionAnalyzer;
use Laraplate\AI\Enums\MediaAnalysisStatus;
use Laraplate\AI\Jobs\AnalyzeMediaJob;
use Laraplate\AI\Jobs\GenerateEmbeddingsJob;
use Laraplate\AI\Models\MediaAnalysis;
use Laraplate\AI\Tests\Stubs\MediaAnalysis\FakeMediaVisionAnalyzer;
use Laraplate\AI\Tests\Stubs\MediaAnalysis\ForbiddenMediaTranscriber;
use Laraplate\Core\Events\ModelPreProcessingCompleted;
use Laraplate\Core\Models\Media;
use Laraplate\Core\Models\User;

const MEDIA_CAP_SIXTY_MB = 60 * 1024 * 1024;

function mediaCapMedia(string $mime, string $hash): Media
{
    $media = new Media();
    $media->forceFill([
        'collection_name' => 'default',
        'name' => 'm',
        'file_name' => 'm.bin',
        'mime_type' => $mime,
        'disk' => 'public',
        'size' => 10,
        'manipulations' => [],
        'content_hash' => $hash,
        'custom_properties' => ['content_hash' => $hash],
        'generated_conversions' => [],
        'responsive_images' => [],
        'order_column' => 1,
        'model_type' => User::class,
        'model_id' => 1,
    ]);
    $media->save();

    return $media;
}

/**
 * Writes a sparse file of `$bytes` for the media on the faked disk.
 */
function mediaCapSparseFile(Media $media, int $bytes): void
{
    Storage::disk('public')->put($media->getPathRelativeToRoot(), '');
    $handle = fopen($media->getPath(), 'wb');
    ftruncate($handle, $bytes);
    fclose($handle);
    $media->forceFill(['size' => $bytes])->save();
}

beforeEach(function (): void {
    Storage::fake('public');
    Bus::fake([GenerateEmbeddingsJob::class]);
    Event::fake([ModelPreProcessingCompleted::class]);
});

it('skips a 60 MB video, records the outcome and never calls the transcriber', function (): void {
    app()->instance(MediaTranscriber::class, new ForbiddenMediaTranscriber);
    app()->instance(MediaVisionAnalyzer::class, new FakeMediaVisionAnalyzer);
    $media = mediaCapMedia('video/mp4', hash('sha256', 'big-video'));
    mediaCapSparseFile($media, MEDIA_CAP_SIXTY_MB);

    app()->call([new AnalyzeMediaJob($media), 'handle']);

    $analysis = MediaAnalysis::query()->firstWhere('content_hash', hash('sha256', 'big-video'));
    expect($analysis)->not->toBeNull()
        ->and($analysis->analysis_status)->toBe(MediaAnalysisStatus::SkippedTooLarge)
        ->and($analysis->analysis_status->value)->toBe('skipped_too_large')
        ->and($analysis->transcript)->toBeNull();

    Bus::assertNotDispatched(GenerateEmbeddingsJob::class);
    Event::assertDispatched(ModelPreProcessingCompleted::class);
});

it('skips an image above the image cap without calling the vision model', function (): void {
    config()->set('ai.features.media_analysis.max_bytes.image', 100);
    app()->instance(MediaVisionAnalyzer::class, new FakeMediaVisionAnalyzer);
    app()->instance(MediaTranscriber::class, new ForbiddenMediaTranscriber);
    $media = mediaCapMedia('image/png', hash('sha256', 'big-image'));
    mediaCapSparseFile($media, 101);

    app()->call([new AnalyzeMediaJob($media), 'handle']);

    expect(MediaAnalysis::query()->firstWhere('content_hash', hash('sha256', 'big-image'))->analysis_status)->toBe(MediaAnalysisStatus::SkippedTooLarge);
});

it('still analyses a file at the cap', function (): void {
    config()->set('ai.features.media_analysis.max_bytes.image', 101);
    app()->instance(MediaVisionAnalyzer::class, new FakeMediaVisionAnalyzer(new MediaVisionResult('A cat', ['cat'], null, null, null)));
    $media = mediaCapMedia('image/png', hash('sha256', 'ok-image'));
    mediaCapSparseFile($media, 101);

    app()->call([new AnalyzeMediaJob($media), 'handle']);

    expect(MediaAnalysis::query()->firstWhere('content_hash', hash('sha256', 'ok-image'))->analysis_status)->toBe(MediaAnalysisStatus::Completed);
});

it('has the transcriber refuse a file above the audio cap without sending it', function (): void {
    config()->set('ai.servers.transcription', ['url' => 'http://speaches.test:8000', 'api_key' => null, 'timeout' => 120]);
    config()->set('ai.features.media_analysis.max_bytes.audio', 10);
    Http::fake();
    $path = tempnam(sys_get_temp_dir(), 'cap') . '.mp3';
    file_put_contents($path, str_repeat('a', 11));
    $profile = new MediaAnalysisModelProfile('transcription', 'openai_compatible:m', 'openai_compatible', 'm');

    expect(new OpenAiTranscriber()->transcribe($path, 'audio/mpeg', $profile))->toBeNull();

    Http::assertNothingSent();
    unlink($path);
});

it('has the vision analyzer refuse a file above the image cap without building an agent', function (): void {
    config()->set('ai.features.media_analysis.max_bytes.image', 10);
    $path = tempnam(sys_get_temp_dir(), 'cap') . '.png';
    file_put_contents($path, str_repeat('a', 11));
    $profile = new MediaAnalysisModelProfile('vision', 'anthropic:m', 'anthropic', 'm');
    $analyzer = new NeuronVisionAnalyzer(static fn (MediaAnalysisModelProfile $profile): never => throw new RuntimeException('Agent must not be built.'));

    expect($analyzer->analyze($path, 'image/png', $profile)->caption)->toBeNull();

    unlink($path);
});

it('attaches the audio file as a stream, not as a string', function (): void {
    config()->set('ai.servers.transcription', ['url' => 'http://speaches.test:8000', 'api_key' => null, 'timeout' => 120]);
    Http::fake(['speaches.test:8000/*' => Http::response(['text' => 'hi'])]);
    $path = tempnam(sys_get_temp_dir(), 'cap') . '.mp3';
    file_put_contents($path, 'audio');
    $profile = new MediaAnalysisModelProfile('transcription', 'openai_compatible:m', 'openai_compatible', 'm');

    new OpenAiTranscriber()->transcribe($path, 'audio/mpeg', $profile);

    Http::assertSent(static function (Illuminate\Http\Client\Request $request): bool {
        $file = collect($request->data())->firstWhere('name', 'file');

        return is_array($file) && (is_resource($file['contents']) || $file['contents'] instanceof Psr\Http\Message\StreamInterface);
    });
    unlink($path);
});

it('trusts the recorded size and skips a file that is not on the local disk', function (): void {
    app()->instance(MediaTranscriber::class, new ForbiddenMediaTranscriber);
    app()->instance(MediaVisionAnalyzer::class, new FakeMediaVisionAnalyzer);
    $media = mediaCapMedia('video/mp4', hash('sha256', 'remote-video'));
    $media->forceFill(['size' => MEDIA_CAP_SIXTY_MB])->save();

    app()->call([new AnalyzeMediaJob($media), 'handle']);

    $analysis = MediaAnalysis::query()->firstWhere('content_hash', hash('sha256', 'remote-video'));
    expect($analysis->analysis_status)->toBe(MediaAnalysisStatus::SkippedTooLarge)
        ->and($analysis->analysis['bytes'])->toBe(MEDIA_CAP_SIXTY_MB);
});

it('never overwrites an existing analysis row with the skipped outcome', function (): void {
    app()->instance(MediaTranscriber::class, new ForbiddenMediaTranscriber);
    app()->instance(MediaVisionAnalyzer::class, new FakeMediaVisionAnalyzer);
    $hash = hash('sha256', 'existing-video');
    $row = new MediaAnalysis;
    $row->content_hash = $hash;
    $row->analysis_status = MediaAnalysisStatus::Failed;
    $row->save();
    $media = mediaCapMedia('video/mp4', $hash);
    mediaCapSparseFile($media, MEDIA_CAP_SIXTY_MB);

    app()->call([new AnalyzeMediaJob($media), 'handle']);

    expect(MediaAnalysis::query()->where('content_hash', $hash)->count())->toBe(1)
        ->and(MediaAnalysis::query()->firstWhere('content_hash', $hash)->analysis_status)->toBe(MediaAnalysisStatus::Failed);
});
