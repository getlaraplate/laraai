<?php

declare(strict_types=1);

namespace Laraplate\AI\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a CRUD export the assistant stored (`ai/exports/{user}/{uuid}.{ext}`), by the signed temporary link
 * the export tool returned. The route requires `auth` and `signed`; only the exporting user may follow it.
 */
final class ExportDownloadController extends Controller
{
    public function download(Request $request, string $user, string $file): StreamedResponse
    {
        abort_if(Auth::id() === null || $user !== (string) Auth::id(), Response::HTTP_FORBIDDEN);
        abort_unless(preg_match('/^[0-9a-f-]{36}\.(csv|pdf)$/', $file) === 1, Response::HTTP_NOT_FOUND);

        $disk = config('ai.assistant.export_disk', 'local');
        $storage = Storage::disk(is_string($disk) ? $disk : 'local');
        $path = sprintf('ai/exports/%s/%s', $user, $file);

        abort_unless($storage->exists($path), Response::HTTP_NOT_FOUND);

        $name = $request->query('name');

        return $storage->download($path, is_string($name) && $name !== '' ? basename($name) : $file);
    }
}
