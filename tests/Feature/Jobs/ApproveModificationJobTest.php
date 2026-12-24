<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Laraplate\AI\Data\ModerationResult;
use Laraplate\AI\Enums\ModerationApprovalMode;
use Laraplate\AI\Enums\ModerationVerdict;
use Laraplate\AI\Jobs\ApproveModificationJob;
use Laraplate\AI\Services\ModerationService;
use Laraplate\AI\Services\ModerationSystemUser;
use Laraplate\AI\Tests\Stubs\Moderation\ModeratedTestModel;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Data\ModerationInput;
use Laraplate\Core\Data\ModerationRequest;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Approval;
use Laraplate\Core\Models\Disapproval;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\ModerationAdapterRegistry;

beforeEach(function (): void {
    LocaleContext::set('en');
    ModeratedTestModel::createTable();

    $user_class = user_class();
    $this->system_user = $user_class::factory()->create([
        'email' => 'ai-moderator@system.local',
        'username' => 'ai-moderator',
    ]);
    $this->system_user->assignRole(Role::findOrCreate('superadmin', 'web'));

    config([
        'ai.features.moderation.enabled' => true,
        'permission.users.system' => $this->system_user->username,
        'ai.features.moderation.approval_mode' => ModerationApprovalMode::Threshold->value,
        'ai.features.moderation.threshold.approve' => 0.85,
        'ai.features.moderation.threshold.reject' => 0.85,
        'ai.features.moderation.votes' => true,
    ]);
});

afterEach(function (): void {
    ModeratedTestModel::dropTable();
});

function createModeratedModification(array $changes = []): Modification
{
    $author = User::factory()->create();

    $defaults = [
        'body' => ['original' => null, 'modified' => 'Test body'],
    ];

    return Modification::query()->create([
        'modifiable_type' => ModeratedTestModel::class,
        'modifiable_id' => null,
        'modifier_id' => $author->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5(json_encode($changes ?: $defaults)),
        'modifications' => array_merge($defaults, $changes),
    ]);
}

function mockModerationRegistry(ModerationRequest $request): ModerationAdapterRegistry
{
    $registry = Mockery::mock(ModerationAdapterRegistry::class);
    $registry->shouldReceive('supports')->andReturn(true);
    $registry->shouldReceive('build')->andReturn($request);

    return $registry;
}

function testModerationRequest(string $body = 'Test body'): ModerationRequest
{
    $input = new ModerationInput(
        subjectText: $body,
        locale: 'en',
        contextSections: ['Context' => 'Title'],
        profile: 'test.moderated',
    );

    return new ModerationRequest(
        input: $input,
        systemPrompt: 'Moderate.',
        userPrompt: $body,
    );
}

it('casts preliminary disapprove when uncertain and stores meta on disapproval', function (): void {
    $modification = createModeratedModification();

    $result = new ModerationResult(
        verdict: ModerationVerdict::Uncertain,
        confidence: 0.4,
        categories: ['off_topic'],
        reason: 'Cannot determine safety.',
        safeToAutoApprove: false,
    );

    $request = testModerationRequest();

    $service = Mockery::mock(ModerationService::class);
    $service->shouldReceive('analyze')->once()->andReturn($result);

    (new ApproveModificationJob($modification))->handle($service, mockModerationRegistry($request), app(ModerationSystemUser::class));

    $modification->refresh();
    $disapproval = Disapproval::query()->where('modification_id', $modification->id)->first();

    expect($modification->disapprovers_required)->toBe(2)
        ->and($modification->disapprovals()->count())->toBe(1)
        ->and($disapproval?->meta)->toMatchArray([
            'source' => 'ai',
            'status' => 'requires_human_review',
            'verdict' => 'uncertain',
            'confidence' => 0.4,
            'requires_human_approval' => true,
            'preliminary_disapproval' => true,
        ]);
});

it('auto approves when confidence is high and stores meta on approval', function (): void {
    $modification = createModeratedModification();

    $result = new ModerationResult(
        verdict: ModerationVerdict::Approve,
        confidence: 0.99,
        categories: [],
        reason: 'Clearly acceptable.',
        safeToAutoApprove: true,
    );

    $request = testModerationRequest('Test');

    $service = Mockery::mock(ModerationService::class);
    $service->shouldReceive('analyze')->once()->andReturn($result);

    (new ApproveModificationJob($modification))->handle($service, mockModerationRegistry($request), app(ModerationSystemUser::class));

    $approval = Approval::query()->where('modification_id', $modification->id)->first();

    expect(ModeratedTestModel::query()->count())->toBe(1)
        ->and($approval?->meta)->toMatchArray([
            'source' => 'ai',
            'status' => 'auto_approved',
            'verdict' => 'approve',
            'confidence' => 0.99,
        ]);
});

it('auto rejects when verdict is reject with high confidence and stores meta on disapproval', function (): void {
    $modification = createModeratedModification([
        'body' => ['original' => null, 'modified' => 'Spam spam spam'],
    ]);

    $result = new ModerationResult(
        verdict: ModerationVerdict::Reject,
        confidence: 0.99,
        categories: ['spam'],
        reason: 'Spam detected.',
        safeToAutoApprove: false,
    );

    $request = testModerationRequest('Spam');

    $service = Mockery::mock(ModerationService::class);
    $service->shouldReceive('analyze')->once()->andReturn($result);

    (new ApproveModificationJob($modification))->handle($service, mockModerationRegistry($request), app(ModerationSystemUser::class));

    $disapproval = Disapproval::query()->where('modification_id', $modification->id)->first();

    expect(ModeratedTestModel::query()->count())->toBe(0)
        ->and($disapproval?->meta)->toMatchArray([
            'source' => 'ai',
            'status' => 'auto_rejected',
            'verdict' => 'reject',
            'confidence' => 0.99,
            'categories' => ['spam'],
        ]);
});

it('never applies a request a human rejects after the AI preliminary disapproval', function (): void {
    $modification = createModeratedModification();
    $service = Mockery::mock(ModerationService::class);
    $service->shouldReceive('analyze')->once()->andReturn(new ModerationResult(
        verdict: ModerationVerdict::Uncertain,
        confidence: 0.4,
        categories: ['off_topic'],
        reason: 'Cannot determine safety.',
        safeToAutoApprove: false,
    ));
    (new ApproveModificationJob($modification))->handle($service, mockModerationRegistry(testModerationRequest()), app(ModerationSystemUser::class));

    $modification->refresh();
    expect($modification->disapprovers_required)->toBe(2)
        ->and($modification->active)->toBeTrue();

    $moderator = User::factory()->create();
    $moderator->assignRole(Role::findOrCreate('superadmin', 'web'));
    resolve(Laraplate\Core\Services\ModificationVoteService::class)->cast($moderator, $modification->fresh(), false, 'Off topic');

    expect($modification->fresh()->active)->toBeFalse()
        ->and($modification->fresh()->disapprovals()->count())->toBe(2)
        ->and(ModeratedTestModel::query()->count())->toBe(0);
});

it('applies an auto approval when the existing votes already exceed the lowered quorum', function (): void {
    $modification = createModeratedModification();
    $modification->update(['approvers_required' => 2]);
    Approval::query()->create([
        'approver_id' => User::factory()->create()->id,
        'approver_type' => User::class,
        'modification_id' => $modification->id,
        'meta' => ['source' => 'author_approve_permission'],
    ]);

    $service = Mockery::mock(ModerationService::class);
    $service->shouldReceive('analyze')->once()->andReturn(new ModerationResult(
        verdict: ModerationVerdict::Approve,
        confidence: 0.99,
        categories: [],
        reason: 'Clearly acceptable.',
        safeToAutoApprove: true,
    ));

    (new ApproveModificationJob($modification))->handle($service, mockModerationRegistry(testModerationRequest()), app(ModerationSystemUser::class));

    expect($modification->fresh()->active)->toBeFalse()
        ->and($modification->fresh()->approvals()->count())->toBe(2)
        ->and(ModeratedTestModel::query()->count())->toBe(1);
});

it('applies the approval quorum the existing votes reach when the uncertain fallback lowers it', function (): void {
    $modification = createModeratedModification();
    $modification->update(['approvers_required' => 2]);
    Approval::query()->create([
        'approver_id' => User::factory()->create()->id,
        'approver_type' => User::class,
        'modification_id' => $modification->id,
    ]);

    $service = Mockery::mock(ModerationService::class);
    $service->shouldReceive('analyze')->once()->andReturn(new ModerationResult(
        verdict: ModerationVerdict::Uncertain,
        confidence: 0.4,
        categories: [],
        reason: 'Cannot determine safety.',
        safeToAutoApprove: false,
    ));

    (new ApproveModificationJob($modification))->handle($service, mockModerationRegistry(testModerationRequest()), app(ModerationSystemUser::class));

    $modification->refresh();

    expect($modification->active)->toBeFalse()
        ->and($modification->approvers_required)->toBe(1)
        ->and($modification->disapprovals()->count())->toBe(1)
        ->and(ModeratedTestModel::query()->count())->toBe(1);
});

it('does not vote when ai votes are disabled and the analysis fails', function (): void {
    config(['ai.features.moderation.votes' => false]);
    $modification = createModeratedModification();

    $service = Mockery::mock(ModerationService::class);
    $service->shouldReceive('analyze')->once()->andThrow(new RuntimeException('provider down'));

    (new ApproveModificationJob($modification))->handle($service, mockModerationRegistry(testModerationRequest()), app(ModerationSystemUser::class));

    expect($modification->fresh()->disapprovals()->count())->toBe(0)
        ->and($modification->fresh()->disapprovers_required)->toBe(1);
});

it('votes as the system user without rotating its remember token or leaving it authenticated', function (): void {
    $this->system_user->forceFill(['remember_token' => 'kept-token'])->save();
    $modification = createModeratedModification();

    $service = Mockery::mock(ModerationService::class);
    $service->shouldReceive('analyze')->once()->andReturn(new ModerationResult(
        verdict: ModerationVerdict::Approve,
        confidence: 0.99,
        categories: [],
        reason: 'Clearly acceptable.',
        safeToAutoApprove: true,
    ));

    (new ApproveModificationJob($modification))->handle($service, mockModerationRegistry(testModerationRequest()), app(ModerationSystemUser::class));

    expect($this->system_user->fresh()->remember_token)->toBe('kept-token')
        ->and(Auth::user())->toBeNull()
        ->and($modification->fresh()->approvals()->where('approver_id', $this->system_user->id)->exists())->toBeTrue();
});
