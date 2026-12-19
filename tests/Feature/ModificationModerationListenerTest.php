<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Laraplate\AI\Jobs\ApproveModificationJob;
use Laraplate\AI\Listeners\HandleModificationModerationListener;
use Laraplate\AI\Services\ModerationEntitySettings;
use Laraplate\AI\Tests\Stubs\Moderation\ModeratedTestModel;
use Laraplate\AI\Tests\Stubs\Moderation\ModeratedTestModelAdapter;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Events\ModificationRequiresModeration;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\ModerationAdapterRegistry;

beforeEach(function (): void {
    ModeratedTestModel::createTable();
    $registry = app(ModerationAdapterRegistry::class);
    $registry->register(new ModeratedTestModelAdapter());

    $this->system_user = User::factory()->create(['username' => 'system']);
    config([
        'ai.features.moderation.enabled' => true,
        'ai.features.moderation.queue' => 'default',
        'permission.users.system' => 'system',
    ]);

    config([ModerationEntitySettings::configKeyFor(new ModeratedTestModel()) => true]);
});

afterEach(function (): void {
    ModeratedTestModel::dropTable();
});

it('dispatches approve modification job', function (): void {
    Queue::fake();

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('listener'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification));

    Queue::assertPushed(ApproveModificationJob::class);
});

it('skips when feature is disabled', function (): void {
    Queue::fake();
    config(['ai.features.moderation.enabled' => false]);

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'active' => true,
        'operation' => Operation::Create,
        'md5' => md5('off'),
        'modifications' => [],
    ]);

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification));

    Queue::assertNothingPushed();
});

it('skips when ai moderation is disabled for the modifiable model', function (): void {
    Queue::fake();

    config([ModerationEntitySettings::configKeyFor(new ModeratedTestModel()) => false]);

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('no-ai-mod'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification));

    Queue::assertNothingPushed();
});

it('skips when no moderation adapter is registered for the modifiable type', function (): void {
    Queue::fake();

    $modification = Modification::query()->create([
        'modifiable_type' => User::class,
        'modifiable_id' => $this->system_user->id,
        'active' => true,
        'operation' => Operation::Create,
        'md5' => md5('user-mod'),
        'modifications' => ['name' => ['original' => 'a', 'modified' => 'b']],
    ]);

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification));

    Queue::assertNothingPushed();
});

it('skips when the system user is not configured', function (): void {
    Queue::fake();
    config(['permission.users.system' => '']);

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('no-system-user'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification));

    Queue::assertNothingPushed();
});

it('skips when no user carries the configured system username', function (): void {
    Queue::fake();
    config(['permission.users.system' => 'no-such-system-user']);

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('missing-system-user'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);

    $event = new ModificationRequiresModeration($modification);
    app(HandleModificationModerationListener::class)->handle($event);

    Queue::assertNothingPushed();
    expect($event->isHandled())->toBeFalse();
});

it('skips inactive modifications', function (): void {
    Queue::fake();

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => false,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('inactive'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification));

    Queue::assertNothingPushed();
});

it('caches async moderation events for later correlation', function (): void {
    Queue::fake();

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('cache-async'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);

    $event = new ModificationRequiresModeration($modification);

    Cache::shouldReceive('put')
        ->once()
        ->withArgs(function (string $key, mixed $value, DateTimeInterface $ttl) use ($modification, $event): bool {
            return $key === 'modification_moderation:' . $modification->id
                && $value === $event;
        });

    app(HandleModificationModerationListener::class)->handle($event);

    Queue::assertPushed(ApproveModificationJob::class);
});

it('does not cache sync moderation events', function (): void {
    Queue::fake();

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('cache-sync'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);

    Cache::shouldReceive('put')->never();

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification, sync: true));

    Queue::assertPushed(ApproveModificationJob::class);
});

it('evaluates moderation support from a loaded modifiable model', function (): void {
    Queue::fake();

    $moderated = ModeratedTestModel::query()->create(['body' => 'Hi']);

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => $moderated->id,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('loaded-modifiable'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);
    $modification->setRelation('modifiable', $moderated);

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification));

    Queue::assertPushed(ApproveModificationJob::class);
});

it('skips when the modifiable class does not exist', function (): void {
    Queue::fake();

    $modification = Modification::query()->create([
        'modifiable_type' => 'App\\Models\\DoesNotExist',
        'modifiable_id' => null,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('missing-class'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification));

    Queue::assertNothingPushed();
});

it('skips when the modifiable class is not an eloquent model', function (): void {
    $listener = app(HandleModificationModerationListener::class);
    $method = new ReflectionMethod($listener, 'modifiableSupportsAiModeration');

    $modification = Mockery::mock(Modification::class);
    $modification->shouldReceive('getAttribute')->andReturnUsing(
        static fn (string $key): mixed => match ($key) {
            'modifiable' => null,
            'modifiable_type' => Illuminate\Support\Collection::class,
            default => null,
        },
    );

    expect($method->invoke($listener, $modification))->toBeFalse();
});

it('skips when the modifiable model does not use approval workflows', function (): void {
    Queue::fake();

    $registry = Mockery::mock(ModerationAdapterRegistry::class);
    $registry->shouldReceive('supports')->andReturn(true);
    app()->instance(ModerationAdapterRegistry::class, $registry);

    $modification = Modification::query()->create([
        'modifiable_type' => User::class,
        'modifiable_id' => $this->system_user->id,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('no-approvals'),
        'modifications' => ['name' => ['original' => 'a', 'modified' => 'b']],
    ]);

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification));

    Queue::assertNothingPushed();

    app()->forgetInstance(ModerationAdapterRegistry::class);
    app(ModerationAdapterRegistry::class)->register(new ModeratedTestModelAdapter());
});

it('does not cache events when the modification has no cacheable key', function (): void {
    Queue::fake();

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('no-cache-key'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);

    $modification = Mockery::mock($modification)->makePartial();
    $modification->shouldReceive('getKey')->andReturn(null);

    Cache::spy();

    app(HandleModificationModerationListener::class)->handle(new ModificationRequiresModeration($modification));

    Cache::shouldNotHaveReceived('put');
    Queue::assertPushed(ApproveModificationJob::class);
});

it('puts the moderation job on the queue the setting names when the listener runs', function (): void {
    Queue::fake();

    $listener = app(HandleModificationModerationListener::class);
    config(['ai.features.moderation.queue' => 'ai-moderation']);

    $modification = Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => $this->system_user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('queue-setting'),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Hi']],
    ]);

    $listener->handle(new ModificationRequiresModeration($modification));

    Queue::assertPushedOn('ai-moderation', ApproveModificationJob::class);
});
