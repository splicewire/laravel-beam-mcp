<?php

namespace Splicewire\Beam\Mcp\Data;

use Schemastud\DataSchemas\Attributes\Description;
use Spatie\LaravelData\Data;

/**
 * The declared input shape of the `list_record_types` MCP tool (ai-maturity-angle 09, Ruling 5). DerivesInputSchemaFromData
 * advertises these constructor parameters as its `inputSchema`, and `handle()` hydrates this class from the request.
 */
class ListRecordTypesInputData extends Data
{
    public function __construct(
        #[Description('Text to match against record type names and labels, ignoring case. Omit it to list every record type you can use.')]
        public ?string $query = null,
    ) {}
}
