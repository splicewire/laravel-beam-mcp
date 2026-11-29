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
use Splicewire\Beam\Mcp\Data\DescribeRecordTypeInputData;
use Splicewire\Beam\Mcp\Shapes\DerivesInputSchemaFromData;
use Splicewire\Beam\Particle\Agent\AgentRecordCatalog;

/**
 * The generic record catalog's describe over MCP (ai-maturity-angle 09, Ruling 5). It is a TRANSPORT: the answer is
 * core's {@see AgentRecordCatalog}, built from declarations only.
 *
 *   - ability: `records.read` (Ruling 5);
 *   - input:   {@see DescribeRecordTypeInputData}, a type and an optional action;
 *   - output:  a type's `fields`, `filters`, `includes`, `writable` and `actions`; or, with an action, its `input`
 *              schema, `kind`, `subject` (record, actor or none) and `errors`.
 *
 * A type or action the caller cannot use reads exactly like one that does not exist, as a readable tool error
 * (Ruling 7), so the answer does not reveal what the caller is not offered.
 */
#[Description('Describe one record type from `list_record_types`: its fields, filters, includes, whether you can write it, and its actions. Pass `action` to describe one action instead: the input it takes, what it runs on (a record, you, or nothing), and the errors it can return. Returns no record data.')]
#[ToolAbility('records.read')]
#[McpTool('records')]
class DescribeRecordTypeTool extends Tool
{
    use DerivesInputSchemaFromData;

    /** The public MCP name: a snake_case verb phrase, like the catalog's others. */
    protected string $name = 'describe_record_type';

    public function handle(Request $request, AgentRecordCatalog $catalog, ActorPort $actors): ResponseFactory
    {
        $input = DescribeRecordTypeInputData::from($request->all());
        $answer = $catalog->describe(AuthenticatedActor::from($actors), $input->type, $input->action);

        if ($answer === null) {
            return Response::make(Response::error($input->action === null
                ? "No record type [{$input->type}] is available to you. Call `list_record_types` to see the ones that are."
                : "No action [{$input->action}] on record type [{$input->type}] is available to you. Call `describe_record_type` with only `type` to see its actions."));
        }

        return Response::structured($answer);
    }

    protected function inputData(): string
    {
        return DescribeRecordTypeInputData::class;
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->description('The record type described.')->required(),
        ];
    }
}
