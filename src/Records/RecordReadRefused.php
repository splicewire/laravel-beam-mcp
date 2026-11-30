<?php

namespace Splicewire\Beam\Mcp\Records;

use RuntimeException;

/**
 * A `read_records` call the reader refuses. Its message is written for the model, which receives it as a readable tool
 * error (ticket 01 Ruling 7), so it names what to do next and never reveals what the caller is not offered.
 */
class RecordReadRefused extends RuntimeException
{
    public static function noMember(): self
    {
        return new self('Reading records needs a signed-in member, and this call has none.');
    }

    public static function notOffered(string $type): self
    {
        return new self("No record type [{$type}] is available to you. Call `list_record_types` to see the ones that are.");
    }

    public static function notReadable(string $type): self
    {
        return new self("You may not read [{$type}] records.");
    }

    public static function notFound(string $type, string $id): self
    {
        return new self("No [{$type}] record [{$id}] is available to you.");
    }

    public static function unservable(string $type, string $why): self
    {
        return new self("Records of type [{$type}] cannot be read with this tool: {$why}");
    }

    /** @param  list<string>  $unknown  @param  list<string>  $declared */
    public static function unknownIncludes(string $type, array $unknown, array $declared): self
    {
        return new self('Unknown include ['.implode(', ', $unknown)."] for record type [{$type}]. Its includes are: "
            .($declared === [] ? 'none' : implode(', ', $declared)).'.');
    }

    /** @param  array<string, mixed>  $requirements */
    public static function requirements(string $type, array $requirements): self
    {
        return new self("Reading [{$type}] records first needs agreements this member has not accepted: "
            .json_encode($requirements, JSON_UNESCAPED_SLASHES));
    }

    public static function invalid(string $type, string $message): self
    {
        return new self("The read of [{$type}] was refused: {$message}");
    }
}
