<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Laraplate\AI\Ai\Agents\ChatAgent;
use Laraplate\AI\Models\Conversation;
use Laraplate\AI\Models\Message;
use Laraplate\AI\Services\Assistance\Contracts\InAppAssistanceServiceInterface;
use Laraplate\AI\Services\ContextualSuggestionService;
use Laraplate\Core\Models\User;

uses(RefreshDatabase::class);

/**
 * The in-app service answering `$respond`, so no provider is reached.
 */
function assistantTurnAnswering(Closure $respond): void
{
    $service = Mockery::mock(InAppAssistanceServiceInterface::class);
    $service->shouldReceive('respond')->andReturnUsing($respond);
    app()->instance(InAppAssistanceServiceInterface::class, $service);
}

beforeEach(function (): void {
    Cache::flush();
    RateLimiter::clear('assistant');
    config([
        'ai.features.faq.enabled' => true,
        'ai.assistant.rate_per_minute' => 20,
    ]);
    $this->user = User::factory()->create(['lang' => 'en']);
    $this->conversation = Conversation::query()->create(['user_id' => $this->user->id, 'system_message' => null]);
    $this->lockKey = 'assistant:turn:' . $this->user->id;
    $conversation = $this->conversation;
    assistantTurnAnswering(static fn (): Message => $conversation->addMessage('assistant', 'ok'));
    $this->callAgent = fn (?User $as = null) => $this->actingAs($as ?? $this->user)->post(
        route('ai.agent'),
        ['threadId' => $this->conversation->id, 'message' => 'Hello'],
        ['Accept' => 'text/event-stream'],
    );
});

it('answers 429 on the 21st real turn in a minute', function (): void {
    for ($call = 1; $call <= 20; $call++) {
        $response = ($this->callAgent)();
        $response->assertOk();
        $response->streamedContent();
    }

    ($this->callAgent)()->assertStatus(429);
});

it('counts the assistant limit per user', function (): void {
    config(['ai.assistant.rate_per_minute' => 1]);

    $first = ($this->callAgent)();
    $first->streamedContent();
    ($this->callAgent)()->assertStatus(429);

    $other = User::factory()->create(['lang' => 'en']);
    $this->flushSession();
    $conversation = Conversation::query()->create(['user_id' => $other->id, 'system_message' => null]);
    assistantTurnAnswering(static fn (): Message => $conversation->addMessage('assistant', 'ok'));

    $response = $this->actingAs($other)->post(route('ai.agent'), ['threadId' => $conversation->id, 'message' => 'Hello'], ['Accept' => 'text/event-stream']);
    $response->assertOk();
    $response->streamedContent();
});

it('answers 429 while another turn of the same user is in flight', function (): void {
    $lock = Cache::lock($this->lockKey, 120);
    expect($lock->get())->toBeTrue();

    ($this->callAgent)()->assertStatus(429);

    $this->actingAs($this->user)->postJson(
        route('ai.crud.messages.insert', ['conversation' => $this->conversation->id]),
        ['message' => 'Hello'],
    )->assertStatus(429);

    $lock->release();
});

it('releases the in-flight lock when the stream has finished', function (): void {
    ($this->callAgent)()->streamedContent();

    $lock = Cache::lock($this->lockKey, 120);

    expect($lock->get())->toBeTrue();
    $lock->release();
});

it('releases the in-flight lock when the agent run fails inside the stream', function (): void {
    assistantTurnAnswering(static fn (): never => throw new RuntimeException('provider down'));

    ($this->callAgent)()->streamedContent();

    expect(Cache::lock($this->lockKey, 120)->get())->toBeTrue();
});

it('releases the in-flight lock when the event generator itself throws', function (): void {
    // A reply that was never saved has no id: building its message event throws outside the run's own handling.
    assistantTurnAnswering(static fn (): Message => new Message(['role' => 'assistant', 'content' => 'x']));

    Exceptions::fake();

    $body = ($this->callAgent)()->streamedContent();

    // The stream stops after the run started: the generator failed before it could tell the message.
    expect($body)->toContain('RunStarted')->not->toContain('TextMessageStart')->not->toContain('RunFinished');
    Exceptions::assertReported(TypeError::class);

    expect(Cache::lock($this->lockKey, 120)->get())->toBeTrue();
});

it('releases the in-flight lock when responding to a message throws', function (): void {
    assistantTurnAnswering(static fn (): never => throw new RuntimeException('provider down'));

    $this->actingAs($this->user)->postJson(
        route('ai.crud.messages.insert', ['conversation' => $this->conversation->id]),
        ['message' => 'Hello'],
    )->assertStatus(500);

    expect(Cache::lock($this->lockKey, 120)->get())->toBeTrue();
});

it('calls a failing suggestion provider once inside the cooldown window', function (): void {
    config([
        'ai.features.contextual_suggestions.enabled' => true,
        'ai.features.contextual_suggestions.cooldown_minutes' => 5,
    ]);
    $calls = 0;
    $service = new ContextualSuggestionService(chatAgentFactory: static function () use (&$calls): ChatAgent {
        $calls++;

        throw new RuntimeException('provider down');
    });

    expect($service->generateSuggestion($this->user, ['page' => 'a']))->toBeNull()
        ->and($service->generateSuggestion($this->user, ['page' => 'b']))->toBeNull()
        ->and($calls)->toBe(1);
});
