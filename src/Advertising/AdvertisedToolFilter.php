<?php

namespace Splicewire\Beam\Mcp\Advertising;

/**
 * Which registered tools a host ADVERTISES: the narrowing between {@see \Splicewire\Beam\Mcp\McpToolManifest::all()}
 * (everything registered) and the advertised catalog (`beam/mcp/manifest.json`, and any host describe view that reads
 * the same filter).
 *
 * It narrows what is advertised, never what is registered or callable. The default,
 * {@see PassThroughAdvertisedToolFilter}, keeps every tool, so a host that binds nothing advertises its whole registry
 * as before. A host binds its own to keep a registered tool off its public catalog, for example a tool whose external
 * advertising is held (ai-maturity-angle 10, root 460b4ac0).
 */
interface AdvertisedToolFilter
{
    /**
     * @param  list<class-string>  $toolClasses  the registered tools, in registry order
     * @return list<class-string> the advertised subset, in the same order
     */
    public function filter(array $toolClasses): array;
}
