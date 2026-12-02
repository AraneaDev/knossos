<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Discovery;

use Knossos\Discovery\DiscoveredFile;
use Knossos\Discovery\Manifest\ManifestPaths;
use Knossos\Discovery\ProjectDiscoverer;
use Knossos\Discovery\SourceClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The path classification discovery, the drift oracles and the watcher share,
 * asked directly: one case per branch, so a broken branch names itself rather
 * than surfacing as a file missing from a scan.
 */
#[Group('discovery')]
final class SourceClassifierTest extends \Knossos\Tests\Phpunit\KnossosTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = self::scratchPath('knossos-classifier');
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function unitKinds(): iterable
    {
        yield 'gitignore' => ['sub/.gitignore', 'gitignore'];
        yield 'readme' => ['README.md', 'readme'];
        yield 'localised readme' => ['docs/readme.nl.md', 'readme'];
        yield 'not a readme' => ['readme-notes.md', 'markdown'];
        yield 'markdown page' => ['content/blog/post.md', 'markdown'];
        yield 'shell' => ['bin/run.sh', 'shell'];
        yield 'bash' => ['bin/run.bash', 'shell'];
        yield 'dockerfile' => ['Dockerfile', 'dockerfile'];
        yield 'dockerfile variant' => ['Dockerfile.dev', 'dockerfile'];
        yield 'dockerfile suffix' => ['api.dockerfile', 'dockerfile'];
        yield 'composer' => ['composer.json', 'composer'];
        yield 'knossos' => ['knossos.json', 'knossos'];
        yield 'knossos jsonc' => ['knossos.jsonc', 'knossos'];
        yield 'node' => ['pkg/package.json', 'node'];
        yield 'azure function' => ['fn/function.json', 'azure_function'];
        yield 'html' => ['index.html', 'html'];
        yield 'htm' => ['page.htm', 'html'];
        yield 'yml' => ['.github/workflows/ci.yml', 'yaml'];
        yield 'yaml' => ['config/services.yaml', 'yaml'];
        yield 'neon' => ['phpstan.neon', 'yaml'];
        yield 'neon dist' => ['phpstan.neon.dist', 'yaml'];
        yield 'hooks' => ['hooks/hooks.json', 'agent_config'];
        yield 'mcp' => ['.mcp.json', 'agent_config'];
        yield 'plugin' => ['.claude-plugin/plugin.json', 'agent_config'];
        yield 'claude settings' => ['.claude/settings.local.json', 'agent_config'];
        yield 'claude settings at root' => ['.claude/settings.json', 'agent_config'];
        yield 'knip' => ['knip.json', 'knip'];
        yield 'knip jsonc' => ['.knip.jsonc', 'knip'];
        yield 'pyproject' => ['pyproject.toml', 'python'];
        yield 'requirements' => ['requirements.txt', 'requirements'];
        yield 'requirements variant' => ['requirements-dev.txt', 'requirements'];
        yield 'not requirements' => ['requirements-dev.md', 'markdown'];
        yield 'tsconfig' => ['tsconfig.json', 'typescript'];
        yield 'tsconfig variant' => ['tsconfig.build.json', 'typescript'];
        yield 'jsconfig' => ['jsconfig.json', 'typescript'];
        yield 'jsconfig variant' => ['web/jsconfig.app.json', 'typescript'];
        yield 'not a jsconfig' => ['jsconfig.md', 'markdown'];
        yield 'cargo' => ['crates/a/Cargo.toml', 'cargo'];
        yield 'tool config' => ['vite.config.ts', 'tool_config'];
        yield 'cypress' => ['cypress.json', 'tool_config'];
        yield 'plain source' => ['src/a.ts', null];
        yield 'other json' => ['data.json', null];
    }

    #[DataProvider('unitKinds')]
    public function testUnitKindForNamesEveryManifestKind(string $path, ?string $kind): void
    {
        assertSame($kind, SourceClassifier::unitKindFor($path));
        assertSame($kind, ProjectDiscoverer::classify($path)['unitKind']);
    }

    /** Only package and build manifests make their directory a manifest root. */
    public function testIsManifestCoversOnlyPackageAndBuildManifests(): void
    {
        foreach (['composer.json', 'package.json', 'pyproject.toml', 'requirements.txt', 'tsconfig.json', 'Cargo.toml'] as $path) {
            self::assertTrue(SourceClassifier::isManifest($path), $path);
        }
        foreach (['knossos.json', 'index.html', 'ci.yml', 'Dockerfile', 'src/a.ts'] as $path) {
            self::assertFalse(SourceClassifier::isManifest($path), $path);
        }
        self::assertTrue(ProjectDiscoverer::isManifest('composer.json'));
    }

    /** The configuration exemption is by basename, case-insensitive, and nothing else. */
    public function testIsConfigurationFileMatchesOnlyTheKnossosConfig(): void
    {
        self::assertTrue(SourceClassifier::isConfigurationFile('knossos.json'));
        self::assertTrue(SourceClassifier::isConfigurationFile('sub/KNOSSOS.JSONC'));
        self::assertFalse(SourceClassifier::isConfigurationFile('knossos.json.bak'));
        self::assertTrue(ProjectDiscoverer::isConfigurationFile('knossos.json'));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function extensions(): iterable
    {
        yield 'php' => ['a.php', 'php'];
        yield 'tsx' => ['a.TSX', 'typescript'];
        yield 'vue' => ['a.vue', 'typescript'];
        yield 'mjs' => ['a.mjs', 'javascript'];
        yield 'pyi' => ['a.pyi', 'python'];
        yield 'rs' => ['a.rs', 'rust'];
        yield 'unknown' => ['a.txt', null];
    }

    #[DataProvider('extensions')]
    public function testLanguageForReadsTheExtension(string $path, ?string $language): void
    {
        assertSame($language, SourceClassifier::classify($path)['language']);
        assertSame($language, ProjectDiscoverer::classify($path)['language']);
    }

    /** An extensionless file is classified by its shebang, and only when its path is given. */
    public function testLanguageForReadsAShebangOnlyForExtensionlessFiles(): void
    {
        $scripts = [
            'php' => "#!/usr/bin/env php8.3\n<?php\n",
            'node' => "#!/usr/bin/env node\n",
            'python' => "#!/usr/bin/python3\n",
            'shell' => "#!/bin/sh\n",
            'plain' => "no shebang\n",
            'phpstorm' => "#!/opt/phpstorm/bin/run\n",
        ];
        foreach ($scripts as $name => $contents) {
            file_put_contents($this->directory . '/' . $name, $contents);
        }
        file_put_contents($this->directory . '/script.txt', "#!/usr/bin/env php\n");

        assertSame('php', SourceClassifier::classify('php', $this->directory . '/php')['language']);
        assertSame('javascript', SourceClassifier::classify('node', $this->directory . '/node')['language']);
        assertSame('python', SourceClassifier::classify('python', $this->directory . '/python')['language']);
        self::assertNull(SourceClassifier::classify('shell', $this->directory . '/shell')['language']);
        self::assertNull(SourceClassifier::classify('plain', $this->directory . '/plain')['language']);
        self::assertNull(SourceClassifier::classify('phpstorm', $this->directory . '/phpstorm')['language']);
        self::assertNull(SourceClassifier::classify('php')['language']);
        self::assertNull(SourceClassifier::classify('script.txt', $this->directory . '/script.txt')['language']);
        self::assertNull(SourceClassifier::classify('missing', $this->directory . '/missing')['language']);
    }

    /** An extensionless script whose shebang names sh, bash, dash or zsh is a shell unit. */
    public function testUnitKindForReadsAShellShebangOnlyForExtensionlessFiles(): void
    {
        $scripts = [
            'sh' => "#!/bin/sh\n",
            'bash' => "#!/usr/bin/env bash\n",
            'dash' => "#!/bin/dash -e\n",
            'zsh' => "#!/usr/bin/zsh\n",
            'php' => "#!/usr/bin/env php\n",
            'shellcheck' => "#!/opt/shellcheck/bin/run\n",
            'plain' => "no shebang\n",
            'notes.txt' => "#!/bin/sh\n",
        ];
        foreach ($scripts as $name => $contents) {
            file_put_contents($this->directory . '/' . $name, $contents);
        }

        foreach (['sh', 'bash', 'dash', 'zsh'] as $name) {
            assertSame('shell', SourceClassifier::unitKindFor($name, $this->directory . '/' . $name), $name);
            assertSame('shell', ProjectDiscoverer::classify($name, $this->directory . '/' . $name)['unitKind'], $name);
        }
        foreach (['php', 'shellcheck', 'plain', 'notes.txt', 'missing'] as $name) {
            self::assertNull(SourceClassifier::unitKindFor($name, $this->directory . '/' . $name), $name);
        }
        self::assertNull(SourceClassifier::unitKindFor('sh'));
    }

    /** The shell in a shebang is matched without regard to case, as the languages are. */
    public function testUnitKindForReadsAShellShebangInAnyCase(): void
    {
        file_put_contents($this->directory . '/upper-bash', "#!/bin/BASH\n");
        file_put_contents($this->directory . '/upper-env', "#!/usr/bin/ENV Sh -e\n");

        assertSame('shell', SourceClassifier::unitKindFor('upper-bash', $this->directory . '/upper-bash'));
        assertSame('shell', SourceClassifier::unitKindFor('upper-env', $this->directory . '/upper-env'));
    }

    /** One call gives both answers for a file and its shebang, and its unit kind is the one unitKindFor gives. */
    public function testClassifyGivesTheLanguageAndTheUnitKindTogether(): void
    {
        file_put_contents($this->directory . '/run', "#!/bin/sh\n");
        file_put_contents($this->directory . '/tool', "#!/usr/bin/env php\n");
        $cases = [
            ['run', 'run', ['language' => null, 'unitKind' => 'shell']],
            ['tool', 'tool', ['language' => 'php', 'unitKind' => null]],
            ['composer.json', null, ['language' => null, 'unitKind' => 'composer']],
            ['src/a.php', null, ['language' => 'php', 'unitKind' => null]],
            ['run', null, ['language' => null, 'unitKind' => null]],
        ];

        foreach ($cases as [$relative, $file, $expected]) {
            $absolute = $file === null ? null : $this->directory . '/' . $file;
            assertSame($expected, SourceClassifier::classify($relative, $absolute), $relative);
            assertSame($expected['unitKind'], SourceClassifier::unitKindFor($relative, $absolute), $relative);
        }
    }

    /** The interpreter in a shebang is matched without regard to case. */
    public function testLanguageForReadsAShebangInAnyCase(): void
    {
        file_put_contents($this->directory . '/upper-php', "#!/usr/bin/env PHP\n");
        file_put_contents($this->directory . '/upper-node', "#!/usr/bin/env NODE\n");
        file_put_contents($this->directory . '/upper-python', "#!/usr/bin/env Python3\n");

        assertSame('php', SourceClassifier::classify('upper-php', $this->directory . '/upper-php')['language']);
        assertSame('javascript', SourceClassifier::classify('upper-node', $this->directory . '/upper-node')['language']);
        assertSame('python', SourceClassifier::classify('upper-python', $this->directory . '/upper-python')['language']);
    }

    /** A name a stable id cannot carry: invalid UTF-8 or a control character. */
    public function testIsSupportedPathRejectsInvalidUtf8AndControlCharacters(): void
    {
        self::assertTrue(SourceClassifier::isSupportedPath('src/ünïcode.ts'));
        self::assertFalse(SourceClassifier::isSupportedPath("src/\xff.ts"));
        self::assertFalse(SourceClassifier::isSupportedPath("src/a\tb.ts"));
        self::assertFalse(SourceClassifier::isSupportedPath("src/a\x7fb.ts"));
        self::assertTrue(ProjectDiscoverer::isSupportedPath('src/a.ts'));
    }

    /** `tsc` output needs both a TypeScript sibling and the source-map trailer. */
    public function testIsCompiledSiblingNeedsTheSiblingAndTheSourceMapTrailer(): void
    {
        $mapped = $this->directory . '/mapped.js';
        $plain = $this->directory . '/plain.js';
        file_put_contents($mapped, "export {};\n//# sourceMappingURL=mapped.js.map\n");
        file_put_contents($plain, "export {};\n");
        $exists = static fn(array $paths): \Closure => static fn(string $path): bool => in_array($path, $paths, true);

        self::assertTrue(SourceClassifier::isCompiledSibling('src/mapped.js', $mapped, $exists(['src/mapped.ts'])));
        self::assertTrue(SourceClassifier::isCompiledSibling('src/mapped.js', $mapped, $exists(['src/mapped.tsx'])));
        self::assertTrue(SourceClassifier::isCompiledSibling('src/mapped.mjs', $mapped, $exists(['src/mapped.mts'])));
        self::assertTrue(SourceClassifier::isCompiledSibling('src/mapped.cjs', $mapped, $exists(['src/mapped.cts'])));
        self::assertFalse(SourceClassifier::isCompiledSibling('src/mapped.mjs', $mapped, $exists(['src/mapped.ts'])));
        self::assertFalse(SourceClassifier::isCompiledSibling('src/mapped.js', $mapped, $exists([])));
        self::assertFalse(SourceClassifier::isCompiledSibling('src/plain.js', $plain, $exists(['src/plain.ts'])));
        self::assertFalse(SourceClassifier::isCompiledSibling('src/mapped.ts', $mapped, $exists(['src/mapped.ts'])));
        self::assertFalse(SourceClassifier::isCompiledSibling('src/gone.js', $this->directory . '/gone.js', $exists(['src/gone.ts'])));
        self::assertTrue(ProjectDiscoverer::isCompiledSibling('src/mapped.js', $mapped, $exists(['src/mapped.ts'])));
    }

    /** Only the compiled sibling is dropped, and the remaining files keep their order. */
    public function testWithoutCompiledSiblingsDropsOnlyTscOutput(): void
    {
        $mapped = $this->directory . '/mapped.js';
        file_put_contents($mapped, "export {};\n//# sourceMappingURL=mapped.js.map\n");
        $file = static fn(string $relative, string $absolute): DiscoveredFile => new DiscoveredFile($relative, $absolute, 'javascript', 1, 0, 'h');
        $source = $file('src/mapped.ts', $this->directory . '/mapped.ts');
        $compiled = $file('src/mapped.js', $mapped);
        $alone = $file('lib/mapped.js', $mapped);

        assertSame([$source, $alone], SourceClassifier::withoutCompiledSiblings([$source, $compiled, $alone]));
    }

    /**
     * The extensions a manifest's entry point may name are the extensions a
     * language is classified from, in the order the readers' patterns try them.
     */
    public function testEntryPointExtensionsAreTheClassifiedOnes(): void
    {
        assertSame(
            ['php', 'js', 'jsx', 'mjs', 'cjs', 'ts', 'tsx', 'mts', 'cts', 'vue', 'svelte', 'astro', 'py', 'pyi', 'rs'],
            ManifestPaths::entryPointExtensions(),
        );
        foreach (ManifestPaths::entryPointExtensions() as $extension) {
            self::assertNotNull(SourceClassifier::classify('src/a.' . strtoupper($extension))['language'], $extension);
        }
    }

    /**
     * Every basename the old chain of `if`s branched on, with near misses and
     * case, folder and separator variants, gets the same unit kind from the
     * exact-name map and ordered rules as from the chain it replaced.
     */
    public function testTheUnitKindByNameMatchesTheChainItReplacedOnEveryBranch(): void
    {
        $names = [
            '.gitignore', 'gitignore', 'README.md', 'readme.en.md', 'readme.EN.md', 'readme-dev.md', 'readme.md.txt', 'readme', 'guide.md', 'a.MD',
            'build.sh', 'run.bash', 'x.shell', 'Dockerfile', 'dockerfile.dev', 'api.Dockerfile', 'dockerfiles', 'composer.json', 'composer.lock',
            'knossos.json', 'knossos.jsonc', 'knossos.yaml', 'package.json', 'package-lock.json', 'function.json', 'functions.json', 'index.html', 'page.htm', 'a.xhtml',
            'docker-compose.yml', 'ci.yaml', 'a.yml.dist', 'phpstan.neon', 'phpstan.neon.dist', 'neon', 'hooks.json', '.mcp.json', 'mcp.json', 'plugin.json',
            'settings.json', 'settings.local.json', 'knip.json', 'knip.jsonc', '.knip.json', '.knip.jsonc', 'knip.config.ts', 'pyproject.toml', 'requirements.txt',
            'requirements-dev.txt', 'requirements-.txt', 'requirements_dev.txt', 'requirements-dev.in', 'tsconfig.json', 'tsconfig.build.json', 'tsconfig.json5',
            'jsconfig.json', 'jsconfig.app.json', 'tsconfig', 'Cargo.toml', 'cargo.lock', 'vite.config.ts', 'jest.config.js', 'vitest.config.mts', 'cypress.json',
            'webpack.config.cjs', 'index.ts', 'main.py', 'lib.rs', 'Makefile', 'LICENSE', '.env', 'config.js',
        ];
        $folders = ['', 'sub/', 'a/b/', '.claude/', 'x/.claude/', '.vitepress/', '.vitepress/theme/', 'Sub\\Dir\\', '.claude\\'];
        $compared = 0;
        foreach ($names as $name) {
            foreach ([$name, strtoupper($name)] as $spelled) {
                foreach ($folders as $folder) {
                    $path = $folder . $spelled;
                    self::assertSame(self::unitKindByNameBeforeTheMap($path), SourceClassifier::unitKindFor($path), $path);
                    ++$compared;
                }
            }
        }
        self::assertSame(count($names) * 2 * count($folders), $compared);
    }

    /**
     * The oracle: unitKindByName as it was before it became an exact-name map
     * and an ordered rule list, kept verbatim so the property test above
     * compares the two on every branch.
     */
    private static function unitKindByNameBeforeTheMap(string $relativePath): ?string
    {
        $basename = strtolower(basename($relativePath));
        if ($basename === '.gitignore') {
            return \Knossos\Discovery\UnitKind::Gitignore->value;
        }
        // A README writes down the command that runs a one-off script.
        if (preg_match('/^readme(?:\.[a-z]+)?\.md$/', $basename) === 1) {
            return \Knossos\Discovery\UnitKind::Readme->value;
        }
        // A VitePress or VuePress page compiles to a Vue component, and its
        // `<script setup>` is the only thing that reaches the components it
        // imports. Read as a unit for those imports, as an HTML page is;
        // whether the page is in a site at all is decided once every file
        // is known ({@see \Knossos\Discovery\EntryPointResolver}).
        if (str_ends_with($basename, '.md')) {
            return \Knossos\Discovery\UnitKind::Markdown->value;
        }
        // A shell script starts the programs it runs, which nothing imports.
        if (str_ends_with($basename, '.sh') || str_ends_with($basename, '.bash')) {
            return \Knossos\Discovery\UnitKind::Shell->value;
        }
        // A container's CMD and ENTRYPOINT start a script nothing imports.
        if ($basename === 'dockerfile' || str_starts_with($basename, 'dockerfile.') || str_ends_with($basename, '.dockerfile')) {
            return \Knossos\Discovery\UnitKind::Dockerfile->value;
        }
        if ($basename === 'composer.json') {
            return \Knossos\Discovery\UnitKind::Composer->value;
        }
        if ($basename === 'knossos.json' || $basename === 'knossos.jsonc') {
            return \Knossos\Discovery\UnitKind::Knossos->value;
        }
        if ($basename === 'package.json') {
            return \Knossos\Discovery\UnitKind::Node->value;
        }
        // An Azure Functions binding manifest. The basename is generic enough
        // that another tool could own it, so the reader below asks for the
        // `scriptFile` key rather than assuming the shape; a function.json that
        // is something else contributes no entry points and costs one unit.
        if ($basename === 'function.json') {
            return \Knossos\Discovery\UnitKind::AzureFunction->value;
        }
        // An HTML shell is the only thing that reaches a single-page
        // application's entry module, and nothing in the project imports it.
        // Read as a unit rather than as a file: it contributes entry points,
        // not nodes, and no scanner parses HTML.
        if (str_ends_with($basename, '.html') || str_ends_with($basename, '.htm')) {
            return \Knossos\Discovery\UnitKind::Html->value;
        }
        // Compose files, CI workflows and deployment manifests all name source
        // files by path. Read for those paths only; no YAML parser is involved
        // and none is needed, for the same reason the Composer script reader
        // tokenises shell commands crudely.
        if (str_ends_with($basename, '.yml') || str_ends_with($basename, '.yaml')) {
            return \Knossos\Discovery\UnitKind::Yaml->value;
        }
        // NEON, PHPStan's config format, is YAML's shape: the rules and
        // extensions it registers are class names nothing in PHP references.
        if (str_ends_with($basename, '.neon') || str_ends_with($basename, '.neon.dist')) {
            return \Knossos\Discovery\UnitKind::Yaml->value;
        }
        // A Claude Code plugin runs its hooks and MCP servers from commands in
        // these files, which name the scripts by path; nothing imports them.
        $normalized = str_replace('\\', '/', $relativePath);
        if (in_array($basename, ['hooks.json', '.mcp.json', 'plugin.json'], true)
            || preg_match('#(?:^|/)\.claude/settings(?:\.[a-z]+)?\.json$#', strtolower($normalized)) === 1) {
            return \Knossos\Discovery\UnitKind::AgentConfig->value;
        }
        if (in_array($basename, ['knip.json', 'knip.jsonc', '.knip.json', '.knip.jsonc'], true)) {
            return \Knossos\Discovery\UnitKind::Knip->value;
        }
        if ($basename === 'pyproject.toml') {
            return \Knossos\Discovery\UnitKind::Python->value;
        }
        // requirements.txt and its per-environment siblings (requirements-dev.txt,
        // requirements-prod.txt) are the legacy Python dependency manifest — the
        // pyproject.toml of projects that never migrated to PEP 621. Recorded as
        // their own unit so an edit invalidates the analyzer cache the way a
        // composer.json edit does.
        if ($basename === 'requirements.txt' || (str_starts_with($basename, 'requirements-') && str_ends_with($basename, '.txt'))) {
            return \Knossos\Discovery\UnitKind::Requirements->value;
        }
        // A jsconfig.json is a tsconfig for JavaScript: the TypeScript worker reads it the same way.
        foreach (['tsconfig', 'jsconfig'] as $config) {
            if ($basename === $config . '.json' || (str_starts_with($basename, $config . '.') && str_ends_with($basename, '.json'))) {
                return \Knossos\Discovery\UnitKind::Typescript->value;
            }
        }
        if ($basename === 'cargo.toml') {
            return \Knossos\Discovery\UnitKind::Cargo->value;
        }

        // A tool config is read TWICE: as an ordinary source module by the
        // language worker, and as a unit here for the files it tells its tool
        // to load. The two `if` blocks in discover() are independent, so one
        // file may be both — which is why this needs no scanner change.
        if (\Knossos\Classification\ToolConfigModuleRule::isToolConfigPath($relativePath) || $basename === 'cypress.json') {
            return \Knossos\Discovery\UnitKind::ToolConfig->value;
        }

        return null;
    }
}
