<?php

namespace Splicewire\Beam\Mcp\Tests\General;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\McpServiceProvider;
use Rushing\McpRegistry\Attributes\ToolAbility;
use Splicewire\Beam\Authorization\ActorPort;
use Splicewire\Beam\Mcp\Attributes\McpTool;
use Splicewire\Beam\Mcp\McpToolManifest;
use Splicewire\Beam\Mcp\Surgeon\McpToolShapeAudit;
use Splicewire\Beam\Mcp\Tests\TestCase;
use Splicewire\Beam\Mcp\Tools\DescribeRecordTypeTool;
use Splicewire\Beam\Mcp\Tools\ListRecordTypesTool;
use Splicewire\Beam\Particle\Agent\AgentRecordCatalog;

/**
 * ai-maturity-angle 09: `list_record_types` and `describe_record_type` are core's {@see AgentRecordCatalog} over MCP,
 * and only a transport (the catalog's answers are tested in beam core). What this file pins is each tool's own contract:
 * declared shape, group `records`, ability `records.read`, that it serves exactly what the catalog answers for the
 * calling actor, that an absent type is a readable error, and that no tool text says "particle" (Ruling 13).
 *
 * Core's catalog is replaced with a recording fake, because this package's harness does not boot beam core.
 */
class RecordCatalogToolsTest extends TestCase
{
    private const TOOLS = [ListRecordTypesTool::class, DescribeRecordTypeTool::class];

    /** @var list<array<int, mixed>> */
    public static array $asked = [];

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), McpServiceProvider::class];
    }

    /**
     * @param  list<array<string, mixed>>  $list
     * @param  array<string, mixed>|null  $describe
     */
    private function catalog(array $list = [], ?array $describe = null): void
    {
        self::$asked = [];

        $this->app->instance(AgentRecordCatalog::class, new class($list, $describe) extends AgentRecordCatalog
        {
            /**
             * @param  list<array<string, mixed>>  $listAnswer
             * @param  array<string, mixed>|null  $describeAnswer
             */
            public function __construct(private array $listAnswer, private ?array $describeAnswer) {}

            public function list(?Authenticatable $actor, ?string $query = null): array
            {
                RecordCatalogToolsTest::$asked[] = ['list', $actor, $query];

                return $this->listAnswer;
            }

            public function describe(?Authenticatable $actor, string $type, ?string $action = null): ?array
            {
                RecordCatalogToolsTest::$asked[] = ['describe', $actor, $type, $action];

                return $this->describeAnswer;
            }
        });
    }

    private function actor(?Authenticatable $actor): void
    {
        $this->app->instance(ActorPort::class, new class($actor) implements ActorPort
        {
            public function __construct(private mixed $actor) {}

            public function actor(): mixed
            {
                return $this->actor;
            }
        });
    }

    public function test_both_are_fully_declared_in_group_records_behind_records_read(): void
    {
        $manifest = new McpToolManifest;
        $manifest->discover(self::TOOLS, []);

        $this->assertSame([], (new McpToolShapeAudit($manifest))->undeclared());

        foreach (self::TOOLS as $tool) {
            $reflection = new \ReflectionClass($tool);
            $this->assertSame(['records.read'], $reflection->getAttributes(ToolAbility::class)[0]->getArguments(), $tool);
            $this->assertSame(['records'], $reflection->getAttributes(McpTool::class)[0]->getArguments(), $tool);
        }

        $this->assertSame('list_record_types', app(ListRecordTypesTool::class)->name());
        $this->assertSame('describe_record_type', app(DescribeRecordTypeTool::class)->name());
    }

    public function test_no_tool_text_says_particle(): void
    {
        foreach (self::TOOLS as $tool) {
            $text = (string) json_encode([
                (new \ReflectionClass($tool))->getAttributes(Description::class)[0]->getArguments(),
                app($tool)->toArray(),
            ]);

            $this->assertStringNotContainsStringIgnoringCase('particle', $text, $tool);
        }
    }

    public function test_list_serves_exactly_the_catalogs_answer_for_the_calling_actor(): void
    {
        $types = [['type' => 'notes', 'label' => 'Notes', 'access' => 'read', 'actions' => [['name' => 'archive', 'summary' => 'Archive a note.', 'kind' => 'write']]]];
        $this->actor($actor = new User);
        $this->catalog($types);

        RecordToolServer::tool(ListRecordTypesTool::class, ['query' => 'note'])
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(['types' => $types]);

        $this->assertSame([['list', $actor, 'note']], self::$asked);
    }

    public function test_describe_serves_the_catalogs_answer_and_passes_the_action(): void
    {
        $answer = ['type' => 'notes', 'name' => 'archive', 'summary' => 'Archive a note.', 'description' => null, 'kind' => 'write', 'subject' => 'record', 'input' => ['type' => 'object'], 'errors' => []];
        $this->actor($actor = new User);
        $this->catalog(describe: $answer);

        RecordToolServer::tool(DescribeRecordTypeTool::class, ['type' => 'notes', 'action' => 'archive'])
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent($answer);

        $this->assertSame([['describe', $actor, 'notes', 'archive']], self::$asked);
    }

    public function test_an_absent_type_or_action_is_a_readable_error(): void
    {
        $this->actor(null);
        $this->catalog();

        RecordToolServer::tool(DescribeRecordTypeTool::class, ['type' => 'vaults'])
            ->assertHasErrors(['No record type [vaults] is available to you. Call `list_record_types` to see the ones that are.']);

        RecordToolServer::tool(DescribeRecordTypeTool::class, ['type' => 'notes', 'action' => 'purge'])
            ->assertHasErrors(['No action [purge] on record type [notes] is available to you.']);
    }
}

class RecordToolServer extends Server
{
    protected array $tools = [ListRecordTypesTool::class, DescribeRecordTypeTool::class];
}
