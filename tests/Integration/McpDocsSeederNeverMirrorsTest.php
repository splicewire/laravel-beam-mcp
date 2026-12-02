<?php

namespace Splicewire\Beam\Mcp\Tests\Integration;

use Illuminate\Support\Facades\Storage;
use Splicewire\Beam\Mcp\Database\Seeders\McpDocsSeeder;

/**
 * beam-docs-satellite#72 (Claude M1): the seeded `docs-mcp` page is a package's system seed, not an author's publish,
 * so its publication must never project the body onto the host's mirror disk. Before this, `publishWritten()` ran with
 * beam-ux's default `mirror = true`, and a host with a mirror disk configured got a package-written file in its tree
 * on every fresh seed.
 *
 * Mutation: drop the `false` from `publishWritten($page->refresh(), 'seeded', false)` in McpDocsSeeder::create() and
 * both assertions fail. The recorded flag becomes [true], and the page is mirrored onto the faked disk.
 */
class McpDocsSeederNeverMirrorsTest extends HoldsBlocksTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $ux = dirname((new \ReflectionClass(\Splicewire\Beam\Ux\BeamUxServiceProvider::class))->getFileName(), 2);
        (require $ux.'/database/migrations/shared/add_provenance_to_beam_ux_entries_table.php.stub')->up();
        \Illuminate\Support\Facades\Gate::define('create', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::define('update', fn ($user = null) => true);
        // The source path, not the blocks path: holds_blocks off makes ShippedMdx::asBlocks() return null, so the
        // seeder creates the page itself and publishes it through publishWritten().
        config(['beam.ux.mdx.holds_blocks' => false]);
        Storage::fake('mirror');
        config(['beam.ux.storage.mirror_disk' => 'mirror']);
        // Rebuild the mirror against the faked disk, and resolve the publication as the recorder below.
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Publish\EntryPublication::class);
        $this->app->singleton(\Splicewire\Beam\Ux\Publish\EntryPublication::class, MirrorFlagRecordingPublication::class);
        \Splicewire\Beam\Ux\Models\BeamUxEntry::create(['slug' => 'docs', 'title' => 'Docs', 'type' => 'page', 'format' => 'tsx', 'realm' => 'site',
            'parent_id' => \Splicewire\Beam\Ux\Models\BeamUxEntry::rootFor()->id, 'segment' => 'docs']);
    }

    public function test_the_seeded_mcp_docs_page_is_published_without_the_disk_mirror(): void
    {
        $this->assertTrue(app(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class)->enabled(), 'the mirror disk is not configured, so this test proves nothing');

        (new McpDocsSeeder)->run();

        \Splicewire\Beam\Ux\Models\BeamUxEntry::query()->where('slug', 'docs-mcp')->firstOrFail();
        $this->assertSame([false], app(\Splicewire\Beam\Ux\Publish\EntryPublication::class)->mirrorFlags, 'the seed published with the mirror on');
        $this->assertSame([], Storage::disk('mirror')->allFiles(), 'the seed wrote its page onto the host mirror disk');
    }
}

// Declared only where beam-ux is loadable, as HoldsBlocksTestCase is: this package takes no dependency on beam-ux, and
// an unguarded `extends` is resolved when the file loads, so it would be a fatal error that halts the whole suite
// before the base class could skip.
if (class_exists(\Splicewire\Beam\Ux\Publish\EntryPublication::class)) {
    /** Records the `mirror` flag of every publishWritten() call, then publishes exactly as beam-ux does. */
    class MirrorFlagRecordingPublication extends \Splicewire\Beam\Ux\Publish\EntryPublication
    {
        /** @var list<bool> */
        public array $mirrorFlags = [];

        public function publishWritten(\Splicewire\Beam\Ux\Models\BeamUxEntry $entry, ?string $label = null, bool $mirror = true): ?string
        {
            $this->mirrorFlags[] = $mirror;

            return parent::publishWritten($entry, $label, $mirror);
        }
    }
}
