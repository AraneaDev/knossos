<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Configuration;

use InvalidArgumentException;
use Knossos\Configuration\ConfigurationEditor;
use Knossos\Configuration\ConfigurationEntries;
use Knossos\Configuration\ConfigurationSettings;
use Knossos\Discovery\DiscoveryException;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\Scratch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** One setting of a project's knossos.json, listed, previewed, written, and refused. */
#[Group('configuration')]
final class ConfigurationEditorTest extends KnossosTestCase
{
    private const FILE = <<<'JSON'
        {
          "version": 1,
          "ignores": ["build"],
          "boundaries": [
            { "name": "core", "path_prefix": "src" },
            { "name": "shell", "namespace_prefix": "App\\Shell" }
          ],
          "policies": [
            { "id": "one", "from_boundary": "core", "deny_targets": ["shell"] }
          ],
          "god_class_limits": { "lines": 600 }
        }

        JSON;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = self::scratchPath('knossos-config');
        mkdir($this->root, 0o755, true);
        file_put_contents($this->root . '/knossos.json', self::FILE);
    }

    protected function tearDown(): void
    {
        Scratch::remove($this->root);
        parent::tearDown();
    }

    private function editor(): ConfigurationEditor
    {
        return new ConfigurationEditor($this->root);
    }

    private function contents(): string
    {
        return (string) file_get_contents($this->root . '/knossos.json');
    }

    /** @return array<string, array<string, mixed>> */
    private function settings(): array
    {
        return array_column($this->editor()->read()['settings'], null, 'key');
    }

    public function testReadSaysWhatHoldsAndWhere(): void
    {
        $answer = $this->editor()->read();
        $settings = $this->settings();

        self::assertSame(['ok', true, null, hash('sha256', self::FILE)], [$answer['status'], $answer['exists'], $answer['read_only'], $answer['hash']]);
        self::assertSame([600, true, 500], [$settings['god_class_limits.lines']['value'], $settings['god_class_limits.lines']['set'], $settings['god_class_limits.lines']['default']]);
        self::assertSame([20, false], [$settings['god_class_limits.methods']['value'], $settings['god_class_limits.methods']['set']]);
        self::assertSame(['core is src', 'shell is App\\Shell'], array_column($settings['boundaries']['entries'], 'text'));
        self::assertSame(['core may not use shell'], array_column($settings['policies']['entries'], 'text'));
    }

    public function testAPreviewWritesNothingAndTheSameChangeWithItsHashDoes(): void
    {
        $preview = $this->editor()->change('god_class_limits.lines', '700', false);
        self::assertSame(self::FILE, $this->contents());
        self::assertSame(['600', '700', true, false, false], [$preview['before'], $preview['after'], $preview['looser'], $preview['executed'], $preview['next_scan']]);

        $done = $this->editor()->change('god_class_limits.lines', '700', true, $preview['hash']);
        self::assertTrue($done['executed']);
        self::assertSame(str_replace('600', '700', self::FILE), $this->contents());
        self::assertSame(hash('sha256', $this->contents()), $done['hash']);
    }

    public function testBackToTheDefaultTakesTheKeyOut(): void
    {
        $done = $this->editor()->change('god_class_limits.lines', null, true);

        self::assertSame(['600', '500 (default)', false], [$done['before'], $done['after'], $done['looser']]);
        self::assertStringNotContainsString('god_class_limits', $this->contents());
        self::assertFalse($this->settings()['god_class_limits.lines']['set']);
    }

    public function testAFileThatChangedMeanwhileIsNotTouched(): void
    {
        $hash = $this->editor()->read()['hash'];
        $edited = str_replace('build', 'dist', self::FILE);
        file_put_contents($this->root . '/knossos.json', $edited);
        try {
            $this->editor()->change('ignores.0', null, true, $hash);
            self::fail('The change was made.');
        } catch (InvalidArgumentException $refused) {
            self::assertStringContainsString('changed since you read it', $refused->getMessage());
        }
        self::assertSame($edited, $this->contents());
    }

    public function testAProjectWithoutAFileGetsOne(): void
    {
        unlink($this->root . '/knossos.json');
        $answer = $this->editor()->read();
        self::assertSame([false, ConfigurationEditor::NO_FILE], [$answer['exists'], $answer['hash']]);

        self::assertTrue($this->editor()->change('ignores.+', 'dist', false, ConfigurationEditor::NO_FILE)['creates']);
        self::assertFileDoesNotExist($this->root . '/knossos.json');
        $this->editor()->change('ignores.+', 'dist', true, ConfigurationEditor::NO_FILE);
        self::assertSame("{\n    \"version\": 1,\n    \"ignores\": [\"dist\"]\n}\n", $this->contents());
        // A second one decided on when there was no file finds one now.
        $this->expectException(InvalidArgumentException::class);
        $this->editor()->change('ignores.+', 'out', true, ConfigurationEditor::NO_FILE);
    }

    public function testAFileWithCommentsIsListedAndNeverWritten(): void
    {
        unlink($this->root . '/knossos.json');
        file_put_contents($this->root . '/knossos.jsonc', "{\n  // why\n  \"version\": 1,\n  \"ignores\": [\"dist\"]\n}\n");
        self::assertSame(['dist'], array_column($this->settings()['ignores']['entries'], 'text'));
        self::assertStringContainsString('comments', $this->editor()->read()['read_only']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('comments');
        $this->editor()->change('ignores.0', null, true);
    }

    public function testALinkedFileIsNotReplaced(): void
    {
        rename($this->root . '/knossos.json', $this->root . '/shared.json');
        symlink($this->root . '/shared.json', $this->root . '/knossos.json');
        try {
            $this->editor()->change('ignores.0', null, true);
            self::fail('The change was made.');
        } catch (InvalidArgumentException $refused) {
            self::assertStringContainsString('link', $refused->getMessage());
        }
        self::assertTrue(is_link($this->root . '/knossos.json'));
        self::assertSame(self::FILE, $this->contents());
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function refusals(): iterable
    {
        yield 'a setting that is none' => ['limits.nope', '1', 'There is no setting'];
        yield 'out of bounds' => ['limits.max_files', '0', 'between 1 and 100000'];
        yield 'not a number' => ['limits.max_files', 'many', 'whole number'];
        yield 'neither true nor false' => ['limits.warm_metrics', 'perhaps', 'true or false'];
        yield 'a list without an entry' => ['ignores', 'dist', 'is a list'];
        yield 'an entry past the end' => ['ignores.4', 'dist', 'no entry 4'];
        yield 'taking out an entry that is none' => ['ignores.+', null, 'no entry 1'];
        yield 'an ignore outside the project' => ['ignores.+', '../other', 'relative'];
        yield 'an empty entry' => ['ignores.+', ' ', 'not empty'];
        yield 'an unsupported framework' => ['frameworks.+', 'cobol', 'unsupported framework'];
        yield 'an entry that is no object' => ['policies.+', '["core"]', 'JSON object'];
        yield 'a rule without targets' => ['policies.+', '{"id":"x","from_boundary":"core"}', 'allow_targets or deny_targets'];
        yield 'an accepted class without a reason' => ['god_class_suppressions.+', '{"component":"App\\\\Big"}', 'reason'];
        yield 'a boundary a rule names' => ['boundaries.1', null, 'still names shell'];
        yield 'another name for a boundary a rule names' => ['boundaries.0', '{"name":"kernel","path_prefix":"src"}', 'still names core'];
        yield 'a gate' => ['gates.+', '{"name":"x","command":"rm"}', 'commands that run on your machine'];
        yield 'an enricher' => ['enrichers.+', 'x', 'programs on your machine'];
        yield 'a web root' => ['web_roots', '{}', 'in the file itself'];
    }

    #[DataProvider('refusals')]
    public function testAChangeThatWouldNotHoldIsRefused(string $key, ?string $value, string $why): void
    {
        try {
            $this->editor()->change($key, $value, true);
            self::fail('The change was made.');
        } catch (InvalidArgumentException | DiscoveryException $refused) {
            self::assertStringContainsString($why, $refused->getMessage());
        }
        self::assertSame(self::FILE, $this->contents());
    }

    /** Every setting that can be set takes a value, and gives it back. */
    public function testEverySettingCanBeSetAndTakenOut(): void
    {
        $entries = [
            'boundaries' => '{"name":"new","path_prefix":"lib"}',
            'policies' => '{"id":"two","from_boundary":"shell","allow_targets":["core"]}',
            'ignores' => 'dist',
            'dead_code_suppressions' => '{"component":"App\\\\Old*","reason":"gone soon"}',
            'diagnostic_suppressions' => '{"code":"TS1","path":"a/*","reason":"known"}',
            'test_finding_suppressions' => '{"rule":"TAUTOLOGY","reason":"meant"}',
            'god_class_suppressions' => '{"component":"App\\\\Big","reason":"a table"}',
            'frameworks' => 'laravel',
        ];
        foreach (ConfigurationSettings::all() as $setting) {
            if ($setting->readOnly !== '') {
                continue;
            }
            $before = json_decode($this->contents(), true);
            if ($setting->isSingle()) {
                $this->editor()->change($setting->key, null, true);
                $value = $setting->minimum === null ? 'off' : (string) $setting->maximum;
                self::assertTrue($this->editor()->change($setting->key, $value, true)['executed'], $setting->key);
                self::assertSame($setting->maximum ?? false, $this->settings()[$setting->key]['value'], $setting->key);
                $this->editor()->change($setting->key, null, true);
                self::assertFalse($this->settings()[$setting->key]['set'], $setting->key);
                file_put_contents($this->root . '/knossos.json', self::FILE);
                continue;
            }
            $count = count($before[$setting->key] ?? []);
            self::assertTrue($this->editor()->change($setting->key . '.+', $entries[$setting->key], true)['executed'], $setting->key);
            self::assertCount($count + 1, $this->settings()[$setting->key]['entries'], $setting->key);
            $this->editor()->change($setting->key . '.' . $count, null, true);
            self::assertCount($count, $this->settings()[$setting->key]['entries'], $setting->key);
            file_put_contents($this->root . '/knossos.json', self::FILE);
        }
    }

    /** @return iterable<string, array{string, list<mixed>, list<mixed>, bool}> */
    public static function strictness(): iterable
    {
        $rule = ['id' => 'x', 'from_boundary' => 'a', 'deny_targets' => ['b', 'c']];
        $only = ['id' => 'x', 'from_boundary' => 'a', 'allow_targets' => ['b']];
        yield 'an ignore more' => ['ignores', ['a'], ['a', 'b'], true];
        yield 'an ignore less' => ['ignores', ['a', 'b'], ['a'], false];
        yield 'one read after all' => ['ignores', ['a'], ['a', '!a/b'], false];
        yield 'one no longer read after all' => ['ignores', ['a', '!a/b'], ['a'], true];
        yield 'a suppression more' => ['god_class_suppressions', [], [['component' => 'A', 'reason' => 'b']], true];
        yield 'a suppression less' => ['dead_code_suppressions', ['A'], [], false];
        yield 'a reason for a name' => ['dead_code_suppressions', ['A'], [['component' => 'A', 'reason' => 'b']], false];
        yield 'a name put aside instead of another' => ['dead_code_suppressions', ['A'], [['component' => 'B', 'reason' => 'b']], true];
        yield 'a reason in other words' => ['god_class_suppressions', [['component' => 'A', 'reason' => 'a']], [['component' => 'A', 'reason' => 'b']], false];
        yield 'a rule more' => ['policies', [], [$rule], false];
        yield 'a rule less' => ['policies', [$rule], [], true];
        yield 'a rule that forbids less' => ['policies', [$rule], [['deny_targets' => ['b']] + $rule], true];
        yield 'a rule that forbids more' => ['policies', [$rule], [['deny_targets' => ['b', 'c', 'd']] + $rule], false];
        yield 'a rule about another part' => ['policies', [$rule], [['from_boundary' => 'z'] + $rule], true];
        yield 'a rule for fewer kinds of use' => ['policies', [$rule], [$rule + ['edge_kinds' => ['calls']]], true];
        yield 'a rule that allows more' => ['policies', [$only], [['allow_targets' => ['b', 'c']] + $only], true];
        yield 'a rule that allows less' => ['policies', [$only], [['allow_targets' => []] + $only], false];
        yield 'a suppression for one place only' => ['diagnostic_suppressions', [['code' => 'a']], [['code' => 'a', 'path' => 'src']], false];
        yield 'a suppression for every place' => ['diagnostic_suppressions', [['code' => 'a', 'path' => 'src']], [['code' => 'a']], true];
        yield 'a name of a family put aside' => ['dead_code_suppressions', ['A*'], ['Ab'], false];
        yield 'a folder in the ignored one' => ['ignores', ['docs'], ['docs/gen'], false];
        yield 'a folder beside the ignored one' => ['ignores', ['docs'], ['docs2'], true];
        yield 'a boundary' => ['boundaries', [], [['name' => 'a']], false];
    }

    /**
     * @param list<mixed> $before
     * @param list<mixed> $after
     */
    #[DataProvider('strictness')]
    public function testALessStrictListIsSaidToBe(string $setting, array $before, array $after, bool $looser): void
    {
        self::assertSame($looser, ConfigurationEntries::looser($setting, $before, $after));
    }

    public function testABudgetTakenOutIsNoLongerChecked(): void
    {
        $this->editor()->change('quality_budgets.new_cycles', '0', true);
        $gone = $this->editor()->change('quality_budgets.new_cycles', null, false);

        self::assertSame(['0', 'not checked', true], [$gone['before'], $gone['after'], $gone['looser']]);
    }

    public function testEntriesReadAsSentences(): void
    {
        self::assertSame('a may only use b', ConfigurationEntries::text('policies', ['from_boundary' => 'a', 'allow_targets' => ['b']]));
        self::assertSame('a may use nothing else', ConfigurationEntries::text('policies', ['from_boundary' => 'a', 'allow_targets' => []]));
        self::assertSame('a may not use b by calls', ConfigurationEntries::text('policies', ['from_boundary' => 'a', 'deny_targets' => ['b'], 'edge_kinds' => ['calls']]));
        self::assertSame('TS1 in a/*: known', ConfigurationEntries::text('diagnostic_suppressions', ['code' => 'TS1', 'path' => 'a/*', 'reason' => 'known']));
        self::assertSame('TAUTOLOGY', ConfigurationEntries::text('test_finding_suppressions', ['rule' => 'TAUTOLOGY']));
        self::assertSame('App\\Big: a table', ConfigurationEntries::text('god_class_suppressions', ['component' => 'App\\Big', 'reason' => 'a table']));
        self::assertSame('cs runs make cs for src/*', ConfigurationEntries::text('gates', ['name' => 'cs', 'command' => 'make cs', 'applies_to' => ['src/*']]));
    }

    public function testAPlaceARuleIsAboutIsNotMovedWithoutAWord(): void
    {
        $at = static fn(string $path): array => [['name' => 'a', 'path_prefix' => $path]];
        $rule = [['from_boundary' => 'a', 'deny_targets' => ['b']]];

        self::assertTrue(ConfigurationEntries::looser('boundaries', $at('src'), $at('nowhere'), $rule));
        self::assertFalse(ConfigurationEntries::looser('boundaries', $at('src'), $at('nowhere'), []));
        self::assertFalse(ConfigurationEntries::looser('boundaries', $at('src'), [...$at('src'), ['name' => 'b', 'path_prefix' => 'lib']], $rule));
    }

    public function testALinkThatLeadsNowhereIsNotReplaced(): void
    {
        unlink($this->root . '/knossos.json');
        symlink($this->root . '/gone.json', $this->root . '/knossos.json');
        $this->expectExceptionMessage('is a link to another file');
        try {
            (new ConfigurationEditor($this->root))->change('limits.max_files', '5', true);
        } finally {
            self::assertTrue(is_link($this->root . '/knossos.json'));
        }
    }
}
