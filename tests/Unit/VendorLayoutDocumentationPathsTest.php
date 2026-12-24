<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\AI\Exceptions\AssistancePolicyViolationException;
use Laraplate\AI\Services\Assistance\AssistantPromptContext;
use Laraplate\AI\Services\Assistance\Policies\AssistanceContextPolicy;
use Laraplate\AI\Services\Assistance\Policies\AssistanceSafetyDecision;
use Laraplate\AI\Services\Assistance\Policies\CallableAssistanceSafetyClassifier;
use Laraplate\AI\Services\DocumentationService;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;
use Laraplate\Core\Tests\Support\UsesVendorLayoutFixture;
use Nwidart\Modules\Facades\Module as Modules;
use Nwidart\Modules\Module;

uses(RefreshDatabase::class, UsesVendorLayoutFixture::class);

it('reads the AI vendor from the module without a Modules path', function (): void {
    // The native modules are Core and the Laraplate packages Core suggests, in the order the repository scans them.
    $core_composer = json_decode((string) file_get_contents(module_path('Core', 'composer.json')), true, 512, JSON_THROW_ON_ERROR);
    $native_packages = [
        $core_composer['name'],
        ...array_filter(array_keys($core_composer['suggest']), static fn (string $package): bool => str_starts_with($package, 'getlaraplate/')),
    ];
    $native_modules = array_values(array_map(
        static fn (Module $module): string => $module->getName(),
        array_filter(Modules::all(), static fn (Module $module): bool => in_array($module->getComposerAttr('name'), $native_packages, true)),
    ));
    sort($native_modules);

    expect($native_modules)->toHaveCount(count($native_packages))->toContain('AI', 'Core');

    $native_rag = array_map(
        static fn (string $module): string => base_path("Modules/{$module}/docs/rag"),
        $native_modules,
    );

    expect(rag_paths())->toBe([...$native_rag, base_path('docs/rag')]);

    // Native modules read docs/rag alone, so a configured subpath reaches the application only.
    config()->set('ai.features.faq.documentation_path', 'docs');

    expect(rag_paths())->toBe([...$native_rag, base_path('docs/rag'), base_path('docs')]);

    // No Modules folder: AI is not installed, and nothing is read from Modules/AI/composer.json in its place.
    // Without a native vendor the fixture module, of the same vendor, is read like an application module.
    $this->useVendorLayoutFixture();
    $empty_modules = sys_get_temp_dir() . '/vendor-layout-no-modules-' . uniqid();
    mkdir($empty_modules);
    config()->set('modules.paths.modules', $empty_modules);
    config()->set('ai.features.faq.documentation_path', 'docs/guide');

    try {
        $paths = rag_paths(onlyModule: 'Probe');
    } finally {
        rmdir($empty_modules);
    }

    expect($paths)->toBe([
        $this->vendorLayoutModulePath() . '/docs/rag',
        $this->vendorLayoutModulePath() . '/docs/guide',
    ]);
});

it('keys vendor module documentation by module name', function (): void {
    app()->instance(IModuleNamespaceResolver::class, new FakeModuleNamespaceResolver(
        roots: [],
        paths: ['CMS' => base_path('vendor/getlaraplate/laracms')],
        fallback: app(IModuleNamespaceResolver::class),
    ));
    $service = new DocumentationService;
    $prefix = new ReflectionMethod($service, 'prefixFromHelperPath');

    expect($prefix->invoke($service, base_path('vendor/getlaraplate/laracms/docs/rag')))->toBe('faq-module-CMS')
        ->and($prefix->invoke($service, base_path('vendor/getlaraplate/laracms/docs/rag/')))->toBe('faq-module-CMS')
        ->and($prefix->invoke($service, base_path('Modules/CMS/docs/rag')))->toBe('faq-module-CMS')
        ->and($prefix->invoke($service, base_path('vendor/getlaraplate/laracms/docs/guide')))->toBe('faq-config')
        ->and($prefix->invoke($service, base_path('vendor/getlaraplate/laracms/nested/docs/rag')))->toBe('faq-config')
        ->and($prefix->invoke($service, base_path('docs/rag')))->toBe('faq-app-rag')
        ->and($prefix->invoke($service, '/tmp/custom-rag'))->toBe('faq-config');
});

it('treats a vendor path as sensitive', function (string $path): void {
    $policy = new AssistanceContextPolicy(new CallableAssistanceSafetyClassifier(
        static fn (string $input): string => AssistanceSafetyDecision::Safe->value,
    ));
    $context = static fn (string $label, string $content): AssistantPromptContext => new AssistantPromptContext(
        policyVersion: 'in-app-v1',
        presentationPreferences: [],
        safeCitations: [['label' => $label]],
        authorizedResults: [['content' => $content]],
    );

    expect($policy->validate($context('Getting started', 'Open the menu.')))->toBeInstanceOf(AssistantPromptContext::class)
        ->and(fn (): AssistantPromptContext => $policy->validate($context($path, 'Open the menu.')))
        ->toThrow(static function (AssistancePolicyViolationException $exception): void {
            expect($exception->reasonCode)->toBe('unsafe_citation');
        })
        ->and(fn (): AssistantPromptContext => $policy->validate($context('Getting started', $path)))
        ->toThrow(static function (AssistancePolicyViolationException $exception): void {
            expect($exception->reasonCode)->toBe('unsafe_context_value');
        });
})->with([
    'relative' => 'vendor/getlaraplate/laracms/docs/rag/intro.md',
    'absolute' => '/opt/shop/vendor/getlaraplate/laracms/README.md',
]);
