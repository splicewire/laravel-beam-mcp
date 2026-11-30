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
use Splicewire\Beam\Mcp\Data\ReadRecordsInputData;
use Splicewire\Beam\Mcp\Records\AgentRecordReader;
use Splicewire\Beam\Mcp\Records\RecordReadRefused;
use Splicewire\Beam\Mcp\Shapes\DerivesInputSchemaFromData;

/**
 * The generic record read over MCP (ai-maturity-angle 10, ticket 01 Rulings 5, 7 and 8). It is a TRANSPORT: the
 * read is {@see AgentRecordReader}, beam core's own read path for the calling actor.
 *
 *   - ability: `records.read` (Ruling 5);
 *   - input:   {@see ReadRecordsInputData}, a type and either an id or filters and a page;
 *   - output:  `{type, record}` for an id, else `{type, records, page, next}`, at most 25 records a page.
 *
 * Only rows the caller may see are returned. A refusal is a readable tool error (Ruling 7), and a type the caller is
 * not offered reads exactly like one that does not exist.
 */
#[Description('Read records of one type from `list_record_types`. Pass `id` to read one record; otherwise you get a page of at most 25 records, filtered with the filter names `describe_record_type` lists, and `next` is the following page when there is one. Only records you may see are returned.')]
#[ToolAbility('records.read')]
#[McpTool('records')]
class ReadRecordsTool extends Tool
{
    use DerivesInputSchemaFromData;

    /** The public MCP name: a snake_case verb phrase, like the catalog's others. */
    protected string $name = 'read_records';

    public function handle(Request $request, AgentRecordReader $reader, ActorPort $actors): ResponseFactory
    {
        $input = ReadRecordsInputData::from($request->all());

        try {
            $answer = $reader->read(
                AuthenticatedActor::from($actors),
                $input->type,
                $input->id,
                $input->filters ?? [],
                array_values(array_map('strval', $input->include ?? [])),
                $input->page ?? 1,
            );
        } catch (RecordReadRefused $refused) {
            return Response::make(Response::error($refused->getMessage()));
        }

        return Response::structured($answer);
    }

    protected function inputData(): string
    {
        return ReadRecordsInputData::class;
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->description('The record type read.')->required(),
        ];
    }
}
