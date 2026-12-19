<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs\MediaAnalysis;

use Laraplate\AI\Ai\MediaAnalysis\Contracts\MediaTranscriber;
use Laraplate\AI\Ai\MediaAnalysis\MediaAnalysisModelProfile;
use Override;
use RuntimeException;

/**
 * Throws on use, to prove the transcriber is not called.
 */
final class ForbiddenMediaTranscriber implements MediaTranscriber
{
    #[Override]
    public function transcribe(string $path, string $mimeType, MediaAnalysisModelProfile $profile): ?string
    {
        throw new RuntimeException('Transcriber should not have been called.');
    }
}
