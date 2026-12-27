<?php

declare(strict_types=1);

namespace Knossos\Configuration;

/**
 * One setting of `knossos.json` as {@see ConfigurationSettings} lists it: what
 * it is called, what it does, what it falls back to and when a change counts.
 */
final readonly class ConfigurationSetting
{
    /** A whole number, within bounds. */
    public const INTEGER = 'integer';

    /** True or false. */
    public const BOOLEAN = 'boolean';

    /** A list of strings. */
    public const STRINGS = 'strings';

    /** A list of objects. */
    public const OBJECTS = 'objects';

    /** URL prefixes and the folders they map to. */
    public const MAP = 'map';

    /**
     * @param string $key where it stands in the file, `limits.max_files` or `ignores`
     * @param string $about what it does, in one sentence
     * @param int|bool|null $default what holds while the file leaves it out; null when that is no fixed value, which `$unset` then says
     * @param string $unset what holds without it, in words, when there is no fixed default
     * @param bool $nextScan whether a change only counts from the next scan
     * @param bool $higherIsLooser whether raising it lets more through a check
     * @param string $readOnly why it is only changed in the file itself, or '' when it can be set
     */
    public function __construct(
        public string $key,
        public string $group,
        public string $type,
        public string $about,
        public int|bool|null $default = null,
        public string $unset = '',
        public ?int $minimum = null,
        public ?int $maximum = null,
        public string $unit = '',
        public bool $nextScan = false,
        public bool $higherIsLooser = false,
        public string $readOnly = '',
    ) {}

    /** Whether the setting holds one value rather than entries. */
    public function isSingle(): bool
    {
        return $this->type === self::INTEGER || $this->type === self::BOOLEAN;
    }

    /**
     * The keys that lead to it in the file.
     *
     * @return non-empty-list<string>
     */
    public function path(): array
    {
        return explode('.', $this->key);
    }
}
