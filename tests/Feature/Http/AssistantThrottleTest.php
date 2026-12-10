<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Modules\AI\Ai\Agents\ChatAgent;
use Modules\AI\Models\Conversation;
use Modules\AI\Services\ContextualSuggestionService;
use Modules\Core\Models\User;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    RateLimiter::clear('assistant');
    config([
        'ai.features.faq.enabled' => true,
        'ai.assistant.rate_per_minute' => 20,
    ]);
    $this->user = User::factory()->create(['lang' => 'en']);
    $this->conversation = Conversation::query()->create(['user_id' => $this->user->id, 'system_message' => null]);
    $this->callAgent = fn () => $this->actingAs($this->user)->postJson(
        route('ai.agent'),
        ['threadId' => 0, 'message' => 'Hello'],
    );
});

it('answers 429 on the call past the per-user assistant limit in a minute', function (): void {
    for ($call = 1; $call <= 20; $call++) {
        expect(($this->callAgent)()->getStatusCode())->not->toBe(429);
    }

    ($this->callAgent)()->assertStatus(429);
});

it('counts the assistant limit per user', function (): void {
    config(['ai.assistant.rate_per_minute' => 1]);

    ($this->callAgent)();
    ($this->callAgent)()->assertStatus(429);

    $other = User::factory()->create(['lang' => 'en']);

    expect($this->actingAs($other)->postJson(route('ai.agent'), ['threadId' => 0, 'message' => 'Hello'])->getStatusCode())->not->toBe(429);
});

it('answers 429 while another turn of the same user is in flight', function (): void {
    $lock = Cache::lock('assistant:turn:' . $this->user->id, 120);
    expect($lock->get())->toBeTrue();

    $this->actingAs($this->user)->postJson(
        route('ai.agent'),
        ['threadId' => $this->conversation->id, 'message' => 'Hello'],
    )->assertStatus(429);

    $this->actingAs($this->user)->postJson(
        route('ai.crud.messages.insert', ['conversation' => $this->conversation->id]),
        ['message' => 'Hello'],
    )->assertStatus(429);

    $lock->release();
});

it('releases the in-flight lock when the stream has finished', function (): void {
    $response = $this->actingAs($this->user)->post(
        route('ai.agent'),
        ['threadId' => $this->conversation->id, 'message' => 'Hello'],
        ['Accept' => 'text/event-stream'],
    );
    $response->streamedContent();

    $lock = Cache::lock('assistant:turn:' . $this->user->id, 120);

    expect($lock->get())->toBeTrue();
    $lock->release();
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
