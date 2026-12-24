<?php

declare(strict_types=1);

namespace Laraplate\AI\Ai\MediaAnalysis\Transcription;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laraplate\AI\Ai\MediaAnalysis\Contracts\MediaTranscriber;
use Laraplate\AI\Ai\MediaAnalysis\MediaAnalysisModelProfile;
use Laraplate\AI\Ai\MediaAnalysis\MediaSizeLimit;
use Laraplate\AI\Ai\SelfHosted\AiServers;
use Laraplate\AI\Ai\SelfHosted\ServiceRequestId;
use Throwable;

/**
 * Transcribes audio/video by POSTing the file to an OpenAI-style transcription server (speaches, LocalAI, a cloud
 * API): `POST {url}/v1/audio/transcriptions`, multipart `file` and `model`, `response_format=json`, of which
 * only `text` is read. The server is `ai.servers.transcription`. When no URL is configured, or on any error, it
 * returns null so the media still indexes without a transcript (M12). Returns the transcript in the
 * spoken/source language (M17). A failed call logs one warning with its request id (and nothing of the
 * media), which the server or its proxy may repeat. A file above `ai.features.media_analysis.max_bytes.{audio|video}`
 * is not sent (null), and the file is attached as a stream (Guzzle closes it), never read into memory whole.
 */
final class OpenAiTranscriber implements MediaTranscriber
{
    public function transcribe(string $path, string $mimeType, MediaAnalysisModelProfile $profile): ?string
    {
        $server = new AiServers()->transcription();

        if (! $server->isConfigured() || ! is_file($path)) {
            return null;
        }

        if (MediaSizeLimit::fileExceeds($mimeType, $path)) {
            return null;
        }

        $contents = @fopen($path, 'rb');

        if ($contents === false) {
            return null;
        }

        $endpoint = $server->url . '/v1/audio/transcriptions';
        $request_id = new ServiceRequestId('transcription', $endpoint);

        try {
            $request = Http::timeout($server->timeout)
                ->withHeaders($request_id->header())
                ->attach('file', $contents, basename($path));

            if ($server->apiKey !== null && $server->apiKey !== '') {
                $request = $request->withToken($server->apiKey);
            }

            $fields = [['name' => 'response_format', 'contents' => 'json']];

            if ($profile->serviceModel !== '') {
                $fields[] = ['name' => 'model', 'contents' => $profile->serviceModel];
            }

            $response = $request->post($endpoint, $fields);

            if (! $response->successful()) {
                self::quietly(static fn () => $request_id->logFailure($response->status()));

                return null;
            }

            $text = $response->json('text');
        } catch (ConnectionException|RequestException $exception) {
            self::quietly(static fn () => $request_id->logFailure(ServiceRequestId::statusOf($exception)));

            return null;
        } catch (Throwable $exception) {
            self::quietly(static fn () => $request_id->logClientError($exception));

            return null;
        } finally {
            if (is_resource($contents)) {
                fclose($contents);
            }
        }

        return is_string($text) && mb_trim($text) !== '' ? mb_trim($text) : null;
    }

    /**
     * Logs without ever throwing: a log that cannot be written must not turn a missing transcript into a
     * failed analysis.
     *
     * @param  callable(): void  $log
     */
    private static function quietly(callable $log): void
    {
        rescue($log, report: false);
    }
}
