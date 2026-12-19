<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Laraplate\AI\Ai\Agents\ChatAgent;
use Laraplate\AI\Enums\AssistantProfile;
use Laraplate\AI\Enums\AssistantTenantScope;
use Laraplate\AI\Models\Conversation;
use Laraplate\AI\Services\AssistAgentService;
use Laraplate\AI\Services\Assistance\AssistantAccessContext;
use Laraplate\AI\Services\Assistance\Contracts\InAppAssistanceServiceInterface;
use Laraplate\AI\Services\Assistance\Writes\WriteProposalService;
use Laraplate\AI\Services\ChatService;
use Laraplate\AI\Services\Tools\CrudToolProvider;
use Laraplate\AI\Tests\Stubs\Assistance\ScriptedAssistantFixtures;
use Laraplate\AI\Tests\Stubs\Assistance\ToolCallingFakeProvider;
use Laraplate\Core\Models\DynamicEntity;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Services\Crud\CrudService;
use Laraplate\Core\Services\Export\TabularCsvExporter;
use Laraplate\Core\Services\Export\TabularPdfExporter;
use Laraplate\Core\Support\PermissionName;
use NeuronAI\Chat\Messages\AssistantMessage;

uses(RefreshDatabase::class);

/**
 * @return array<string, mixed>
 */
function runExportAs(object $user, string $format = 'csv'): array
{
    Auth::login($user);
    $model = DynamicEntity::resolve('setting', module: 'core');
    $name = PermissionName::forModel($model, 'select');
    Permission::factory()->create(['name' => $name, 'guard_name' => 'web']);
    $user->givePermissionTo($name);
    Config::set('ai.features.tools.crud.entities', ['core.setting' => ['export']]);

    $request = Request::create('/app/ai/assist', 'POST');
    $request->setUserResolver(fn (): object => $user);
    $provider = new CrudToolProvider(
        resolve(CrudService::class),
        resolve(AuthorizationService::class),
        $request,
        resolve(TabularCsvExporter::class),
        resolve(TabularPdfExporter::class),
        resolve(WriteProposalService::class),
    );
    $conversation = Conversation::query()->create(['user_id' => $user->getKey()]);
    $context = new AssistantAccessContext(AssistantProfile::InAppAssistance, (string) $user->getAuthIdentifier(), AssistantTenantScope::Global, null, 'en', [], (string) $conversation->getKey());

    foreach ($provider->tools($context) as $definition) {
        if ($definition->name === 'crud_export_core_setting') {
            return ($definition->handler)(format: $format, columns: ['name', 'group_name']);
        }
    }

    throw new RuntimeException('export tool not offered');
}

beforeEach(function (): void {
    Storage::fake('local');
    $this->user = user_class()::factory()->create();
});

it('returns the export by reference with no file contents', function (): void {
    Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'alpha', 'group_name' => 'g1']);
    Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'beta', 'group_name' => 'g2']);

    $result = runExportAs($this->user);

    expect($result)->not->toHaveKey('error')
        ->and(json_encode($result))->not->toContain('contents')
        ->and(mb_strlen((string) json_encode($result)))->toBeLessThan(2048)
        ->and($result['file'])->toHaveKeys(['path', 'filename', 'mime', 'rows', 'truncated', 'download_url'])
        ->and($result['file']['rows'])->toBe(2)
        ->and($result['file']['truncated'])->toBeFalse()
        ->and($result['file']['mime'])->toBe('text/csv')
        ->and($result['file']['path'])->toStartWith('ai/exports/' . $this->user->getKey() . '/')->toEndWith('.csv');

    $stored = Storage::disk('local')->get($result['file']['path']);

    expect($stored)->toContain('name,group_name')
        ->and($stored)->toContain('alpha,g1')
        ->and(mb_substr_count(mb_trim($stored), "\n"))->toBe(2);
});

it('lets only the exporting user download the stored file through the signed link', function (): void {
    Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'alpha', 'group_name' => 'g1']);
    $result = runExportAs($this->user);
    $url = $result['file']['download_url'];

    Auth::logout();
    $this->getJson($url)->assertUnauthorized();

    $this->actingAs($this->user)->get($url)->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $other = user_class()::factory()->create();
    $this->flushSession();
    $this->actingAs($other)->get($url)->assertForbidden();
    $this->flushSession();
    $this->actingAs($this->user)->get($url . 'x')->assertForbidden();
});

it('keeps the download link in the reply metadata and on the agent stream', function (): void {
    Auth::login($this->user);
    $name = PermissionName::forModel(DynamicEntity::resolve('setting', module: 'core'), 'select');
    Permission::factory()->create(['name' => $name, 'guard_name' => 'web']);
    $this->user->givePermissionTo($name);
    Config::set('ai.features.tools.crud.entities', ['core.setting' => ['export']]);
    Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'alpha', 'group_name' => 'g1']);
    $conversation = Conversation::query()->create(['user_id' => $this->user->getKey()]);

    $request = Request::create('/app/ai/assistance', 'POST', ['message' => 'hello']);
    $request->setUserResolver(fn () => $this->user);
    app()->instance(Request::class, $request);
    $tools = new CrudToolProvider(
        resolve(CrudService::class),
        resolve(AuthorizationService::class),
        $request,
        resolve(TabularCsvExporter::class),
        resolve(TabularPdfExporter::class),
        resolve(WriteProposalService::class),
    );
    $real = app(ChatService::class);
    $chat = Mockery::mock(ChatService::class)->makePartial();
    $model = new ToolCallingFakeProvider([['crud_export_core_setting', ['format' => 'csv', 'columns' => ['name', 'group_name']]]], new AssistantMessage('Done.'));
    $chat->shouldReceive('buildProtectedAgent')->andReturnUsing(
        fn (...$arguments): ChatAgent => $real->buildProtectedAgent(...$arguments)->setAiProvider($model),
    );
    app()->instance(InAppAssistanceServiceInterface::class, ScriptedAssistantFixtures::inAppService($request, chat: $chat, tools: $tools));

    $events = [];

    foreach (resolve(AssistAgentService::class)->events($conversation, $this->user, 'Export the settings.') as $event) {
        $events[] = $event;
    }

    $reply = $conversation->messages()->where('role', 'assistant')->sole();
    $export = $reply->metadata['exports'][0];
    $deltas = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'StateDelta' && isset($event['delta']['exports'])));

    expect($export)->toMatchArray(['filename' => 'core_setting_export.csv', 'rows' => 1, 'truncated' => false])
        ->and($export['download_url'])->toContain('/ai/exports/' . $this->user->getKey() . '/')->toContain('signature=')
        ->and($deltas)->toHaveCount(1)
        ->and($deltas[0]['delta']['exports'][0]['download_url'])->toBe($export['download_url']);
});
