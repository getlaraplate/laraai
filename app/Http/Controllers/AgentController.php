<?php

declare(strict_types=1);

namespace Laraplate\AI\Http\Controllers;

use App\Http\Controllers\Controller;
use Generator;
use Illuminate\Http\Response;
use Illuminate\Http\StreamedEvent;
use Illuminate\Support\Facades\Auth;
use Laraplate\AI\Http\Requests\AgentRunRequest;
use Laraplate\AI\Models\Conversation;
use Laraplate\AI\Services\AssistAgentService;
use Laraplate\AI\Services\Assistance\AssistantAccessContextFactory;
use Laraplate\AI\Services\Assistance\AssistantTurnLock;
use Laraplate\Core\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `POST /app/ai/agent`: one turn of the in-app assistant as a stream of events. It cannot choose a
 * profile, a policy or a tool: it asks the same service as the base transport and relays the events
 * that service allows.
 */
final class AgentController extends Controller
{
    /**
     * The services come as arguments of the action: they are built for each request, never kept from
     * the first one the route served.
     */
    public function run(
        AgentRunRequest $request,
        AssistAgentService $agent,
        AssistantAccessContextFactory $access,
    ): StreamedResponse {
        $user = Auth::user();

        if (! $user instanceof User) {
            abort(Response::HTTP_UNAUTHORIZED);
        }

        $conversation = Conversation::query()->findOrFail($request->integer('threadId'));

        // The conversation must be the user's own and the user must be one the assistant serves, as for the base transport.
        $access->forInApp($conversation, $user);

        $validated = $request->validated();
        $context = is_array($validated['context'] ?? null) ? array_filter($validated['context'], is_string(...), ARRAY_FILTER_USE_KEY) : null;
        $message = $request->string('message')->value();
        $mode = $request->assistantMode();

        // One turn in flight per user. The lock is held until the stream ends or fails, not until this method
        // returns the response object, so it is released in the stream callback's `finally`.
        $lock = AssistantTurnLock::acquire($user);

        return response()->eventStream(function () use ($agent, $conversation, $user, $message, $context, $mode, $lock): Generator {
            try {
                foreach ($agent->events($conversation, $user, $message, $context, $mode) as $event) {
                    yield new StreamedEvent(event: $event['type'], data: $event);
                }
            } finally {
                $lock->release();
            }
        }, endStreamWith: null);
    }
}
