<?php

declare(strict_types=1);

namespace Laraplate\AI\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laraplate\AI\Http\Requests\DocumentationReadRequest;
use Laraplate\AI\Http\Requests\DocumentationSearchRequest;
use Laraplate\AI\Services\Assistance\AssistantCapabilities;
use Laraplate\AI\Services\Documentation\Search\DocumentationPassage;
use Laraplate\AI\Services\Documentation\Search\DocumentationRead;
use Laraplate\AI\Services\Documentation\Search\DocumentationReader;
use Laraplate\AI\Services\Documentation\Search\DocumentationSearch;
use Laraplate\Core\Helpers\ResponseBuilder;
use Laraplate\Core\Models\User;
use Nwidart\Modules\Exceptions\ModuleNotFoundException;
use Nwidart\Modules\Facades\Module;
use RuntimeException;

/**
 * Passages of the end-user documentation of one module, for the command palette, and the reading of
 * one document of it. Neither calls a language model: they return what the assistant would cite, as
 * the signed-in user may read it.
 */
final class DocumentationSearchController extends Controller
{
    private const string MODULE_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    public function __construct(private readonly AssistantCapabilities $capabilities) {}

    /**
     * The checks run in order (user, guest, feature, module) before the search text is validated,
     * so a refused caller learns nothing about its input. The search runs only once all pass.
     */
    public function search(Request $request, string $module): JsonResponse
    {
        $user = $this->allowedUser($module);

        if ($user instanceof JsonResponse) {
            return $user;
        }

        $query = resolve(DocumentationSearchRequest::class)->searchText();

        try {
            $passages = resolve(DocumentationSearch::class)->search($user, $module, $query);
        } catch (RuntimeException $exception) {
            report($exception);

            return new ResponseBuilder($request)
                ->setError('The documentation search is not available.')
                ->setStatus(Response::HTTP_SERVICE_UNAVAILABLE)
                ->json();
        }

        return new ResponseBuilder($request)
            ->setData(array_map(static fn (DocumentationPassage $passage): array => $passage->toArray(), $passages))
            ->json();
    }

    /**
     * One document of the module, or the section of it a search found, as the signed-in user may
     * retrieve it. The checks are those of {@see self::search()}; a document the person cannot read
     * answers like one that does not exist (404), so the route does not tell that it is there.
     */
    public function read(Request $request, string $module): JsonResponse
    {
        $user = $this->allowedUser($module);

        if ($user instanceof JsonResponse) {
            return $user;
        }

        $input = resolve(DocumentationReadRequest::class);

        try {
            $document = resolve(DocumentationReader::class)->read($user, $module, $input->reference(), $input->section());
        } catch (RuntimeException $exception) {
            report($exception);

            return new ResponseBuilder($request)
                ->setError('The documentation is not available.')
                ->setStatus(Response::HTTP_SERVICE_UNAVAILABLE)
                ->json();
        }

        if (! $document instanceof DocumentationRead) {
            return new ResponseBuilder($request)
                ->setError('The document was not found.')
                ->setStatus(Response::HTTP_NOT_FOUND)
                ->json();
        }

        return new ResponseBuilder($request)->setData($document->toArray())->json();
    }

    /**
     * The signed-in user the routes serve, or the refusal for a feature that is off. An anonymous
     * caller is 401, the guest account 403 and a module that is not installed and enabled 404.
     */
    private function allowedUser(string $module): User|JsonResponse
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            abort(Response::HTTP_UNAUTHORIZED);
        }

        if ($user->isGuest()) {
            abort(Response::HTTP_FORBIDDEN);
        }

        if (! $this->capabilities->help()) {
            return response()->json(['code' => 'FEATURE_DISABLED', 'message' => 'The documentation is not available.'], Response::HTTP_FORBIDDEN);
        }

        if (! $this->isEnabledModule($module)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return $user;
    }

    /**
     * Installed and enabled, checked like Core's application content retrieval does. An unknown
     * module is not an error of the module repository here: it is a 404.
     */
    private function isEnabledModule(string $module): bool
    {
        if (preg_match(self::MODULE_PATTERN, $module) !== 1) {
            return false;
        }

        try {
            return Module::isEnabled(Str::studly($module));
        } catch (ModuleNotFoundException) {
            return false;
        }
    }
}
