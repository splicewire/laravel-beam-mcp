<?php

use Splicewire\Beam\Mcp\McpToolManifest;
use Splicewire\Beam\Mcp\Tests\Fixtures\FakeDeclaredTool;

/**
 * ai-maturity-angle 10 (root 460b4ac0): the manifest.json bytes a host gets with no advertised filter bound. This file
 * was committed and run green BEFORE the filter existed, so the same bytes at head prove the default filter is identity.
 */
test('the default manifest.json bytes are pinned', function () {
    app(McpToolManifest::class)->registerClass(FakeDeclaredTool::class);

    expect($this->get('/beam/mcp/manifest.json')->assertOk()->getContent())
        ->toBe('{"items":[{"name":"fake-declared-tool","title":"Fake Declared","description":"Fake Declared Tool"}]}');
});
