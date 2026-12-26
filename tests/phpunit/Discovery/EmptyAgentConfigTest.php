<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Discovery;

use Knossos\Discovery\DiscoveryConfig;
use Knossos\Discovery\ProjectDiscoverer;
use Knossos\Tests\Phpunit\KnossosTestCase;

final class EmptyAgentConfigTest extends KnossosTestCase
{
    /** A tool may drop an empty one for a moment; it names no script, so its coming and going must not stop a scan. */
    public function testAnEmptyAgentConfigurationIsNoInputOfTheScan(): void
    {
        $root = self::scratchPath('knossos-empty-config');
        mkdir($root);
        file_put_contents($root . '/package.json', '');
        file_put_contents($root . '/.mcp.json', '');
        $hashed = (new ProjectDiscoverer(new DiscoveryConfig([$root])))->discover($root)->hashedPaths();
        $this->assertArrayNotHasKey('.mcp.json', $hashed);
        // Any other manifest counts when empty too.
        $this->assertArrayHasKey('package.json', $hashed);

        file_put_contents($root . '/.mcp.json', '{}');
        $hashed = (new ProjectDiscoverer(new DiscoveryConfig([$root])))->discover($root)->hashedPaths();
        $this->assertArrayHasKey('.mcp.json', $hashed);
    }
}
