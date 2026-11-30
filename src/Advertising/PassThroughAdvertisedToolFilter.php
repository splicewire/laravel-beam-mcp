<?php

namespace Splicewire\Beam\Mcp\Advertising;

/** The default {@see AdvertisedToolFilter}: every registered tool is advertised. */
final class PassThroughAdvertisedToolFilter implements AdvertisedToolFilter
{
    public function filter(array $toolClasses): array
    {
        return array_values($toolClasses);
    }
}
