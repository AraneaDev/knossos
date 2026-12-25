<?php

declare(strict_types=1);

namespace Knossos\Query\GodClasses;

use Knossos\Configuration\GodClassLimits;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Discovery\DiscoveryException;
use Knossos\Roots\RootNotFoundException;

/**
 * A project's god class limits and the classes it accepts as they are.
 *
 * Read from `knossos.json` when asked rather than frozen at scan time, so an
 * edit takes effect on the next read without a rescan, for the health answer
 * and both sides of the quality gate alike.
 */
final readonly class GodClassSettings
{
    /**
     * @param list<array{component: string, reason: string}> $suppressions
     * @param ?string $invalid why the configuration could not be read, when it could not
     */
    public function __construct(public GodClassLimits $limits = new GodClassLimits(), private array $suppressions = [], public ?string $invalid = null) {}

    /** The project's settings; the defaults where its root is gone, and with the reason in `invalid` when its configuration is invalid. */
    public static function fromProjectRoot(string $root): self
    {
        try {
            $configuration = ProjectConfigurationLoader::load($root, [$root]);

            return new self($configuration->godClassLimits, $configuration->godClassSuppressions);
        } catch (RootNotFoundException) {
            return new self();
        } catch (DiscoveryException $error) {
            return new self(invalid: $error->getMessage());
        }
    }

    /** Whether the project accepts this class: by its exact name, or a prefix with a trailing `*`. */
    public function suppresses(string $component): bool
    {
        foreach ($this->suppressions as ['component' => $name]) {
            if ($name === $component || (str_ends_with($name, '*') && str_starts_with($component, substr($name, 0, -1)))) {
                return true;
            }
        }

        return false;
    }
}
