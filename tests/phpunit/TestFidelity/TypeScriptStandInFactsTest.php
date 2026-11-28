<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\TestFidelity;

use Knossos\Scanner\Protocol\NodeFact;
use Knossos\Scanner\Protocol\ScanContribution;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * The facts GS-15 added to the TypeScript worker's doubles, as the real
 * worker reads them out of a project: a `__mocks__/` file as the double of
 * the module beside it (8), a pin whose shape the member's declared return
 * refuses (5, 6), a scalar literal cast away for an object return (9), and
 * the literals a call matcher lists that a parameter's type refuses (7). The
 * worker's own vitest suite pins the same readings in-process; these run it
 * as the core does, so the paths a scan takes through it count towards its
 * coverage.
 */
#[Group('test-fidelity')]
#[Group('typescript-scanner')]
final class TypeScriptStandInFactsTest extends KnossosTestCase
{
    use ScansTypeScript;

    private const STRICT = '{"compilerOptions":{"strict":true,"target":"ES2022","module":"ESNext","moduleResolution":"bundler"}}';

    /**
     * Every test double of the scan, as `path:line` => its attributes; the
     * first double of a line, unless `$pattern` names another.
     *
     * @param array<string, string> $files
     * @return array<string, array<string, mixed>>
     */
    private function doubles(array $files, ?string $pattern = null): array
    {
        $doubles = [];
        foreach ($this->scanTypeScript(['tsconfig.json' => self::STRICT] + $files) as $contribution) {
            assert($contribution instanceof ScanContribution);
            foreach ($contribution->nodes as $node) {
                assert($node instanceof NodeFact);
                $key = $node->evidence->relativePath . ':' . $node->evidence->startLine;
                if ($node->kind === 'test_double' && !isset($doubles[$key]) && ($pattern === null || $node->attributes['pattern'] === $pattern)) {
                    $doubles[$key] = $node->attributes;
                }
            }
        }

        return $doubles;
    }

    /**
     * The first pinned value of a double's first member, less what does not
     * concern the shape: `api`, `assignable`, `typed` and `promise_on_sync`.
     *
     * @param array<string, array<string, mixed>> $doubles
     * @return array<string, mixed>
     */
    private static function pin(array $doubles, string $at): array
    {
        $members = $doubles[$at]['members'] ?? null;
        assert(is_array($members) && is_array($members[0]) && is_array($members[0]['returns']) && is_array($members[0]['returns'][0]), $at);

        return array_intersect_key($members[0]['returns'][0], array_flip(['api', 'assignable', 'typed', 'promise_on_sync']));
    }

    /**
     * The names each manual mock of the scan stands in with, by the mock's path.
     *
     * @param array<string, string> $files
     * @return array<string, array{string, list<string>}>
     */
    private function manualMocks(array $files): array
    {
        $mocks = [];
        foreach ($this->doubles($files, 'manual-mock') as $at => $attributes) {
            $members = $attributes['members'];
            $target = $attributes['target'];
            assert(is_array($members) && is_array($target) && is_string($target['specifier']));
            $names = array_map(static fn(mixed $member): string => is_array($member) && is_string($member['name']) ? $member['name'] : '', $members);
            sort($names);
            $mocks[explode(':', $at)[0]] = [$target['specifier'], $names];
        }
        ksort($mocks);

        return $mocks;
    }

    /** Nemesis's `experiments/typescript/manual-mock`, and the mocks that stand for nothing beside it. */
    public function testAManualMockStandsInOnlyForAProjectModuleWhoseNamesAreAllKnown(): void
    {
        $mocks = $this->manualMocks([
            'src/registry.ts' => "export function lookup(key: string): string { return key; }\nexport function store(key: string): void { void key; }\n",
            'src/__mocks__/registry.ts' => "import { vi } from 'vitest';\n\nexport const lookup = vi.fn();\n\nexport const store = vi.fn();\n\nexport const resolve = vi.fn();\n",
            'src/open.ts' => "export * from 'not-installed';\nexport const a = 1;\n",
            'src/barrel.ts' => "export * from './open';\nexport const b = 1;\n",
            'src/closed.ts' => "export * from './leaf';\nexport const c = 1;\n",
            'src/leaf.ts' => "export const d = 1;\n",
            'src/__mocks__/open.ts' => "export const a = 1;\nexport const gone = 1;\n",
            'src/__mocks__/barrel.ts' => "export const gone = 1;\n",
            'src/__mocks__/closed.ts' => "export const gone = 1;\n",
            'src/__mocks__/handlers.ts' => "export const handlers = [];\n",
            '__mocks__/axios.ts' => "export default { get: () => 1 };\n",
            'src/timer.ts' => "export function start(): number { return 1; }\n",
            'src/__mocks__/timer.ts' => "export = { start: () => 2 };\n",
            'src/mailer.ts' => "export function send(): void {}\n",
            'src/__mocks__/mailer.ts' => implode("\n", [
                'export const send = () => undefined;',
                'export function __setMockData(data: string[]): void { void data; }',
                'export type MailStub = { to: string };',
                'export interface MailCall { to: string }',
                'type Local = number;',
                'export type { Local };',
                'export const gone = 1;',
                '',
            ]),
            'src/legacy/db.ts' => "export const query = 1;\n",
            'src/__mocks__/legacy/db.ts' => "export const helperOnly = 1;\n",
        ]);

        // A re-export from a module nothing resolves, directly or through a
        // barrel; a helper with no module beside it; a package's mock; a
        // mock that hands back one object; and a file nested deeper: none
        // stands in. The mock's `__` helper and types are no names it
        // stands in with.
        assertSame([
            'src/__mocks__/closed.ts' => ['../closed', ['gone']],
            'src/__mocks__/mailer.ts' => ['../mailer', ['gone', 'send']],
            'src/__mocks__/registry.ts' => ['../registry', ['lookup', 'resolve', 'store']],
        ], $mocks);
    }

    /** GS-15 (5): a resolved or rejected promise is held only to a return type that surely holds none. */
    public function testAPromisePinnedOnAMemberIsHeldToAReturnThatSurelyHoldsNone(): void
    {
        $doubles = $this->doubles([
            'src/job.ts' => implode("\n", [
                'export interface Thenable { then(done: (value: string) => void): void; }',
                'export class Job {',
                "  async load(): Promise<string> { return 'x'; }",
                "  run(): Thenable { return { then: (done) => done('x') }; }",
                "  either(): string | Promise<string> { return 'x'; }",
                '  raw(): any { return 1; }',
                '  opaque(): unknown { return 1; }',
                '  pick<T>(): T { throw new Error(); }',
                '  thing(): object { return {}; }',
                '  empty(): {} { return {}; }',
                '  weak(): { a?: string } { return {}; }',
                '  count(): number | undefined { return 1; }',
                '  items(): string[] { return []; }',
                '  reset(): void {}',
                "  inferred() { return 'x'; }",
                "  latest(): string { return 'x'; }",
                '  make(): () => string { return () => "x"; }',
                '  shape(): { id: number } { return { id: 1 }; }',
                '}',
                '',
            ]),
            'tests/job.test.ts' => implode("\n", [
                "import { vi } from 'vitest';",
                "import { Job } from '../src/job';",
                'const job = new Job();',
                "vi.spyOn(job, 'load').mockResolvedValue('y');",
                "vi.spyOn(job, 'latest').mockRejectedValue(new Error('y'));",
                "vi.spyOn(job, 'run').mockResolvedValue('y');",
                "vi.spyOn(job, 'either').mockResolvedValue('y');",
                "vi.spyOn(job, 'raw').mockResolvedValue('y');",
                "vi.spyOn(job, 'opaque').mockRejectedValue('y');",
                "vi.spyOn(job, 'pick').mockResolvedValue('y');",
                "vi.spyOn(job, 'thing').mockResolvedValue('y');",
                "vi.spyOn(job, 'empty').mockResolvedValue('y');",
                "vi.spyOn(job, 'weak').mockResolvedValue('y');",
                'vi.spyOn(job, \'count\').mockResolvedValue(1);',
                "vi.spyOn(job, 'items').mockResolvedValueOnce([]);",
                'vi.spyOn(job, \'reset\').mockResolvedValue(undefined);',
                "vi.spyOn(job, 'inferred').mockRejectedValue('y');",
                "vi.spyOn(job, 'make').mockResolvedValue(() => 'y');",
                'vi.spyOn(job, \'shape\').mockResolvedValue({ id: 2 });',
                '',
            ]),
        ]);
        $at = static fn(int $line): array => self::pin($doubles, 'tests/job.test.ts:' . $line);

        // A promise member: the value it resolves to is judged as before.
        assertSame(['api' => 'mockResolvedValue', 'assignable' => true, 'typed' => true], $at(4));
        // A sync member that returns a string.
        assertSame(['api' => 'mockRejectedValue', 'assignable' => false, 'typed' => true, 'promise_on_sync' => true], $at(5));
        // A custom thenable, a union with a promise, any, unknown, a type
        // parameter, object, {} and a weak type are never held to the shape.
        foreach (range(6, 13) as $line) {
            assertSame(false, array_key_exists('promise_on_sync', $at($line)), (string) $line);
        }
        // The true twins: a number or undefined, an array, a function and an object of required names hold no promise.
        foreach ([14, 15, 18, 19] as $line) {
            assertSame([false, true, true], [$at($line)['assignable'], $at($line)['typed'], $at($line)['promise_on_sync'] ?? null], (string) $line);
        }
        // A void member ignores it, an inferred return is undeclared: a warning.
        assertSame([false, false, true], [$at(16)['assignable'], $at(16)['typed'], $at(16)['promise_on_sync'] ?? null]);
        assertSame([false, false, true], [$at(17)['assignable'], $at(17)['typed'], $at(17)['promise_on_sync'] ?? null]);
    }

    /** GS-15 (6): `mockReturnThis()` is held to a member that returns the object, and to no open type. */
    public function testTheObjectItselfPinnedIsHeldToAMemberThatReturnsIt(): void
    {
        $doubles = $this->doubles([
            'src/query.ts' => implode("\n", [
                'export interface Fluent { where(): Fluent; }',
                'export class Query implements Fluent {',
                '  where(): this { return this; }',
                '  order(): Query { return this; }',
                '  as(): Fluent { return this; }',
                '  raw(): any { return this; }',
                '  pick<T>(): T { throw new Error(); }',
                '  count(): number { return 0; }',
                '  close(): void {}',
                '  later(): PromiseLike<Query> { return Promise.resolve(this); }',
                '  maybe(): number | void { return 0; }',
                '}',
                '',
            ]),
            'tests/query.test.ts' => implode("\n", [
                "import { vi } from 'vitest';",
                "import { Query } from '../src/query';",
                'const query = new Query();',
                "vi.spyOn(query, 'where').mockReturnThis();",
                "vi.spyOn(query, 'order').mockReturnThis();",
                "vi.spyOn(query, 'as').mockReturnThis();",
                "vi.spyOn(query, 'raw').mockReturnThis();",
                "vi.spyOn(query, 'pick').mockReturnThis();",
                "vi.spyOn(query, 'count').mockReturnThis();",
                "vi.spyOn(query, 'close').mockReturnThis();",
                "vi.spyOn(query, 'later').mockReturnThis();",
                "vi.spyOn(query, 'maybe').mockReturnThis();",
                '',
            ]),
        ]);
        $at = static fn(int $line): array => self::pin($doubles, 'tests/query.test.ts:' . $line);

        foreach ([4, 5, 6] as $line) {
            assertSame(['api' => 'mockReturnThis', 'assignable' => true, 'typed' => true], $at($line), (string) $line);
        }
        foreach ([7, 8, 11] as $line) {
            assertSame(['api' => 'mockReturnThis', 'assignable' => 'unknown', 'typed' => false], $at($line), (string) $line);
        }
        assertSame(['api' => 'mockReturnThis', 'assignable' => false, 'typed' => true], $at(9));
        // A void member ignores what it hands back: a warning, unless the return may also be a value.
        assertSame(['api' => 'mockReturnThis', 'assignable' => false, 'typed' => false], $at(10));
        assertSame(['api' => 'mockReturnThis', 'assignable' => false, 'typed' => true], $at(12));
    }

    /** GS-15 (9): a scalar literal cast away is refused for a declared project object return only. */
    public function testAScalarCastAwayIsRefusedForADeclaredObjectReturn(): void
    {
        $doubles = $this->doubles([
            'src/catalog.ts' => implode("\n", [
                'export interface Item { sku: string; title: string }',
                'export class Box { constructor(public sku: string) {} }',
                'export interface Generic<T> { value: T }',
                'export class Catalog {',
                "  find(): Item { return { sku: 'a', title: 'b' }; }",
                "  box(): Box { return new Box('a'); }",
                "  async load(): Promise<Item> { return { sku: 'a', title: 'b' }; }",
                "  either(): Item | string { return 'a'; }",
                '  maybe(): Item | undefined { return undefined; }',
                '  raw(): any { return 1; }',
                '  opaque(): unknown { return 1; }',
                '  pick<T>(): T { throw new Error(); }',
                "  wrap(): Generic<string> { return { value: 'a' }; }",
                '  when(): Date { return new Date(); }',
                "  label(): string { return 'a'; }",
                "  inferred() { return { sku: 'a', title: 'b' }; }",
                '}',
                '',
            ]),
            'tests/catalog.test.ts' => implode("\n", [
                "import { vi } from 'vitest';",
                "import { Catalog, type Item } from '../src/catalog';",
                'const catalog = new Catalog();',
                "vi.spyOn(catalog, 'find').mockReturnValue('A-1' as any);",
                "vi.spyOn(catalog, 'find').mockReturnValueOnce(7 as unknown as Item);",
                "vi.spyOn(catalog, 'box').mockReturnValue((true as any));",
                "vi.spyOn(catalog, 'load').mockResolvedValue(`A-1` as any);",
                "vi.spyOn(catalog, 'find').mockReturnValue(null as any);",
                "vi.spyOn(catalog, 'find').mockReturnValue(undefined as any);",
                "vi.spyOn(catalog, 'find').mockReturnValue({ sku: 'a', title: 'b' } as any);",
                "vi.spyOn(catalog, 'find').mockReturnValue([] as any);",
                "vi.spyOn(catalog, 'either').mockReturnValue(1 as any);",
                "vi.spyOn(catalog, 'maybe').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'raw').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'opaque').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'pick').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'wrap').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'when').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'label').mockReturnValue(1 as any);",
                "vi.spyOn(catalog, 'inferred').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'find').mockImplementation(() => 'a' as any);",
                '',
            ]),
        ]);
        $at = static fn(int $line): array => self::pin($doubles, 'tests/catalog.test.ts:' . $line);

        // The true twins: a string, a number, a boolean and a template literal.
        foreach ([4, 5, 6, 7] as $line) {
            assertSame([false, true], [$at($line)['assignable'], $at($line)['typed']], (string) $line);
        }
        // `null` and `undefined` stand for "nothing found"; an object or an array cast away is judged as before, never on declared types.
        foreach ([8, 9, 10, 11] as $line) {
            assertSame(false, $at($line)['typed'], (string) $line);
        }
        assertSame(true, $at(10)['assignable']);
        // A union with a primitive, any, unknown, a type parameter, a generic
        // instance, a type from outside the project, a primitive return and
        // an inferred return are not this check's to judge.
        foreach (range(12, 20) as $line) {
            assertSame(false, $at($line)['typed'] === true && $at($line)['assignable'] === false, (string) $line);
        }
    }

    /** GS-15 (7): a literal a call matcher lists is held to a primitive parameter type the project declares. */
    public function testAMatcherLiteralIsHeldToAPrimitiveParameterType(): void
    {
        $doubles = $this->doubles([
            'src/ledger.ts' => implode("\n", [
                'export enum Kind { A = 1, B = 2 }',
                "export type Code = 'usd' | 'gbp';",
                'export class Ledger {',
                '  post(amount: number, currency: string): boolean { return amount > 0 && currency.length === 3; }',
                '  big(total: bigint): void { void total; }',
                '  flag(on: boolean): void { void on; }',
                '  find(id: number, label?: string): void { void id; void label; }',
                '  log(first: string, ...rest: number[]): void { void first; void rest; }',
                '  pick<T>(value: T): void { void value; }',
                '  either(id: string | number): void { void id; }',
                '  when(at: Date): void { void at; }',
                '  kind(kind: Kind): void { void kind; }',
                '  code(currency: Code): void { void currency; }',
                '  upper(label: Uppercase<string>): void { void label; }',
                '}',
                '',
            ]),
            'tests/ledger.test.ts' => implode("\n", [
                "import { expect, it, vi } from 'vitest';",
                "import { Ledger } from '../src/ledger';",
                "it('calls', () => {",
                '  const ledger = new Ledger();',
                "  const post = vi.spyOn(ledger, 'post');",
                '  expect(post).toHaveBeenNthCalledWith(1, `eur`, true);',
                '  expect(post).toHaveBeenLastCalledWith(-1, 10n);',
                '  expect(post).toHaveBeenCalledWith(null, -x);',
                "  const big = vi.spyOn(ledger, 'big');",
                '  expect(big).toHaveBeenCalledWith(-10);',
                "  const flag = vi.spyOn(ledger, 'flag');",
                "  expect(flag).toHaveBeenCalledWith('yes');",
                "  const find = vi.spyOn(ledger, 'find');",
                "  expect(find).toHaveBeenCalledWith('7', 3);",
                "  const log = vi.spyOn(ledger, 'log');",
                "  expect(log).toHaveBeenCalledWith(1, 'a');",
                "  const pick = vi.spyOn(ledger, 'pick');",
                "  expect(pick).toHaveBeenCalledWith('a');",
                "  const either = vi.spyOn(ledger, 'either');",
                '  expect(either).toHaveBeenCalledWith(false);',
                "  const when = vi.spyOn(ledger, 'when');",
                "  expect(when).toHaveBeenCalledWith('2020');",
                "  const kind = vi.spyOn(ledger, 'kind');",
                "  expect(kind).toHaveBeenCalledWith('A');",
                "  const code = vi.spyOn(ledger, 'code');",
                "  expect(code).toHaveBeenCalledWith('eur');",
                "  const upper = vi.spyOn(ledger, 'upper');",
                "  expect(upper).toHaveBeenCalledWith('low');",
                '});',
                'const x = 1;',
                '',
            ]),
        ]);
        $refused = static function (int $line, int $index = 0) use ($doubles): array {
            $members = $doubles['tests/ledger.test.ts:' . $line]['members'] ?? null;
            assert(is_array($members) && is_array($members[0]) && is_array($members[0]['called_with']) && is_array($members[0]['called_with'][$index]), (string) $line);
            $items = $members[0]['called_with'][$index]['refused_arguments'] ?? [];
            assert(is_array($items));

            return array_map(static fn(mixed $item): string => is_array($item) ? sprintf('%d %s: %s = %s', $item['position'], $item['parameter'], $item['declared'], $item['argument']) : '', $items);
        };

        // Every literal kind, after the call number of `toHaveBeenNthCalledWith`.
        assertSame(['1 amount: number = `eur`', '2 currency: string = true'], $refused(5, 0));
        assertSame(['2 currency: string = 10n'], $refused(5, 1));
        // `null`, and a negated name, are no literals.
        assertSame([], $refused(5, 2));
        assertSame(['1 total: bigint = -10'], $refused(9));
        assertSame(['1 on: boolean = \'yes\''], $refused(11));
        // An optional parameter is judged too; a rest parameter ends the list.
        assertSame(["1 id: number = '7'", '2 label: string | undefined = 3'], $refused(13));
        assertSame(['1 first: string = 1'], $refused(15));
        // A type parameter is never judged; a union with no part of the literal's kind refuses it.
        assertSame([], $refused(17));
        assertSame(['1 id: string | number = false'], $refused(19));
        // An object type, an enum, a literal union written by name and a standard-library type are never judged.
        assertSame([], $refused(21));
        assertSame([], $refused(23));
        assertSame([], $refused(27));
    }
}
