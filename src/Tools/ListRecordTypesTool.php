<?php

namespace Splicewire\Beam\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Rushing\McpRegistry\Attributes\ToolAbility;
use Splicewire\Beam\Authorization\ActorPort;
use Splicewire\Beam\Authorization\AuthenticatedActor;
use Splicewire\Beam\Mcp\Attributes\McpTool;
use Splicewire\Beam\Mcp\Data\ListRecordTypesInputData;
use Splicewire\Beam\Mcp\Shapes\DerivesInputSchemaFromData;
use Splicewire\Beam\Particle\Agent\AgentRecordCatalog;

/**
 * The generic record catalog's list over MCP (ai-maturity-angle 09, Ruling 5): the declared resources and operations
 * that opted in with `agent:`, filtered by the caller's abilities. It is a TRANSPORT: what is listed, and for whom, is
 * core's {@see AgentRecordCatalog}, which reads declarations only and never a row.
 *
 *   - ability: `records.read` (Ruling 5). The listing itself has no subject (F5); each action's own ability is asked
 *              again when it is run;
 *   - input:   {@see ListRecordTypesInputData}, an optional query;
 *   - output:  `{types: [{type, label, access, actions: [{name, summary, kind}]}]}`, at most 50.
 *
 * The tool text says "record" and "action", never the declaration's internal name (Ruling 13).
 */
#[Description('List the record types you can work with in this app: each type\'s name, label, whether you can read or write its records, and the actions you can run on it. Pass `query` to match names and labels. Returns no record data; use `describe_record_type` for a type\'s fields and an action\'s input.')]
#[ToolAbility('records.read')]
#[McpTool('records')]
class ListRecordTypesTool extends Tool
{
    use DerivesInputSchemaFromData;

    /** The public MCP name: a snake_case verb phrase, like the catalog's others. */
    protected string $name = 'list_record_types';

    public function handle(Request $request, AgentRecordCatalog $catalog, ActorPort $actors): ResponseFactory
    {
        $input = ListRecordTypesInputData::from($request->all());

        return Response::structured([
            'types' => $catalog->list(AuthenticatedActor::from($actors), $input->query),
        ]);
    }

    protected function inputData(): string
    {
        return ListRecordTypesInputData::class;
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'types' => $schema->array()
                ->items($schema->object())
                ->description('Up to 50 record types: `type`, `label`, `access` (read, write or none) and `actions` ({name, summary, kind}).')
                ->required(),
        ];
    }
}
