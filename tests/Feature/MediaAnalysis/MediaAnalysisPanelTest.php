<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Laraplate\AI\Enums\MediaAnalysisStatus;
use Laraplate\AI\Jobs\AnalyzeMediaJob;
use Laraplate\AI\Models\MediaAnalysis;
use Laraplate\Core\Filament\Resources\Media\Pages\ViewMedia;
use Laraplate\Core\Models\Media;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Livewire\Livewire;

function aiPanelUser(): User
{
    if (! class_exists(App\Models\User::class)) {
        class_alias(User::class, App\Models\User::class);
    }

    /** @var App\Models\User $user */
    $user = App\Models\User::query()->create(User::factory()->raw());
    $user->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));

    return $user;
}

function claimedMediaWithAnalysis(string $hash = 'panel-hash'): Media
{
    $media = new Media();
    $media->forceFill([
        'collection_name' => 'default',
        'name' => 'photo',
        'file_name' => 'photo.jpg',
        'mime_type' => 'image/jpeg',
        'disk' => 'public',
        'size' => 1024,
        'model_type' => User::class,
        'model_id' => 1,
        'custom_properties' => ['content_hash' => $hash],
        'manipulations' => [],
        'generated_conversions' => [],
        'responsive_images' => [],
    ]);
    $media->saveQuietly();

    MediaAnalysis::factory()->create([
        'content_hash' => $hash,
        'idea' => 'the enduring idea',
        'intent' => 'to inform',
        'entities' => ['lighthouse', 'sea'],
        'analysis_status' => MediaAnalysisStatus::Completed,
        'analysis_model_version' => 'anthropic:claude-sonnet-5',
    ]);

    return $media;
}

beforeEach(function (): void {
    config()->set('ai.features.embeddings.enabled', false);
    Filament::setCurrentPanel('admin');
});

it('shows the AI analysis panel and re-analyze action when the switch is on', function (): void {
    config()->set('ai.features.media_analysis.enabled', true);
    $this->actingAs(aiPanelUser());

    $media = claimedMediaWithAnalysis();

    Livewire::test(ViewMedia::class, ['record' => $media->getKey()])
        ->assertOk()
        ->assertSee('the enduring idea')
        ->assertSee('lighthouse')
        ->assertActionVisible('reanalyzeMedia');
});

it('re-queues the analysis job from the panel action', function (): void {
    config()->set('ai.features.media_analysis.enabled', true);
    Bus::fake([AnalyzeMediaJob::class]);
    $this->actingAs(aiPanelUser());

    $media = claimedMediaWithAnalysis();

    Livewire::test(ViewMedia::class, ['record' => $media->getKey()])
        ->callAction('reanalyzeMedia')
        ->assertHasNoActionErrors();

    Bus::assertDispatched(AnalyzeMediaJob::class);
});

it('hides the AI panel and action when the switch is off', function (): void {
    config()->set('ai.features.media_analysis.enabled', false);
    $this->actingAs(aiPanelUser());

    $media = claimedMediaWithAnalysis();

    Livewire::test(ViewMedia::class, ['record' => $media->getKey()])
        ->assertOk()
        ->assertDontSee('the enduring idea')
        ->assertActionDoesNotExist('reanalyzeMedia');
});

it('offers the new analysis to who may update the record the media belongs to', function (): void {
    config()->set('ai.features.media_analysis.enabled', true);
    $media = claimedMediaWithAnalysis();
    $owner = User::factory()->create();
    $media->forceFill(['model_type' => $owner->getMorphClass(), 'model_id' => $owner->getKey()])->saveQuietly();
    Permission::findOrCreate(PermissionName::forClass(User::class, 'select'), 'web');
    $user = BackofficeBrowser::signIn($media, 'select', 'update');

    Livewire::test(ViewMedia::class, ['record' => $media->getKey()])->assertOk()->assertActionHidden('reanalyzeMedia');
    BackofficeBrowser::grant($user, PermissionName::forClass(User::class, 'update'));
    Livewire::test(ViewMedia::class, ['record' => $media->getKey()])->assertOk()->assertActionVisible('reanalyzeMedia');
});

it('asks the permission of the media itself when nothing owns it', function (): void {
    config()->set('ai.features.media_analysis.enabled', true);
    $media = claimedMediaWithAnalysis();
    $media->forceFill(['model_id' => 999_999])->saveQuietly();
    $user = BackofficeBrowser::signIn($media, 'select');

    Livewire::test(ViewMedia::class, ['record' => $media->getKey()])->assertOk()->assertActionHidden('reanalyzeMedia');
    BackofficeBrowser::grant($user, PermissionName::forClass(Media::class, 'update'));
    Livewire::test(ViewMedia::class, ['record' => $media->getKey()])->assertOk()->assertActionVisible('reanalyzeMedia');
});
