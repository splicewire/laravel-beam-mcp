<?php

use Splicewire\Beam\Mcp\Advertising\AdvertisedToolFilter;
use Splicewire\Beam\Mcp\Advertising\PassThroughAdvertisedToolFilter;
use Splicewire\Beam\Mcp\McpToolManifest;
use Splicewire\Beam\Mcp\Tests\Fixtures\FakeDeclaredTool;
use Splicewire\Beam\Mcp\Tests\Fixtures\FakeHandAuthoredTool;
use Splicewire\Beam\Mcp\Tests\Fixtures\FakeOutputOnlyTool;

/**
 * ai-maturity-angle 10 (root 460b4ac0): a host-bindable filter between the registry and the advertised catalog.
 * McpManifestBytesTest pins that the default leaves manifest.json byte-identical.
 */
test('the default filter is identity', function () {
    $classes = [FakeOutputOnlyTool::class, FakeDeclaredTool::class, FakeHandAuthoredTool::class];

    expect(app(AdvertisedToolFilter::class))->toBeInstanceOf(PassThroughAdvertisedToolFilter::class)
        ->and(app(AdvertisedToolFilter::class)->filter($classes))->toBe($classes);
});

test('a bound filter removes tools from manifest.json and leaves the registry and the item shape alone', function () {
    $manifest = app(McpToolManifest::class);
    $manifest->registerClass(FakeDeclaredTool::class);
    $manifest->registerClass(FakeHandAuthoredTool::class);
    $manifest->registerClass(FakeOutputOnlyTool::class);

    $all = $this->get('/beam/mcp/manifest.json')->assertOk()->json('items');
    $kept = collect($all)->firstWhere('name', app(FakeDeclaredTool::class)->name());

    app()->bind(AdvertisedToolFilter::class, fn () => new class implements AdvertisedToolFilter
    {
        public function filter(array $toolClasses): array
        {
            return array_values(array_filter($toolClasses, fn (string $class): bool => $class === FakeDeclaredTool::class));
        }
    });

    $items = $this->get('/beam/mcp/manifest.json')->assertOk()->json('items');

    expect($all)->toHaveCount(3)
        ->and($items)->toBe([$kept])
        ->and($manifest->all())->toHaveCount(3);
});
