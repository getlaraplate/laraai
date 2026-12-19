<?php

declare(strict_types=1);

namespace Laraplate\AI\Ai\MediaAnalysis;

use function ai_config_int;

/**
 * The largest file, per kind of media, that is sent to an analysis model: `ai.features.media_analysis.max_bytes.{image|audio|video}`.
 * A file above it is refused before it is read into memory. A kind with no cap (or a cap of 0 or less) is unlimited,
 * and so is any other kind (a PDF is parsed locally).
 */
final readonly class MediaSizeLimit
{
    /**
     * The kind of media a mime type is (`image`, `audio`, `video`, or the top-level type of anything else).
     */
    public static function kindOf(string $mimeType): string
    {
        return mb_strtolower((string) strtok($mimeType, '/'));
    }

    /**
     * The cap of a kind in bytes, or null when it has none.
     */
    public static function maxBytes(string $kind): ?int
    {
        if (! in_array($kind, ['image', 'audio', 'video'], true)) {
            return null;
        }

        $max = ai_config_int('ai.features.media_analysis.max_bytes.' . $kind, 0);

        return $max > 0 ? $max : null;
    }

    /**
     * Whether `$bytes` is above the cap of the kind of `$mimeType`.
     */
    public static function exceeds(string $mimeType, int $bytes): bool
    {
        $max = self::maxBytes(self::kindOf($mimeType));

        return $max !== null && $bytes > $max;
    }

    /**
     * Whether the file at `$path` is above the cap of the kind of `$mimeType`. An unreadable file is not.
     */
    public static function fileExceeds(string $mimeType, string $path): bool
    {
        $size = is_file($path) ? filesize($path) : false;

        return $size !== false && self::exceeds($mimeType, $size);
    }
}
