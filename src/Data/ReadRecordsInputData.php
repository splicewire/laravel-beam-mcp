<?php

namespace Splicewire\Beam\Mcp\Data;

use Schemastud\DataSchemas\Attributes\Description;
use Spatie\LaravelData\Data;

/**
 * The declared input shape of the `read_records` MCP tool (ai-maturity-angle 10, ticket 01 Ruling 5). DerivesInputSchemaFromData
 * advertises these constructor parameters as its `inputSchema`, and `handle()` hydrates this class from the request.
 */
class ReadRecordsInputData extends Data
{
    /**
     * @param  array<string, mixed>|null  $filters
     * @param  list<string>|null  $include
     */
    public function __construct(
        #[Description('The record type to read, as `list_record_types` names it.')]
        public string $type,
        #[Description('One record\'s id. Without it, a page of records is returned.')]
        public ?string $id = null,
        #[Description('Filters for a page of records, using the filter names `describe_record_type` lists for this type.')]
        public ?array $filters = null,
        #[Description('Includes to check against the ones `describe_record_type` lists for this type. Every read already carries all of them.')]
        public ?array $include = null,
        #[Description('The page to read, from 1. A page holds at most 25 records, and `next` names the following page when there is one.')]
        public ?int $page = null,
    ) {}
}
