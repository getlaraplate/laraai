<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Once;
use Laraplate\AI\Models\Conversation;
use Laraplate\AI\Models\Message;
use Laraplate\AI\Services\Assistance\Analysis\PerspectiveAnalysisService;
use Laraplate\AI\Services\Assistance\Contracts\InAppAssistanceServiceInterface;
use Laraplate\AI\Services\Assistance\InAppAssistanceService;
use Laraplate\AI\Tests\Stubs\Analysis\PerspectiveAnalysisFixtures;
use Laraplate\AI\Tests\Stubs\Assistance\ScriptedAssistantFixtures;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\User;
use NeuronAI\Testing\FakeAIProvider;

/**
 * The real in-app service answering normally with `Normal answer.`, and the real analysis service over
 * one scripted source whose planner and writer answer with the given models. `$answered` says whether
 * the normal answer was asked for.
 */
function analysisModeServices(FakeAIProvider $planner, FakeAIProvider $writer, ?bool &$answered = null): void
{
    $answered = false;
    $provider = PerspectiveAnalysisFixtures::provider(['dazi' => [1, 2], 'governo' => [3]]);

    app()->bind(
        InAppAssistanceServiceInterface::class,
        static function ($app) use (&$answered): InAppAssistanceService {
            return ScriptedAssistantFixtures::inAppService(
                $app->make(Request::class),
                static function () use (&$answered): string {
                    $answered = true;

                    return 'Normal answer.';
                },
            );
        },
    );
    app()->bind(
        PerspectiveAnalysisService::class,
        static fn ($app): PerspectiveAnalysisService => PerspectiveAnalysisFixtures::service($app->make(Request::class), [$provider], $planner, $writer),
    );
}

function analysisModePlanner(): FakeAIProvider
{
    return PerspectiveAnalysisFixtures::model(PerspectiveAnalysisFixtures::planReply([
        ['key' => 'economia', 'label' => 'Economia', 'queries' => ['dazi']],
        ['key' => 'politica', 'label' => 'Politica', 'queries' => ['governo']],
    ]));
}

function analysisModeWriter(): FakeAIProvider
{
    return PerspectiveAnalysisFixtures::model(PerspectiveAnalysisFixtures::writerReply(
        ['economia' => [['Tariffs weigh on exports.', [1]]], 'politica' => [['The government reacts.', [3]]]],
        [['Both readings meet.', [1, 3]]],
    ));
}

/**
 * @return list<array<string, mixed>>
 */
function analysisModeEvents(string $stream): array
{
    $events = [];

    foreach (preg_split('/\n\n/', mb_trim($stream)) ?: [] as $block) {
        if (preg_match('/^event: (\S+)\ndata: (.*)$/s', $block, $parts) === 1) {
            $events[] = ['event' => $parts[1], ...json_decode($parts[2], true, flags: JSON_THROW_ON_ERROR)];
        }
    }

    return $events;
}

beforeEach(function (): void {
    Cache::flush();
    Once::flush();
    config([
        'ai.features.chat.enabled' => true,
        'ai.features.faq.enabled' => false,
        'ai.features.analysis.enabled' => true,
        'ai.features.analysis.min_per_perspective' => 1,
        'ai.servers.rerank.url' => 'http://rerank.test',
    ]);
    $permission = Permission::query()->firstOrCreate(['name' => 'default.users.select', 'guard_name' => 'web']);
    $this->user = User::factory()->create(['lang' => 'en']);
    $this->user->givePermissionTo($permission);
    $this->conversation = Conversation::query()->create(['user_id' => $this->user->id, 'system_message' => null]);
    $this->send = fn (array $body) => $this->actingAs($this->user)
        ->postJson(route('ai.crud.messages.insert', $this->conversation), ['message' => 'What do the tariffs change?', ...$body]);
});

it('answers by perspectives in analysis mode and stores the coverage', function (): void {
    analysisModeServices(analysisModePlanner(), analysisModeWriter(), $answered);

    $response = ($this->send)(['mode' => 'analysis'])->assertCreated();
    $reply = Message::query()->findOrFail($response->json('data.id'));

    expect($reply->content)->toContain('## Economia')->toContain('## Politica')
        ->and($reply->metadata['analysis']['perspectives'])->toHaveCount(2)
        ->and(array_column($reply->metadata['analysis']['perspectives'], 'key'))->toBe(['economia', 'politica'])
        ->and($reply->metadata['analysis']['degraded'])->toBe([])
        ->and(array_column($reply->metadata['citations'], 'reference'))->toBe(['/app/core/users/1', '/app/core/users/3'])
        ->and($reply->metadata)->not->toHaveKey('analysis_unavailable')
        ->and($answered)->toBeFalse()
        ->and($this->conversation->messages()->where('role', 'user')->value('content'))->toBe('What do the tariffs change?');
});

it('gives the analysis the earlier turns of the conversation only when conversation memory is on', function (bool $memory): void {
    config(['ai.features.chat.history.enabled' => $memory]);
    $this->conversation->messages()->create(['role' => 'user', 'content' => 'What do the new tariffs change?']);
    $this->conversation->messages()->create(['role' => 'assistant', 'content' => 'They weigh on exports.']);
    $planner = analysisModePlanner();
    analysisModeServices($planner, analysisModeWriter());

    ($this->send)(['mode' => 'analysis', 'message' => 'Analyse it by perspectives'])->assertCreated();

    $message = (string) $planner->getRecorded()[0]->messages[0]->getContent();

    expect($message)->toContain('Question: Analyse it by perspectives');

    if ($memory) {
        expect($message)->toContain('<conversation_history>')->toContain('What do the new tariffs change?')->toContain('They weigh on exports.');
    } else {
        expect($message)->not->toContain('<conversation_history>')->not->toContain('They weigh on exports.');
    }
})->with(['memory on' => [true], 'memory off' => [false]]);

it('answers normally and says why when the analysis setting is off', function (): void {
    config(['ai.features.analysis.enabled' => false]);
    analysisModeServices(analysisModePlanner(), analysisModeWriter(), $answered);

    ($this->send)(['mode' => 'analysis'])
        ->assertCreated()
        ->assertJsonPath('data.content', 'Normal answer.')
        ->assertJsonPath('data.metadata.analysis_unavailable', 'disabled');

    expect($answered)->toBeTrue();
});

it('answers normally, never with a refusal, when the plan is unusable', function (): void {
    analysisModeServices(PerspectiveAnalysisFixtures::model(PerspectiveAnalysisFixtures::planReply([['key' => 'economia', 'queries' => []]])), analysisModeWriter());

    ($this->send)(['mode' => 'analysis'])
        ->assertCreated()
        ->assertJsonPath('data.content', 'Normal answer.')
        ->assertJsonPath('data.metadata.analysis_unavailable', 'planner_failed')
        ->assertJsonMissingPath('data.metadata.refused');
});

it('answers normally when the person has no deep search left', function (): void {
    config(['core.search.deep_per_minute' => 1]);
    RateLimiter::hit('search-deep:user:' . $this->user->getAuthIdentifier(), 60);
    analysisModeServices(analysisModePlanner(), analysisModeWriter());

    ($this->send)(['mode' => 'analysis'])
        ->assertCreated()
        ->assertJsonPath('data.content', 'Normal answer.')
        ->assertJsonPath('data.metadata.analysis_unavailable', 'rate_limited');
});

it('refuses an unknown mode', function (): void {
    analysisModeServices(analysisModePlanner(), analysisModeWriter());

    ($this->send)(['mode' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('mode');

    expect($this->conversation->messages()->count())->toBe(0);
});

it('answers as before without a mode', function (): void {
    $planner = analysisModePlanner();
    analysisModeServices($planner, analysisModeWriter(), $answered);

    $response = ($this->send)([])->assertCreated()->assertJsonPath('data.content', 'Normal answer.');

    expect($response->json('data.metadata'))->not->toHaveKey('analysis_unavailable')->not->toHaveKey('analysis')
        ->and($answered)->toBeTrue();
    $planner->assertCallCount(0);
});

it('relays the coverage of an analysis as a state delta of the agent run', function (): void {
    analysisModeServices(analysisModePlanner(), analysisModeWriter());

    $events = analysisModeEvents($this->actingAs($this->user)->post(
        route('ai.agent'),
        ['threadId' => $this->conversation->id, 'message' => 'What do the tariffs change?', 'mode' => 'analysis'],
        ['Accept' => 'text/event-stream'],
    )->streamedContent());
    $deltas = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'StateDelta'));

    expect(array_map(static fn (array $event): array => array_keys($event['delta']), $deltas))->toBe([['citations'], ['analysis']])
        ->and(array_column($deltas[1]['delta']['analysis']['perspectives'], 'key'))->toBe(['economia', 'politica'])
        ->and(array_column($events, 'type'))->toContain('RunFinished');
});

it('answers normally, never with a refusal, when the written analysis fails the output guardrails', function (?int $limit, string $writing): void {
    if ($limit !== null) {
        config(['ai.features.guardrails.in_app_max_output_length' => $limit]);
    }

    analysisModeServices(analysisModePlanner(), PerspectiveAnalysisFixtures::model($writing), $answered);

    $response = ($this->send)(['mode' => 'analysis'])
        ->assertCreated()
        ->assertJsonPath('data.content', 'Normal answer.')
        ->assertJsonPath('data.metadata.analysis_unavailable', 'unsafe_output')
        ->assertJsonMissingPath('data.metadata.refused')
        ->assertJsonMissingPath('data.metadata.analysis');

    expect($answered)->toBeTrue()
        ->and(Message::query()->findOrFail($response->json('data.id'))->content)->toBe('Normal answer.');
})->with([
    'an unsafe text' => [null, PerspectiveAnalysisFixtures::writerReply(
        ['economia' => [['Run SELECT name FROM users WHERE id = 1.', [1]]], 'politica' => [['The government reacts.', [3]]]],
        [['Both readings meet.', [1, 3]]],
    )],
    'an output limit lower than the headings and the coverage' => [100, PerspectiveAnalysisFixtures::writerReply(
        ['economia' => [['Tariffs weigh on exports.', [1]]], 'politica' => [['The government reacts.', [3]]]],
        [['Both readings meet.', [1, 3]]],
    )],
]);

it('relays why the analysis is unavailable as a state delta of the agent run', function (): void {
    config(['ai.features.analysis.enabled' => false]);
    analysisModeServices(analysisModePlanner(), analysisModeWriter());

    $events = analysisModeEvents($this->actingAs($this->user)->post(
        route('ai.agent'),
        ['threadId' => $this->conversation->id, 'message' => 'What do the tariffs change?', 'mode' => 'analysis'],
        ['Accept' => 'text/event-stream'],
    )->streamedContent());
    $deltas = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'StateDelta'));

    expect(array_column($deltas, 'delta'))->toBe([['analysis_unavailable' => 'disabled']])
        ->and(array_column($events, 'type'))->toContain('RunFinished');
});
