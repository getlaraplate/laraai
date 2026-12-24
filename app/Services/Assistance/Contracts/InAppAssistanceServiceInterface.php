<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance\Contracts;

use Closure;
use Laraplate\AI\Enums\AssistantMode;
use Laraplate\AI\Models\Conversation;
use Laraplate\AI\Models\Message;
use Laraplate\AI\Models\WriteProposal;
use Laraplate\AI\Services\Assistance\Stream\RunProgress;
use Laraplate\Core\Models\User;

interface InAppAssistanceServiceInterface
{
    /**
     * @param  array<string, mixed>|null  $request_context
     * @param  (Closure(string, string): void)|null  $progress  told where the run is, with the words of {@see RunProgress}: `started` or `finished` and a step, or `refused` and a code
     * @param  AssistantMode  $mode  `Analysis` answers by perspectives, or normally with `metadata.analysis_unavailable` when it cannot
     */
    public function respond(
        Conversation $conversation,
        User $authenticated_user,
        string $user_input,
        ?array $request_context = null,
        ?Closure $progress = null,
        AssistantMode $mode = AssistantMode::Chat,
    ): Message;

    /**
     * The assistant's follow-up once the person decided on every write a turn paused on: null when the turn
     * waits for more decisions or cannot go on. The decision stands either way.
     */
    public function continueAfterDecision(WriteProposal $proposal, User $authenticated_user): ?Message;
}
