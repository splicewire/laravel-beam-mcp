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
use Splicewire\Beam\Mcp\Records\AgentRecordReader;
use Splicewire\Beam\Mcp\Records\RecordReadRefused;
use Splicewire\Beam\Mcp\Surgeon\McpToolShapeAudit;
use Splicewire\Beam\Mcp\Tests\TestCase;
use Splicewire\Beam\Mcp\Tools\ReadRecordsTool;

/**
 * ai-maturity-angle 10: `read_records` is {@see AgentRecordReader} over MCP, and only a transport. The reader composes
 * beam core's read path, which this package's harness does not boot, so it is proved in the host against the HTTP
 * record read. What this file pins is the tool's own contract: declared shape, group `records`, ability
 * `records.read`, that it passes the calling actor and the input to the reader unchanged and serves its answer, that a
 * refusal is a readable error, and that no tool text says "particle" (Ruling 13).
 */
class ReadRecordsToolTest extends TestCase
{
    /** @var list<array<int, mixed>> */
    public static array $asked = [];

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), McpServiceProvider::class];
    }

    /** @param  array<string, mixed>|null  $answer  null refuses */
    private function reader(?array $answer, string $refusal = 'No record type [vaults] is available to you.'): void
    {
        self::$asked = [];

        $this->app->instance(AgentRecordReader::class, new class($answer, $refusal) extends AgentRecordReader
        {
            /** @param  array<string, mixed>|null  $answer */
            public function __construct(private ?array $answer, private string $refusal) {}

            public function read(?Authenticatable $actor, string $type, ?string $id = null, array $filters = [], array $include = [], int $page = 1): array
            {
                ReadRecordsToolTest::$asked[] = [$actor, $type, $id, $filters, $include, $page];

                return $this->answer ?? throw new RecordReadRefused($this->refusal);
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

    public function test_it_is_fully_declared_in_group_records_behind_records_read(): void
    {
        $manifest = new McpToolManifest;
        $manifest->discover([ReadRecordsTool::class], []);

        $this->assertSame([], (new McpToolShapeAudit($manifest))->undeclared());

        $reflection = new \ReflectionClass(ReadRecordsTool::class);
        $this->assertSame(['records.read'], $reflection->getAttributes(ToolAbility::class)[0]->getArguments());
        $this->assertSame(['records'], $reflection->getAttributes(McpTool::class)[0]->getArguments());
        $this->assertSame('read_records', app(ReadRecordsTool::class)->name());

        $properties = app(ReadRecordsTool::class)->toArray()['inputSchema']['properties'] ?? [];
        $this->assertSame(['type', 'id', 'filters', 'include', 'page'], array_keys($properties));
    }

    public function test_no_tool_text_says_particle(): void
    {
        $text = (string) json_encode([
            (new \ReflectionClass(ReadRecordsTool::class))->getAttributes(Description::class)[0]->getArguments(),
            app(ReadRecordsTool::class)->toArray(),
        ]);

        $this->assertStringNotContainsStringIgnoringCase('particle', $text);
    }

    public function test_a_page_passes_the_actor_and_input_and_serves_the_readers_answer(): void
    {
        $answer = ['type' => 'notes', 'records' => [['id' => 7, 'title' => 'Seven']], 'page' => 2, 'next' => 3];
        $this->actor($actor = new User);
        $this->reader($answer);

        RecordsReadServer::tool(ReadRecordsTool::class, ['type' => 'notes', 'filters' => ['status' => 'open'], 'include' => ['author'], 'page' => 2])
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent($answer);

        $this->assertSame([[$actor, 'notes', null, ['status' => 'open'], ['author'], 2]], self::$asked);
    }

    public function test_one_record_passes_the_id_and_defaults_the_rest(): void
    {
        $answer = ['type' => 'notes', 'record' => ['id' => 7, 'title' => 'Seven']];
        $this->actor($actor = new User);
        $this->reader($answer);

        RecordsReadServer::tool(ReadRecordsTool::class, ['type' => 'notes', 'id' => '7'])
            ->assertOk()
            ->assertStructuredContent($answer);

        $this->assertSame([[$actor, 'notes', '7', [], [], 1]], self::$asked);
    }

    public function test_a_refusal_is_a_readable_error(): void
    {
        $this->actor(new User);
        $this->reader(null);

        RecordsReadServer::tool(ReadRecordsTool::class, ['type' => 'vaults'])
            ->assertHasErrors(['No record type [vaults] is available to you.']);
    }

    public function test_the_reader_refuses_a_call_with_no_member_before_reading_anything(): void
    {
        $reader = (new \ReflectionClass(AgentRecordReader::class))->newInstanceWithoutConstructor();

        $this->expectException(RecordReadRefused::class);
        $this->expectExceptionMessage('Reading records needs a signed-in member, and this call has none.');

        $reader->read(null, 'notes');
    }
}

class RecordsReadServer extends Server
{
    protected array $tools = [ReadRecordsTool::class];
}
