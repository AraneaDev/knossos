<?php

declare(strict_types=1);

namespace Knossos\Configuration;

use InvalidArgumentException;
use JsonException;
use Knossos\Discovery\DiscoveryException;
use Knossos\Discovery\JsonConfig;
use Knossos\Filesystem\AtomicFile;

/**
 * Reads a project's settings one by one, and changes one of them in its
 * `knossos.json`.
 *
 * A change goes through the loader's own rules before anything is written, so
 * the file never holds a value the next scan refuses, and everything but the
 * changed value keeps the text it had ({@see JsonDocument}). What it answers
 * names the file by its hash; a change that comes back with that hash is
 * refused when the file is no longer the one the person saw.
 *
 * It never writes `knossos.jsonc`, whose comments it would lose track of, nor
 * a setting that names a program to run.
 */
final readonly class ConfigurationEditor
{
    /** What {@see self::change()} takes in place of a hash when the project has no file yet. */
    public const NO_FILE = 'none';

    private const NEW_FILE = "{\n    \"version\": 1\n}\n";

    /** @param string $root the project's folder, resolved */
    public function __construct(private string $root) {}

    /**
     * Every setting with what holds now, and the file they come from.
     *
     * @return array<string, mixed>
     * @throws DiscoveryException when the file breaks a rule
     */
    public function read(): array
    {
        [$path, $contents, $data] = $this->current();
        $fixed = $this->fixed($path);

        return [
            'status' => 'ok',
            'file' => $path === null ? 'knossos.json' : basename($path),
            'exists' => $path !== null,
            'hash' => self::hash($contents),
            'read_only' => $fixed === '' ? null : $fixed,
            'groups' => ConfigurationSettings::GROUPS,
            'settings' => array_map(static fn(ConfigurationSetting $setting): array => self::row($setting, self::at($data, $setting)), ConfigurationSettings::all()),
        ];
    }

    /**
     * Sets `$key` to `$value`, or with null takes it out, and says what that
     * changes; the file is only written with `$execute`.
     *
     * `$key` is a setting (`limits.max_files`), or an entry of a list:
     * `ignores.2` for the third, `ignores.+` for one more at the end. An entry
     * that is an object is given as JSON.
     *
     * @param ?string $expect the hash of the file the change was decided on, or {@see self::NO_FILE}
     * @return array<string, mixed>
     * @throws InvalidArgumentException when the change cannot be made
     * @throws DiscoveryException when the file, or what it would become, breaks a rule
     */
    public function change(string $key, ?string $value, bool $execute, ?string $expect = null): array
    {
        [$setting, $index] = self::address($key);
        if ($setting->readOnly !== '') {
            throw new InvalidArgumentException($setting->readOnly);
        }
        [$path, $contents, $data] = $this->current();
        $fixed = $this->fixed($path);
        if ($fixed !== '') {
            throw new InvalidArgumentException($fixed);
        }
        if ($expect !== null && $expect !== self::hash($contents)) {
            throw new InvalidArgumentException('knossos.json changed since you read it; look at it again first.');
        }
        $before = self::at($data, $setting);
        $entries = is_array($before) ? $before : [];
        $at = $index === null ? null : ($index === '+' ? count($entries) : (int) $index);
        if ($at !== null && ($value === null || $index !== '+') && !array_key_exists($at, $entries)) {
            throw new InvalidArgumentException(sprintf('%s has no entry %d.', $setting->key, $at));
        }
        $steps = $at === null ? $setting->path() : [...$setting->path(), $at];
        $new = $value === null ? null : self::typed($setting, $value);
        $document = new JsonDocument($contents ?? self::NEW_FILE);
        $document = $value === null ? $document->without($steps) : $document->with($steps, $new);
        $changed = $document->text !== ($contents ?? self::NEW_FILE);
        $after = $this->checked($document->text, $setting, $before, $at, $new, $value === null);
        if ($setting->key === 'boundaries') {
            self::assertNoRuleLosesItsBoundary($data, $after);
        }
        if ($execute && $changed) {
            $this->write($path, $contents, $document->text);
        }

        return [
            'status' => 'ok',
            'executed' => $execute && $changed,
            'changed' => $changed,
            'key' => $key,
            'file' => 'knossos.json',
            'creates' => $path === null,
            'hash' => self::hash($execute && $changed ? $document->text : $contents),
            'before' => self::shown($setting, $before, $at),
            'after' => self::shown($setting, self::at($after, $setting), $value === null && $at !== null ? null : $at, $value === null && $at !== null),
            'looser' => $changed && self::looser($setting, $before, self::at($after, $setting), array_values((array) ($data['policies'] ?? []))),
            'next_scan' => $setting->nextScan,
        ];
    }

    /**
     * The file's path, text and decoded contents; nulls and nothing without one.
     *
     * @return array{?string, ?string, array<string, mixed>}
     */
    private function current(): array
    {
        $path = ProjectConfigurationLoader::locate($this->root);
        if ($path === null) {
            return [null, null, []];
        }
        $contents = @file_get_contents($path);
        if (!is_string($contents)) {
            throw new DiscoveryException('PROJECT_CONFIG_UNREADABLE: unable to read project configuration.');
        }

        return [$path, $contents, JsonConfig::decode($contents, str_ends_with($path, '.jsonc'), objectFields: ['history'])];
    }

    /** Why the project's file is not changed here, or '' when it can be. */
    private function fixed(?string $path): string
    {
        $link = $path ?? $this->root . '/knossos.json';

        return match (true) {
            is_link($link) => 'knossos.json is a link to another file; change that file.',
            $path === null => is_writable($this->root) ? '' : 'The project folder cannot be written from here.',
            str_ends_with($path, '.jsonc') => 'knossos.jsonc can hold comments, so it is changed in the file itself.',
            !is_writable($path) || !is_writable($this->root) => 'knossos.json cannot be written from here.',
            default => '',
        };
    }

    /**
     * The setting `$key` names and, for a list, which entry.
     *
     * @return array{ConfigurationSetting, ?string}
     */
    private static function address(string $key): array
    {
        $setting = ConfigurationSettings::find($key);
        $index = null;
        if ($setting === null && preg_match('/^([a-z_]+)\.(\+|\d{1,3})$/D', $key, $parts) === 1) {
            [$setting, $index] = [ConfigurationSettings::find($parts[1]), $parts[2]];
        }
        if ($setting === null) {
            throw new InvalidArgumentException(sprintf('There is no setting %s; knossos config lists them.', $key));
        }
        if ($setting->readOnly === '' && $index === null && !$setting->isSingle()) {
            throw new InvalidArgumentException(sprintf('%1$s is a list: name an entry, %1$s.0 for the first, or %1$s.+ to add one.', $key));
        }

        return [$setting, $index];
    }

    /** `$value`, as a person typed it, in the setting's own type. */
    private static function typed(ConfigurationSetting $setting, string $value): mixed
    {
        if (preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('The value for %s is not valid UTF-8 text.', $setting->key));
        }
        $value = trim($value);
        if ($setting->type === ConfigurationSetting::INTEGER) {
            $digits = str_replace([',', '_', ' '], '', $value);
            if (preg_match('/^\d{1,12}$/D', $digits) !== 1) {
                throw new InvalidArgumentException(sprintf('%s takes a whole number.', $setting->key));
            }

            return (int) $digits;
        }
        if ($setting->type === ConfigurationSetting::BOOLEAN) {
            return match (strtolower($value)) {
                'true', 'yes', 'on' => true,
                'false', 'no', 'off' => false,
                default => throw new InvalidArgumentException(sprintf('%s takes true or false.', $setting->key)),
            };
        }
        if ($setting->type === ConfigurationSetting::STRINGS) {
            return $value === '' ? throw new InvalidArgumentException(sprintf('An entry of %s is not empty.', $setting->key)) : $value;
        }
        // A dead-code suppression without a reason is only a name.
        if ($setting->key === 'dead_code_suppressions' && $value !== '' && !str_starts_with($value, '{')) {
            return $value;
        }
        try {
            $entry = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $entry = null;
        }
        if (!is_array($entry) || $entry === [] || array_is_list($entry)) {
            throw new InvalidArgumentException(sprintf('An entry of %s is a JSON object.', $setting->key));
        }

        return $entry;
    }

    /**
     * What the changed text decodes to, once the loader accepts it and it
     * differs from the old in the one place asked for.
     *
     * @return array<string, mixed>
     */
    private function checked(string $text, ConfigurationSetting $setting, mixed $before, ?int $at, mixed $new, bool $removed): array
    {
        ProjectConfigurationLoader::fromContents($text);
        $after = JsonConfig::decode($text, objectFields: ['history']);
        $expected = $new;
        if ($at !== null) {
            $expected = is_array($before) ? $before : [];
            array_splice($expected, $at, 1, $removed ? [] : [$new]);
        }
        if (self::at($after, $setting) !== $expected) {
            throw new InvalidArgumentException('knossos.json is written in a way this cannot change safely; change it in the file itself.');
        }

        return $after;
    }

    /**
     * A boundary that goes, or takes another name, while a rule still names it would leave that rule checking nothing.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function assertNoRuleLosesItsBoundary(array $before, array $after): void
    {
        $gone = array_diff(array_column($before['boundaries'] ?? [], 'name'), array_column($after['boundaries'] ?? [], 'name'));
        foreach ($after['policies'] ?? [] as $policy) {
            $named = array_intersect($gone, [$policy['from_boundary'], ...($policy['deny_targets'] ?? []), ...($policy['allow_targets'] ?? [])]);
            if ($named !== []) {
                throw new InvalidArgumentException(sprintf('The rule "%s" still names %s; change that rule first.', ConfigurationEntries::text('policies', $policy), implode(', ', $named)));
            }
        }
    }

    /** Puts the changed text in place, unless the file changed since it was read. */
    private function write(?string $path, ?string $contents, string $text): void
    {
        $target = $path ?? $this->root . '/knossos.json';
        clearstatcache(true, $target);
        if ((is_file($target) ? @file_get_contents($target) : null) !== $contents) {
            throw new InvalidArgumentException('knossos.json changed since you read it; look at it again first.');
        }
        if (!AtomicFile::write($target, $text, preserveMode: true)) {
            throw new InvalidArgumentException('knossos.json could not be written.');
        }
    }

    /**
     * One setting as `read()` lists it.
     *
     * @return array<string, mixed>
     */
    private static function row(ConfigurationSetting $setting, mixed $value): array
    {
        $row = [
            'key' => $setting->key,
            'group' => $setting->group,
            'type' => $setting->type,
            'about' => $setting->about,
            'set' => $value !== null,
            'next_scan' => $setting->nextScan,
            'read_only' => $setting->readOnly === '' ? null : $setting->readOnly,
        ];
        if ($setting->isSingle()) {
            return $row + [
                'value' => $value ?? $setting->default,
                'default' => $setting->default,
                'unset' => $setting->unset,
                'minimum' => $setting->minimum,
                'maximum' => $setting->maximum,
                'unit' => $setting->unit,
            ];
        }
        $entries = [];
        foreach (is_array($value) ? $value : [] as $at => $entry) {
            $entries[] = $setting->type === ConfigurationSetting::MAP
                ? ['text' => $at . ' is ' . $entry, 'value' => [$at => $entry]]
                : ['text' => ConfigurationEntries::text($setting->key, $entry), 'value' => $entry];
        }

        return $row + ['entries' => $entries];
    }

    /** The value, or entry `$at`, as the change shows it; null for nothing there. */
    private static function shown(ConfigurationSetting $setting, mixed $value, ?int $at, bool $gone = false): ?string
    {
        if ($gone) {
            return null;
        }
        if ($at !== null) {
            return is_array($value) && array_key_exists($at, $value) ? ConfigurationEntries::text($setting->key, $value[$at]) : null;
        }
        $held = $value ?? $setting->default;

        return ($held === null ? $setting->unset : json_encode($held)) . ($value === null && $held !== null ? ' (default)' : '');
    }

    /**
     * Whether the change lets more through a check than before.
     *
     * @param list<mixed> $rules
     */
    private static function looser(ConfigurationSetting $setting, mixed $before, mixed $after, array $rules): bool
    {
        if (!$setting->isSingle()) {
            return ConfigurationEntries::looser($setting->key, is_array($before) ? array_values($before) : [], is_array($after) ? array_values($after) : [], $rules);
        }

        return $setting->higherIsLooser && ($after ?? $setting->default ?? PHP_INT_MAX) > ($before ?? $setting->default ?? PHP_INT_MAX);
    }

    /**
     * What the file holds for the setting; null when it leaves it out.
     *
     * @param array<string, mixed> $data
     */
    private static function at(array $data, ConfigurationSetting $setting): mixed
    {
        $value = $data;
        foreach ($setting->path() as $key) {
            $value = is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }

    /** The hash an answer names the file by. */
    private static function hash(?string $contents): string
    {
        return $contents === null ? self::NO_FILE : hash('sha256', $contents);
    }
}
