<?php

namespace Splicewire\Beam\Mcp\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;
use Splicewire\Beam\Mcp\Docs\McpEndpoints;
use Splicewire\Beam\Mdx\Frontmatter\FrontmatterParser;

/**
 * beam-mcp's docs contribution: **one seed row** (ADR-0210 §1). There is no registry to register into
 * and no page to ship — the row points `<ManifestTable>` at this package's own JSON endpoint, and the
 * component itself is generic and lives in `@splicewire/beam-ux/site`. beam-mcp ships zero frontend.
 *
 * **It takes no dependency on beam-ux, deliberately** (ADR-0210 §6 / Consequences). An MCP server with
 * no UX package is a legitimate install, so every reference to beam-ux here is a *string* resolved at
 * run time behind `class_exists`, not an import — the same reason `BeamSeedManifest` takes a
 * class-string: nothing loads until the seeder actually runs. On a headless host this is a reported
 * skip, never a missing-class fatal. The JSON endpoint still mounts; a headless MCP host serving its own
 * manifest is harmless and arguably useful.
 *
 * The trade that buys is duplication: this cannot use beam-ux's `SeedsEntries` trait or its
 * `StubContent` reader, so it carries its own twenty lines of both. That is the honest price of the
 * no-dependency rule, and it is cheaper than the alternative — beam-mcp requiring the whole authoring
 * engine to seed a page about itself.
 */
class McpDocsSeeder extends Seeder
{
    /** Resolved by string, never imported: beam-ux may not be installed. */
    private const ENTRY = 'Splicewire\Beam\Ux\Models\BeamUxEntry';

    private const DRIVERS = 'Splicewire\Beam\Ux\Storage\StorageDriverResolver';

    private const COMPILE = 'Splicewire\Beam\Ux\Compile\CompileEntryBody';

    private const REASSERTER = 'Splicewire\Beam\Ux\Provenance\Reasserter';

    private const PROVENANCE = 'Splicewire\Beam\Ux\Provenance\Provenance';

    /** beam-ux's publication seam (ADR-0225), resolved by class-string like the rest: absent on a pre-L3 beam-ux. */
    private const PUBLICATION = 'Splicewire\Beam\Ux\Publish\EntryPublication';

    private const COMPILATION_FAILED = 'Splicewire\Beam\Ux\Compile\CompilationFailed';

    private const SHIPPED_MDX = 'Splicewire\Beam\Ux\Seed\ShippedMdx';

    /** The origin this page is stamped with, and re-asserted under (docs-walkthrough DOCS-06b, ADR-0215 §2). */
    public const ORIGIN = 'package:splicewire/laravel-beam-mcp';

    public function run(): void
    {
        if (! config('beam.mcp.docs.seed', true)) {
            return;
        }

        if (! class_exists(self::ENTRY) || ! Schema::hasTable('beam_ux_entries')) {
            $this->report('beam-mcp: beam-ux is not installed — skipping the MCP docs page.');

            return;
        }

        $entry = self::ENTRY;

        // The docs root beam-ux seeded. Absent ⇒ nothing to contribute TO: a host that gated the docs
        // subtree off has said it does not want one, and materializing a stray top-level MCP page would
        // be a package overriding that.
        $parent = $entry::query()->where('slug', 'docs')->first();

        if ($parent === null) {
            $this->report('beam-mcp: no docs root — skipping the MCP docs page.');

            return;
        }

        $stub = $this->stub();

        if ($stub === null) {
            return;
        }

        // EP-42 S1 (ADR-0233 d9, "a package runs it over the pages it ships"): on a host whose MDX pages hold blocks, this
        // page is seeded converted, the way beam-ux seeds its own (its ShippedMdx; null wherever it can't convert, and on
        // a beam-ux that predates it). Reasserter::seedBody() creates it born published, or re-asserts it while pristine
        // and keeps an edited one, as the source path below does.
        $blocks = class_exists(self::SHIPPED_MDX) && class_exists(self::REASSERTER) ? (self::SHIPPED_MDX)::asBlocks($stub['body']) : null;
        if ($blocks !== null) {
            app(self::REASSERTER)->seedBody(
                ['namespace' => null, 'slug' => 'docs-mcp'],
                array_merge(['type' => 'page', 'format' => 'mdx', 'parent_id' => $parent->getKey()], $stub['columns']),
                $blocks,
                self::ORIGIN,
            );

            return;
        }

        $existing = $entry::query()->where('slug', 'docs-mcp')->first();
        if ($existing !== null) {
            // DOCS-06b: no longer create-only. beam-ux's Reasserter rewrites a PRISTINE row of this origin from the current
            // stub, keeps an edited one (docs.diverged reports it), never touches cms, and never moves it. Without beam-ux's
            // provenance (an older beam-ux), the row stays as it is.
            if (class_exists(self::REASSERTER)) {
                app(self::REASSERTER)->reassert($existing, $stub['columns']['title'] ?? null, $stub['body'], self::ORIGIN);
            }

            // RETRY REPAIRS, in step with beam-ux's SeedsEntries::seedPage(): a docs-mcp row left without a Publication
            // Pin is pinned here; baseline() pins only a body with NO history, so an unpublished draft is never published.
            if (class_exists(self::PUBLICATION)) {
                app(self::PUBLICATION)->baseline($existing->refresh());
            }

            return;
        }

        // BORN PUBLISHED (ADR-0225 decision 2), in step with beam-ux's SeedsEntries::seedPage(): refuse, with the
        // remedy and before any row is written, on a host without the version store. Seeders run after `migrate`, so
        // the baseline migration never pins this page (launch row qitem-20261016214321-d6aa335c).
        if (class_exists(self::PUBLICATION)) {
            app(self::PUBLICATION)->requireVersionStore();
        }

        $this->create($entry, $parent, $stub);
    }

    /**
     * Create the page row, write its body through beam-ux's storage driver, and compile it so a fresh
     * host serves the page on first boot rather than 404ing until someone runs the backfill.
     *
     * @param  class-string  $entry
     * @param  array{columns: array<string, mixed>, body: string}  $stub
     */
    private function create(string $entry, object $parent, array $stub): void
    {
        // Transactional, and BORN PUBLISHED — the two properties beam-ux's `SeedsEntries` carries, kept
        // in step here by hand. This is the duplication the class docblock priced in: the no-beam-ux-
        // dependency rule means this seeder cannot use the trait, so a fix to seeding semantics has to
        // be made twice. Both were found on `splicewire/www` (beam-docs-satellite ticket 07):
        //
        //  - Without the transaction, a throw between the row and its body leaves a BODYLESS row, and
        //    the create-never-update check above then makes it permanent — the retry is a silent no-op.
        //  - Without the marking, `WorkflowMarkingPublishGate` 404s the page on every host that binds a
        //    `page` workflow, so a contributed page that resolves and compiles correctly is still
        //    invisible. `$stub['columns']` merges over this, so frontmatter can still say otherwise.
        // The create, the body write AND the publication share one transaction.
        \Illuminate\Support\Facades\DB::transaction(function () use ($entry, $parent, $stub) {
            // The marking comes from beam-ux's own guarded helper (it is a no-op where the optional
            // `workflow_marking` column is absent), resolved off the class-string like everything else
            // here so this file still imports nothing from beam-ux.
            $page = $entry::create(array_merge([
                'slug' => 'docs-mcp',
                'type' => 'page',
                'format' => 'mdx',
                'parent_id' => $parent->getKey(),
            ], $entry::publishedMarkingAttributes(), $stub['columns']));

            $drivers = app(self::DRIVERS);
            $written = $drivers->resolve($page)->write('', $page->codec()->encode($stub['body']), $page->namespace);

            if ($written->key !== '') {
                $page->particle_id = $written->key;
                // Stamped at birth (DOCS-06b) so a later stub re-asserts it; [] before the provenance migration.
                if (class_exists(self::PROVENANCE)) {
                    $page->forceFill((self::PROVENANCE)::stamp(self::ORIGIN, $page->title, $stub['body'], $page->codec()));
                }
                $page->save();
            }

            // Pin and compile at the pinned address, INSIDE the transaction: a failure to pin propagates and rolls the
            // row back, so a failed seed leaves nothing behind (beam-ux returns a compile failure instead of throwing).
            //
            // The third argument is `mirror: false` (beam-docs-satellite#72): a package's system seed is not an author's
            // publish, so it never projects this page onto the host's mirror disk. It is passed positionally, not by
            // name, because this file must also run against a beam-ux whose publishWritten() predates the parameter
            // (laravel-beam-ux c1a1d67). There a named argument is a fatal "unknown named parameter", while an extra
            // positional argument is ignored, so that beam-ux keeps its old behaviour.
            if (class_exists(self::PUBLICATION)) {
                app(self::PUBLICATION)->publishWritten($page->refresh(), 'seeded', false);
            }

            // Without the seam (a pre-L3 beam-ux), or for a body its storage driver doesn't keep as a particle, compile
            // as it always did, tolerating ONLY a compile failure: a seed runs on hosts with no Node (CI, a container
            // build stage), and beam-ux's artifact doctor check reports it.
            if ($page->refresh()->getAttribute('published_version') === null) {
                try {
                    app(self::COMPILE)->forEntry($page, $stub['body'], force: true);
                } catch (\Throwable $e) {
                    if (! is_a($e, self::COMPILATION_FAILED)) {
                        throw $e;
                    }
                }
            }

            return $page;
        });
    }

    /**
     * The templates this page has been seeded from, unfilled, for beam-ux's provenance backfill (DOCS-06b): the host's
     * published copy if it has one, this package's own stub, and the prior stub measured on live rows
     * (`stubs/docs/history/`, laravel-beam-mcp@e7a3da9 with its `{{ endpoint_url }}`).
     *
     * @return list<array{template: string, label: string}>
     */
    public static function provenanceTemplates(): array
    {
        $own = dirname(__DIR__, 3).'/stubs/docs';
        $out = [];
        foreach (array_unique([resource_path('beam-mcp/docs/mcp.mdx'), $own.'/mcp.mdx', ...(glob($own.'/history/mcp@*.mdx') ?: [])]) as $path) {
            if (is_file($path)) {
                $out[] = ['template' => (string) file_get_contents($path), 'label' => 'beam-mcp '.basename($path, '.mdx')];
            }
        }

        return $out;
    }

    /**
     * The page stub — the host's published copy if it has one, else this package's own. The endpoint URL
     * is interpolated because a seed body cannot call `route()`, and hardcoding it in the MDX would be a
     * second place the mount path is written down.
     *
     * @return array{columns: array<string, mixed>, body: string}|null
     */
    private function stub(): ?array
    {
        $published = resource_path('beam-mcp/docs/mcp.mdx');
        $path = is_file($published) ? $published : __DIR__.'/../../../stubs/docs/mcp.mdx';

        if (! is_file($path)) {
            return null;
        }

        $raw = strtr((string) file_get_contents($path), [
            '{{ manifest_url }}' => $this->manifestUrl(),
            '{{manifest_url}}' => $this->manifestUrl(),
            // docs-walkthrough DOC-11(d), DOCS-08: the endpoint comes from the route table, never a guess. A host stub
            // still writing `{{ endpoint_url }}` gets the first mounted server, or the plain "none mounted" sentence.
            '{{ mcp_servers }}' => app(McpEndpoints::class)->markdown(),
            '{{mcp_servers}}' => app(McpEndpoints::class)->markdown(),
            '{{ endpoint_url }}' => app(McpEndpoints::class)->primary() ?? 'no MCP server is mounted on this deployment',
            '{{endpoint_url}}' => app(McpEndpoints::class)->primary() ?? 'no MCP server is mounted on this deployment',
        ]);

        return ['columns' => $this->columns($raw), 'body' => $raw];
    }

    /**
     * The flat `key: value` frontmatter, as entry columns. Only set keys are returned, so an unresolved
     * field falls to the model default rather than being written as null.
     *
     * Reads through the shared {@see FrontmatterParser} (frontmatter-declaration-seam ticket 04) — the
     * fifth and last copy of the grammar, retired.
     *
     * ⚠️ Takes the CANONICAL fields, like beam-ux's two column-projecting readers and unlike `Mdx` and
     * `MdxBody`, because these three keys ARE entry columns and columns are snake by definition.
     *
     * That matters here even though this package writes its own stub, because {@see pageStub()} is
     * **published-copy-first**: a host may `vendor:publish` this file into `resources/beam-mcp/` and
     * edit it. A host writing `navOrder:` previously parsed cleanly and had the value dropped — the
     * same silent no-op this charter exists to remove, on a file a host is explicitly invited to own.
     *
     * @return array<string, mixed>
     */
    private function columns(string $raw): array
    {
        $fields = app(FrontmatterParser::class)->parse($raw)->fields;

        $out = [];

        foreach (['title', 'segment'] as $key) {
            if (($fields[$key] ?? '') !== '') {
                $out[$key] = $fields[$key];
            }
        }

        if (isset($fields['nav_order']) && is_numeric($fields['nav_order'])) {
            $out['nav_order'] = (int) $fields['nav_order'];
        }

        return $out;
    }

    private function manifestUrl(): string
    {
        return app('router')->has('beam.mcp.manifest')
            ? route('beam.mcp.manifest', absolute: false)
            : '/'.ltrim((string) config('beam.mcp.manifest_uri', 'beam/mcp/manifest.json'), '/');
    }

    private function report(string $message): void
    {
        $this->command?->getOutput()->writeln("  <comment>{$message}</comment>");
    }
}
