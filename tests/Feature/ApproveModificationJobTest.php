<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Laraplate\AI\Data\ModerationResult;
use Laraplate\AI\Enums\ModerationVerdict;
use Laraplate\AI\Jobs\ApproveModificationJob;
use Laraplate\AI\Services\ModerationService;
use Laraplate\AI\Services\ModerationSystemUser;
use Laraplate\AI\Tests\Stubs\Moderation\ModeratedTestModel;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Data\ModerationInput;
use Laraplate\Core\Data\ModerationRequest;
use Laraplate\Core\Events\ModificationPreProcessingCompleted;
use Laraplate\Core\Models\Approval;
use Laraplate\Core\Models\Disapproval;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\ModerationAdapterRegistry;

beforeEach(function (): void {
    ModeratedTestModel::createTable();
    $user_class = user_class();
    $this->system_user = $user_class::factory()->create(['username' => 'ai-moderator']);
    $this->system_user->assignRole(Role::findOrCreate('superadmin', 'web'));

    config([
        'ai.features.moderation.enabled' => true,
        'permission.users.system' => $this->system_user->username,
        'ai.features.moderation.votes' => true,
        'ai.features.moderation.approval_mode' => 'threshold',
        'ai.features.moderation.threshold.approve' => 0.85,
        'ai.features.moderation.threshold.reject' => 0.85,
    ]);
});

afterEach(function (): void {
    ModeratedTestModel::dropTable();
});

function createPendingModeration(): Modification
{
    return Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => User::factory()->create()->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5((string) microtime(true)),
        'modifications' => ['body' => ['original' => null, 'modified' => 'Moderation body']],
    ]);
}

function moderationRequestStub(): ModerationRequest
{
    return new ModerationRequest(
        input: new ModerationInput(
            subjectText: 'Moderation body',
            locale: 'en',
            contextSections: [],
            profile: 'test',
        ),
        systemPrompt: 'system',
        userPrompt: 'user',
    );
}

function bindModerationStack(ModerationResult $result, bool $supports = true): void
{
    $service = Mockery::mock(ModerationService::class);
    $service->shouldReceive('analyze')->andReturn($result);
    app()->instance(ModerationService::class, $service);

    $registry = Mockery::mock(ModerationAdapterRegistry::class);
    $registry->shouldReceive('supports')->andReturn($supports);
    $registry->shouldReceive('build')->andReturn(moderationRequestStub());
    app()->instance(ModerationAdapterRegistry::class, $registry);
}

it('skips inactive modifications', function (): void {
    Event::fake([ModificationPreProcessingCompleted::class]);

    $modification = createPendingModeration();
    $modification->update(['active' => false]);

    (new ApproveModificationJob($modification))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    Event::assertNotDispatched(ModificationPreProcessingCompleted::class);
});

it('skips when the system user is not configured', function (): void {
    Event::fake([ModificationPreProcessingCompleted::class]);
    config(['permission.users.system' => '']);

    (new ApproveModificationJob(createPendingModeration()))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    Event::assertNotDispatched(ModificationPreProcessingCompleted::class);
});

it('skips when no user carries the configured system username', function (): void {
    Event::fake([ModificationPreProcessingCompleted::class]);
    config(['permission.users.system' => 'no-such-system-user']);

    (new ApproveModificationJob(createPendingModeration()))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    Event::assertNotDispatched(ModificationPreProcessingCompleted::class);
    expect(Approval::query()->count())->toBe(0)
        ->and(Disapproval::query()->count())->toBe(0);
});

it('dispatches preprocessing completed without voting when adapter is unsupported', function (): void {
    Event::fake([ModificationPreProcessingCompleted::class]);
    bindModerationStack(
        new ModerationResult(
            verdict: ModerationVerdict::Approve,
            confidence: 1.0,
            categories: [],
            reason: 'ok',
            safeToAutoApprove: true,
        ),
        supports: false,
    );

    (new ApproveModificationJob(createPendingModeration()))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    Event::assertDispatched(ModificationPreProcessingCompleted::class);
    expect(Approval::query()->count())->toBe(0);
});

it('skips voting when ai participation is disabled', function (): void {
    Event::fake([ModificationPreProcessingCompleted::class]);
    config(['ai.features.moderation.votes' => false]);

    bindModerationStack(new ModerationResult(
        verdict: ModerationVerdict::Approve,
        confidence: 1.0,
        categories: [],
        reason: 'ok',
        safeToAutoApprove: true,
    ));

    (new ApproveModificationJob(createPendingModeration()))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    Event::assertDispatched(ModificationPreProcessingCompleted::class);
    expect(Approval::query()->count())->toBe(0);
});

it('routes threshold mode to uncertain when auto approval is unsafe', function (): void {
    bindModerationStack(new ModerationResult(
        verdict: ModerationVerdict::Approve,
        confidence: 0.99,
        categories: [],
        reason: 'Unsafe content',
        safeToAutoApprove: false,
    ));

    $modification = createPendingModeration();

    (new ApproveModificationJob($modification))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    $modification->refresh();
    expect($modification->disapprovers_required)->toBe(2);
    expect(Disapproval::query()->where('modification_id', $modification->id)->exists())->toBeTrue();
});

it('ensures a modifiable placeholder exists before casting votes', function (): void {
    $modification = createPendingModeration();
    $job = new ApproveModificationJob($modification);
    $method = new ReflectionMethod($job, 'ensureModifiableRelation');
    $method->invoke($job, $modification);

    expect($modification->modifiable)->toBeInstanceOf(ModeratedTestModel::class);
});

it('builds structured vote metadata for ai moderation', function (): void {
    $job = new ApproveModificationJob(createPendingModeration());
    $method = new ReflectionMethod($job, 'buildVoteMeta');
    $result = new ModerationResult(
        verdict: ModerationVerdict::Reject,
        confidence: 0.91,
        categories: ['spam'],
        reason: 'Spam',
        safeToAutoApprove: false,
    );

    $meta = $method->invoke($job, $result, 'auto_rejected', ['extra' => true]);

    expect($meta)->toMatchArray([
        'source' => 'ai',
        'status' => 'auto_rejected',
        'verdict' => ModerationVerdict::Reject->value,
        'confidence' => 0.91,
        'categories' => ['spam'],
        'reason' => 'Spam',
        'extra' => true,
    ]);
});

it('auto rejects high-confidence rejections in threshold mode', function (): void {
    bindModerationStack(new ModerationResult(
        verdict: ModerationVerdict::Reject,
        confidence: 0.95,
        categories: ['spam'],
        reason: 'Spam detected',
        safeToAutoApprove: false,
    ));

    $modification = createPendingModeration();

    (new ApproveModificationJob($modification))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    expect(Disapproval::query()->where('modification_id', $modification->id)->exists())->toBeTrue();
    expect(Disapproval::query()->first()?->meta['status'] ?? null)->toBe('auto_rejected');
});

it('applies uncertain fallback when confidence is below threshold', function (): void {
    bindModerationStack(new ModerationResult(
        verdict: ModerationVerdict::Approve,
        confidence: 0.5,
        categories: [],
        reason: 'Low confidence',
        safeToAutoApprove: true,
    ));

    $modification = createPendingModeration();

    (new ApproveModificationJob($modification))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    $modification->refresh();
    expect($modification->disapprovers_required)->toBe(2);
    expect(Disapproval::query()->where('modification_id', $modification->id)->exists())->toBeTrue();
    expect(Disapproval::query()->first()?->meta['status'] ?? null)->toBe('requires_human_review');
});

it('casts the first ai vote in dual approval mode', function (): void {
    config(['ai.features.moderation.approval_mode' => 'dual']);

    bindModerationStack(new ModerationResult(
        verdict: ModerationVerdict::Approve,
        confidence: 0.95,
        categories: [],
        reason: 'Preliminary approve',
        safeToAutoApprove: true,
    ));

    $modification = createPendingModeration();

    (new ApproveModificationJob($modification))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    $modification->refresh();
    expect($modification->approvers_required)->toBe(2)
        ->and($modification->disapprovers_required)->toBe(2);
    expect(Approval::query()->where('modification_id', $modification->id)->exists())->toBeTrue();
    expect(Approval::query()->first()?->meta['requires_human_approval'] ?? null)->toBeTrue();
});

it('casts preliminary disapproval in dual mode when ai rejects', function (): void {
    config(['ai.features.moderation.approval_mode' => 'dual']);

    bindModerationStack(new ModerationResult(
        verdict: ModerationVerdict::Reject,
        confidence: 0.95,
        categories: ['toxic'],
        reason: 'Toxic content',
        safeToAutoApprove: false,
    ));

    $modification = createPendingModeration();

    (new ApproveModificationJob($modification))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    expect(Disapproval::query()->where('modification_id', $modification->id)->exists())->toBeTrue();
    expect(Disapproval::query()->first()?->meta['preliminary_disapproval'] ?? null)->toBeTrue();
});

it('falls back to human review when moderation analysis fails', function (): void {
    $service = Mockery::mock(ModerationService::class);
    $service->shouldReceive('analyze')->andThrow(new RuntimeException('provider down'));
    app()->instance(ModerationService::class, $service);

    $registry = Mockery::mock(ModerationAdapterRegistry::class);
    $registry->shouldReceive('supports')->andReturn(true);
    $registry->shouldReceive('build')->andReturn(moderationRequestStub());
    app()->instance(ModerationAdapterRegistry::class, $registry);

    $modification = createPendingModeration();

    (new ApproveModificationJob($modification))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    expect(Disapproval::query()->where('modification_id', $modification->id)->exists())->toBeTrue();
    expect($modification->fresh()?->disapprovers_required)->toBe(2);
});

it('always dispatches preprocessing completed event', function (): void {
    Event::fake([ModificationPreProcessingCompleted::class]);

    bindModerationStack(new ModerationResult(
        verdict: ModerationVerdict::Approve,
        confidence: 0.95,
        categories: [],
        reason: 'ok',
        safeToAutoApprove: true,
    ));

    $modification = createPendingModeration();

    (new ApproveModificationJob($modification))->handle(
        app(ModerationService::class),
        app(ModerationAdapterRegistry::class),
        app(ModerationSystemUser::class),
    );

    Event::assertDispatched(
        ModificationPreProcessingCompleted::class,
        fn (ModificationPreProcessingCompleted $event): bool => $event->modification->is($modification)
            && $event->processing_type === 'ai_approval',
    );
});
