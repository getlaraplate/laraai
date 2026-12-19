<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\AI\Models\Conversation;
use Laraplate\AI\Models\Message;
use Laraplate\Core\Models\User;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['ai.features.faq.enabled' => true]);
    $this->user = User::factory()->create(['lang' => 'en']);
    $this->conversation = Conversation::query()->create(['user_id' => $this->user->id, 'system_message' => null]);

    $now = now();
    Message::query()->insert(array_map(
        fn (int $i): array => [
            'conversation_id' => $this->conversation->id,
            'role' => 'user',
            'content' => "message {$i}",
            'created_at' => $now,
            'updated_at' => $now,
        ],
        range(1, 300),
    ));
});

it('returns the detail of a 300-message conversation without messages and without reading them', function (): void {
    $this->actingAs($this->user);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $this->getJson(route('ai.crud.conversations.detail', $this->conversation));
    $queries = collect(DB::getQueryLog())->pluck('query')->filter(
        static fn (string $sql): bool => str_contains($sql, (new Message)->getTable()),
    );
    DB::disableQueryLog();

    $response->assertOk()
        ->assertJsonPath('data.id', $this->conversation->id)
        ->assertJsonMissingPath('data.messages')
        ->assertJsonPath('data.messages_url', route('ai.crud.messages.list', $this->conversation, absolute: false));
    expect($queries)->toBeEmpty();
});

it('serves the messages from the paginated route named by messages_url', function (): void {
    $this->actingAs($this->user);

    $url = $this->getJson(route('ai.crud.conversations.detail', $this->conversation))->json('data.messages_url');

    $this->getJson($url . '?per_page=50')
        ->assertOk()
        ->assertJsonCount(50, 'data');
});

it('pages messages with identical timestamps without repeating or skipping any', function (): void {
    $this->actingAs($this->user);

    $seen = [];

    foreach ([1, 2, 3, 4] as $page) {
        $ids = $this->getJson(route('ai.crud.messages.list', $this->conversation) . "?per_page=75&page={$page}")
            ->assertOk()->json('data.*.id');
        $seen = [...$seen, ...$ids];
    }

    expect($seen)->toHaveCount(300)
        ->and(array_unique($seen))->toHaveCount(300)
        ->and($seen)->toBe(collect($seen)->sortDesc()->values()->all());
});
