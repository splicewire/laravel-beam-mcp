<?php

namespace Splicewire\Beam\Mcp\Data;

use Schemastud\DataSchemas\Attributes\Description;
use Spatie\LaravelData\Data;

/**
 * The declared input shape of the `describe_record_type` MCP tool (ai-maturity-angle 09, Ruling 5). DerivesInputSchemaFromData
 * advertises these constructor parameters as its `inputSchema`, and `handle()` hydrates this class from the request.
 */
class DescribeRecordTypeInputData extends Data
{
    public function __construct(
        #[Description('The record type to describe, as `list_record_types` names it.')]
        public string $type,
        #[Description('An action on that record type to describe instead: its input schema, kind, subject and errors.')]
        public ?string $action = null,
    ) {}
}
