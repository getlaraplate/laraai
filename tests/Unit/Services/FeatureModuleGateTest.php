<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Laraplate\AI\Services\FeatureModuleGate;
use Laraplate\AI\Tests\Unit\SearchableModelStub;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;

it('allows any module when the allowlist is empty', function (): void {
    Config::set('ai.features.embeddings.modules', []);

    expect(FeatureModuleGate::allows('embeddings', new SearchableModelStub))->toBeTrue()
        ->and(FeatureModuleGate::allows('embeddings', new Setting))->toBeTrue();
});

it('allows any module when the allowlist key is missing', function (): void {
    Config::set('ai.features.embeddings', ['models' => []]);

    expect(FeatureModuleGate::allows('embeddings', new SearchableModelStub))->toBeTrue();
});

it('restricts to the listed modules', function (): void {
    Config::set('ai.features.embeddings.modules', ['ai']);

    // SearchableModelStub is Laraplate\AI\Tests\Unit\... → module "AI".
    expect(FeatureModuleGate::allows('embeddings', new SearchableModelStub))->toBeTrue()
        // Setting is Laraplate\Core\... → module "Core", not listed.
        ->and(FeatureModuleGate::allows('embeddings', new Setting))->toBeFalse();
});

it('matches module names case-insensitively', function (): void {
    Config::set('ai.features.translation.modules', ['CMS', 'Ai']);

    expect(FeatureModuleGate::allows('translation', new SearchableModelStub))->toBeTrue();
});

it('excludes models outside any module when an allowlist is set', function (): void {
    Config::set('ai.features.embeddings.modules', ['ai']);

    expect(FeatureModuleGate::allows('embeddings', new App\Models\User))->toBeFalse();
});

it('reads the allowlist per feature independently', function (): void {
    Config::set('ai.features.embeddings.modules', ['ai']);
    Config::set('ai.features.translation.modules', ['cms']);

    expect(FeatureModuleGate::allows('embeddings', new SearchableModelStub))->toBeTrue()
        ->and(FeatureModuleGate::allows('translation', new SearchableModelStub))->toBeFalse();
});

it('asks the namespace resolver which module owns a model', function (): void {
    // The stub's namespace is declared as the root of a module called Blog: only the resolver can know that.
    $real = app(IModuleNamespaceResolver::class);
    $root = Str::beforeLast(SearchableModelStub::class, '\\');
    app()->instance(IModuleNamespaceResolver::class, new FakeModuleNamespaceResolver(['Blog' => $root], [], $real));

    try {
        Config::set('ai.features.embeddings.modules', ['blog']);
        $allowed_as_blog = FeatureModuleGate::allows('embeddings', new SearchableModelStub);

        Config::set('ai.features.embeddings.modules', ['ai']);
        $allowed_as_ai = FeatureModuleGate::allows('embeddings', new SearchableModelStub);
    } finally {
        app()->instance(IModuleNamespaceResolver::class, $real);
    }

    expect($allowed_as_blog)->toBeTrue()
        ->and($allowed_as_ai)->toBeFalse();
});
