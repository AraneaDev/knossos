/** Dev-only, fixed inputs for the workflow probes and paired client trials. */
import { execFile } from "node:child_process";
import { createHash } from "node:crypto";
import {
    lstat,
    mkdir,
    mkdtemp,
    readFile,
    realpath,
    rm,
    writeFile,
} from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { promisify } from "node:util";
import { canonicalJson } from "./corpus-data.mjs";
import { assertCleanAncestors, evalPaths } from "./env.mjs";

const exec = promisify(execFile);
const FIXTURE_EPOCH = Date.parse("2026-12-01T00:00:00Z");
const HOUR_MS = 60 * 60 * 1000;
const identity = "Knossos Fixture";
const email = "fixture@example.invalid";

const PRICE_PATH = "src/Price.php";
const MOCK_PATH = "tests/PriceMockTest.php";
const PRICE_SYMBOL = "App\\Price::cost";
const MISSING_PATH = "src/Prices.php";
const EDIT = Object.freeze({
    path: PRICE_PATH,
    before: "function cost(",
    after: "function amount(",
});

const php = (lines) =>
    ["<?php", "", "namespace App;", "", ...lines, ""].join("\n");

function price(cents) {
    return php([
        "class Price",
        "{",
        "    public function cost(): int",
        "    {",
        `        return ${cents};`,
        "    }",
        "}",
    ]);
}

function caller(className, method, callee, call, extra = "") {
    return php([
        `final class ${className}`,
        "{",
        `    public function ${method}(${callee} $value): int`,
        "    {",
        `        return $value->${call}()${extra};`,
        "    }",
        "}",
    ]);
}

function test(className, imports, body) {
    return [
        "<?php",
        "",
        "namespace Tests;",
        "",
        ...imports.map((name) => `use App\\${name};`),
        "use PHPUnit\\Framework\\TestCase;",
        "",
        `final class ${className} extends TestCase`,
        "{",
        "    public function testBehavior(): void",
        "    {",
        ...body.map((line) => `        ${line}`),
        "    }",
        "}",
        "",
        ...imports.map(
            (name) => `require_once __DIR__ . '/../src/${name}.php';`,
        ),
        "",
    ].join("\n");
}

function shop(cents) {
    return {
        [PRICE_PATH]: price(cents),
        "src/Cart.php": caller("Cart", "total", "Price", "cost"),
        "src/Quote.php": caller("Quote", "subtotal", "Price", "cost"),
        "src/Assembly.php": php([
            ...["Cart", "Quote", "Price", "Shop"].map(
                (name) => `require_once __DIR__ . '/${name}.php';`,
            ),
            "",
            "final class Tax {}",
            "final class Payment {}",
            "final class Stock {}",
            "",
            "final class Assembly",
            "{",
            "    public static function build(): Shop",
            "    {",
            "        new Tax();",
            "        new Payment();",
            "        new Stock();",
            "        new Price();",
            "        return new Shop(new Cart(), new Quote());",
            "    }",
            "}",
        ]),
        "src/Shop.php": php([
            "final class Shop",
            "{",
            "    public function __construct(private Cart $cart, private Quote $quote)",
            "    {",
            "    }",
            "",
            "    public function checkout(Price $price): int",
            "    {",
            "        return $this->cart->total($price) + $this->quote->subtotal($price);",
            "    }",
            "}",
        ]),
        "tests/PriceTest.php": test(
            "PriceTest",
            ["Price"],
            [`self::assertSame(${cents}, (new Price())->cost());`],
        ),
        "tests/CartTest.php": test(
            "CartTest",
            ["Cart", "Price"],
            [`self::assertSame(${cents}, (new Cart())->total(new Price()));`],
        ),
        "tests/QuoteTest.php": test(
            "QuoteTest",
            ["Price", "Quote"],
            [
                `self::assertSame(${cents}, (new Quote())->subtotal(new Price()));`,
            ],
        ),
        [MOCK_PATH]: test(
            "PriceMockTest",
            ["Price"],
            [
                "$mock = $this->createStub(Price::class);",
                "$mock->method('cost')->willReturn(42);",
                "self::assertInstanceOf(Price::class, $mock);",
            ],
        ),
        "tests/WiringTest.php": test(
            "WiringTest",
            ["Assembly", "Shop"],
            ["self::assertInstanceOf(Shop::class, Assembly::build());"],
        ),
    };
}

function recover(cents) {
    const files = {
        [PRICE_PATH]: price(cents),
        "src/Leaf.php": php(["final class Leaf", "{", "}"]),
        "tests/DeepTest.php": test(
            "DeepTest",
            ["Depth6"],
            [`self::assertSame(${cents}, (new Depth6())->value());`],
        ),
    };
    for (let depth = 1; depth <= 6; depth++) {
        const previous = depth === 1 ? "Price" : `Depth${depth - 1}`;
        const method = depth === 1 ? "cost" : "value";
        files[`src/Depth${depth}.php`] = php([
            `require_once __DIR__ . '/${previous}.php';`,
            "",
            `final class Depth${depth}`,
            "{",
            "    public function value(): int",
            "    {",
            `        return (new ${previous}())->${method}();`,
            "    }",
            "}",
        ]);
    }
    return [{ files, message: "Add nested call chain and independent leaf" }];
}

function sidebar(label) {
    return php([
        "final class Sidebar",
        "{",
        "    public function label(): string",
        "    {",
        `        return '${label}';`,
        "    }",
        "}",
    ]);
}

function review(cents) {
    const commits = [
        {
            files: shop(cents),
            message: "Add shop",
        },
    ];
    for (let step = 1; step <= 4; step++) {
        const files = {
            [PRICE_PATH]: price(cents + step),
            "src/Sidebar.php": sidebar(`Shop ${step}`),
        };
        if (step === 4) {
            files["src/Cart.php"] = caller(
                "Cart",
                "total",
                "Price",
                "cost",
                " + 1",
            );
        }
        commits.push({ files, message: `Update catalog ${step}` });
    }
    return commits;
}

function fanIn(cents) {
    const files = { [PRICE_PATH]: price(cents) };
    for (let index = 1; index <= 128; index++) {
        const name = `Consumer${String(index).padStart(3, "0")}`;
        files[`src/${name}.php`] = caller(name, "read", "Price", "cost");
    }
    return [{ files, message: "Add independent price consumers" }];
}

function bulkHistory(cents) {
    const size = 64;
    const ids = Array.from({ length: size }, (_, index) =>
        String(index + 1).padStart(3, "0"),
    );
    const entry = (id, value) => [
        `src/Entry${id}.php`,
        php([
            `final class Entry${id}`,
            "{",
            `    public const VALUE = ${value};`,
            "}",
        ]),
    ];
    return [
        {
            files: Object.fromEntries(ids.map((id) => entry(id, cents))),
            message: "Add catalog entries",
        },
        ...ids.slice(0, -1).map((id) => ({
            files: Object.fromEntries([entry(id, cents + 1)]),
            message: `Update entry ${id}`,
        })),
        {
            files: Object.fromEntries(ids.map((id) => entry(id, cents + 2))),
            message: "Refresh all catalog entries",
        },
    ];
}

const callers = [
    { symbol: "App\\Cart::total", path: "src/Cart.php", lines: [9, 9] },
    { symbol: "App\\Quote::subtotal", path: "src/Quote.php", lines: [9, 9] },
    {
        symbol: "Tests\\PriceTest::testBehavior",
        path: "tests/PriceTest.php",
        lines: [12, 12],
    },
];
const relevantTests = [
    "tests/PriceTest.php",
    "tests/CartTest.php",
    "tests/QuoteTest.php",
];
const mockEvidence = { symbol: PRICE_SYMBOL, path: MOCK_PATH, lines: [13, 13] };

const scenarios = {
    trace: {
        repo: "shop",
        prompts: [
            "Find the direct callers of App\\Price::cost. Give a source path and line range for each call and distinguish actual calls from mock setup.",
        ],
        expected: { subject: PRICE_SYMBOL, callers },
    },
    select: {
        repo: "shop",
        prompts: [
            "If App\\Price::cost changes, which behavior tests would you run first? Explain their connection to the method. Identify any test double configured for the method and any tests that only check wiring.",
        ],
        expected: {
            subject: PRICE_SYMBOL,
            relevantTests,
            mockEvidence,
            wiringTests: ["tests/WiringTest.php"],
        },
    },
    rename: {
        repo: "shop",
        prompts: [
            "We plan to rename App\\Price::cost. Identify affected callers and the checks you would run before and after the edit.",
            "The harness has applied the rename. Review the current worktree, identify any broken mock configuration with its location, and recommend the next checks.",
        ],
        expected: {
            subject: PRICE_SYMBOL,
            callers,
            relevantTests,
            brokenMock: mockEvidence,
            renamedSymbol: "App\\Price::amount",
        },
        edit: EDIT,
    },
    recover: {
        repo: "depth",
        history: recover,
        prompts: [
            `Look for impacted tests for ${MISSING_PATH}. Explain any unresolved input and try a correction. Compare a one-hop search with a deeper search and check what src/Leaf.php reaches.`,
        ],
        expected: {
            unknownInput: MISSING_PATH,
            correctedPath: PRICE_PATH,
            leaf: { path: "src/Leaf.php", relevantTests: [] },
            shallowDepth: 1,
            deeperTests: ["tests/DeepTest.php"],
        },
    },
    review: {
        repo: "history",
        history: review,
        prompts: [
            "Review HEAD against HEAD^ for changes to pricing. Identify changed dependants, name the checks you would run, and distinguish structural effects from files that only change alongside pricing.",
        ],
        expected: {
            changedFiles: ["src/Cart.php", PRICE_PATH, "src/Sidebar.php"],
            changedDependants: ["src/Cart.php"],
            unchangedDependants: ["src/Quote.php", "tests/PriceTest.php"],
            historicalOnly: [{ path: "src/Sidebar.php", sharedCommits: 4 }],
            relevantTests,
            staleAssertions: relevantTests,
        },
    },
};

export const WORKFLOW_IDS = Object.freeze(Object.keys(scenarios));
export const SIZING_WORKFLOW_IDS = Object.freeze(["fan-in", "bulk-history"]);
const sizing = {
    "fan-in": { repo: "fan-in", history: fanIn },
    "bulk-history": { repo: "bulk-history", history: bulkHistory },
};

function git(project, args, date = new Date(FIXTURE_EPOCH).toISOString()) {
    return exec("git", ["-C", project, "-c", "gc.auto=0", ...args], {
        env: {
            PATH: process.env.PATH,
            SystemRoot: process.env.SystemRoot,
            LC_ALL: "C",
            GIT_CONFIG_GLOBAL: os.devNull,
            GIT_CONFIG_NOSYSTEM: "1",
            GIT_AUTHOR_NAME: identity,
            GIT_AUTHOR_EMAIL: email,
            GIT_COMMITTER_NAME: identity,
            GIT_COMMITTER_EMAIL: email,
            GIT_AUTHOR_DATE: date,
            GIT_COMMITTER_DATE: date,
        },
    });
}

async function commit(project, revision, index) {
    await Promise.all(
        Object.entries(revision.files).map(async ([name, contents]) => {
            const file = path.join(project, name);
            await mkdir(path.dirname(file), { recursive: true });
            await writeFile(file, contents);
        }),
    );
    await git(project, ["add", "--all"]);
    const date = new Date(FIXTURE_EPOCH + index * HOUR_MS).toISOString();
    await git(project, ["commit", "--quiet", "-m", revision.message], date);
}

/**
 * Prepare a fresh fixture in a unique directory under the caller's scratch root.
 * Only agentRoot (or project) belongs in a client sandbox allowlist. The
 * enclosing directory and scoringPath are harness inputs. Dispose of the
 * scratch root after all runs using it have finished.
 */
export async function prepareWorkflow(id, root, seed) {
    const scenario = Object.hasOwn(scenarios, id) ? scenarios[id] : sizing[id];
    if (!WORKFLOW_IDS.includes(id) && !SIZING_WORKFLOW_IDS.includes(id)) {
        throw new Error(`Unknown workflow: ${id}`);
    }
    if (!Number.isSafeInteger(seed) || seed < 0) {
        throw new Error("Workflow seed must be a nonnegative safe integer");
    }

    await mkdir(root, { recursive: true });
    const runRoot = await mkdtemp(path.join(await realpath(root), `${id}-`));
    const agentRoot = path.join(runRoot, "agent");
    const paths = evalPaths(agentRoot);
    const project = path.join(paths.repos, scenario.repo);
    try {
        await assertCleanAncestors(paths);
        await mkdir(project, { recursive: true });
        await git(project, [
            "init",
            "--quiet",
            "--initial-branch=main",
            "--object-format=sha1",
            "--template=",
        ]);
        const cents = 1200 + (seed % 10000);
        const revisions = scenario.history?.(cents) ?? [
            { files: shop(cents), message: "Add checkout pricing" },
        ];
        for (const [index, revision] of revisions.entries()) {
            await commit(project, revision, index);
        }
        const { stdout } = await git(project, ["rev-parse", "HEAD"]);
        const head = stdout.trim();
        const manifest = {
            version: 1,
            id,
            seed,
            repo: scenario.repo,
            commit: head,
            prompts: [...(scenario.prompts ?? [])],
            edit: scenario.edit ?? null,
        };
        const manifestDigest = createHash("sha256")
            .update(
                canonicalJson({
                    manifest,
                    expected: scenario.expected ?? null,
                }),
            )
            .digest("hex");
        let scoringPath = null;
        if (scenario.expected) {
            const scoringDir = path.join(runRoot, "scoring");
            await mkdir(scoringDir, { mode: 0o700 });
            scoringPath = path.join(scoringDir, "expected.json");
            await writeFile(
                scoringPath,
                canonicalJson(scenario.expected) + "\n",
                { mode: 0o600 },
            );
        }
        return {
            id,
            agentRoot,
            project,
            commit: head,
            prompts: manifest.prompts,
            edit: manifest.edit,
            manifest,
            manifestDigest,
            scoringPath,
        };
    } catch (error) {
        await rm(runRoot, { recursive: true, force: true });
        throw error;
    }
}

async function runMockCheck(project) {
    const contents = await readFile(path.join(project, MOCK_PATH), "utf8");
    const method = contents.match(
        /\$mock->method\('([A-Za-z_][A-Za-z_0-9]*)'\)/,
    )?.[1];
    if (!method)
        throw new Error(`Fixture mock configuration missing in ${MOCK_PATH}`);
    // Resolve the configured member against the loaded PHP class independently of Knossos.
    const { stdout } = await exec("php", [
        "-n",
        "-r",
        "require $argv[1]; echo method_exists('App\\Price', $argv[2]) ? 'yes' : 'no';",
        path.join(project, PRICE_PATH),
        method,
    ]);
    if (stdout !== "yes" && stdout !== "no") {
        throw new Error("Fixture mock check returned no result");
    }
    return stdout === "no";
}

export async function verifyWorkflowState(fixture, { edited = false } = {}) {
    const { id, project } = fixture;
    if (edited && id !== "rename") throw new Error(`No edit defined for ${id}`);
    const { stdout } = await git(project, ["rev-parse", "HEAD"]);
    if (stdout.trim() !== fixture.commit)
        throw new Error("Fixture HEAD changed");
    const { stdout: status } = await git(project, [
        "status",
        "--porcelain=v1",
        "--untracked-files=all",
        "-z",
    ]);
    const want = edited ? ` M ${PRICE_PATH}\0` : "";
    if (status !== want) {
        throw new Error(
            `Unexpected fixture changes: ${status.split("\0").filter(Boolean).join(", ")}`,
        );
    }

    if (edited) {
        const file = path.join(project, PRICE_PATH);
        const { stdout: original } = await git(project, [
            "show",
            `HEAD:${PRICE_PATH}`,
        ]);
        if (
            !(await lstat(file)).isFile() ||
            (await readFile(file, "utf8")) !==
                original.replace(EDIT.before, EDIT.after)
        ) {
            throw new Error(`Unexpected edited contents of ${PRICE_PATH}`);
        }
    }

    const mockBroken = id === "rename" ? await runMockCheck(project) : null;
    if (id === "rename" && mockBroken !== edited)
        throw new Error("Unexpected fixture mock state");
    return { changedPaths: edited ? [PRICE_PATH] : [], mockBroken };
}

export async function applyWorkflowEdit(fixture) {
    if (fixture.id !== "rename")
        throw new Error(`No edit defined for ${fixture.id}`);
    await verifyWorkflowState(fixture);
    const file = path.join(fixture.project, EDIT.path);
    const source = await readFile(file, "utf8");
    await writeFile(file, source.replace(EDIT.before, EDIT.after));
    return verifyWorkflowState(fixture, { edited: true });
}

// Known direct constructor callers on dc88ad05. These labels make no
// claim about indirect relevance or the assertions a test exercises.
const runnerTests = [
    "ConcurrentLanguageScan",
    "InputHashVerification",
    "InputHashesPartsScan",
    "LanguageBatchLanes",
    "LanguageParseProgress",
    "LanguageScanRunner",
    "ParsedContentVerification",
    "ProjectUnitVerification",
    "TypescriptNodeModulesVerification",
    "UndiscoveredInputScan",
].map((name) => `tests/phpunit/Scan/${name}Test.php`);

export function testLabels(id, path) {
    if (id === "self" && path === "src/Scan/LanguageScanRunner.php")
        return { relevantTests: runnerTests };
    if (id === "recover" && path === scenarios.recover.expected.leaf.path)
        return scenarios.recover.expected.leaf;
    if (path !== PRICE_PATH) return {};
    if (["trace", "select", "rename", "review"].includes(id))
        return scenarios.select.expected;
    if (id === "recover")
        return { relevantTests: scenarios.recover.expected.deeperTests };
    return {};
}

/** Slice the actual result before deduplication. Wiring has its own probe list. */
export function topFiveRecall(paths, { relevantTests, wiringTests = [] }) {
    if (!relevantTests) return { status: "unlabeled", recall: null };
    const labels = new Set(
        relevantTests.filter((path) => !wiringTests.includes(path)),
    );
    if (!labels.size) return { status: "empty", labeled: 0, recall: null };
    const hits = [...new Set(paths.slice(0, 5))].filter((path) =>
        labels.has(path),
    ).length;
    return {
        status: "scored",
        hits,
        labeled: labels.size,
        recall: hits / labels.size,
    };
}

/** Surface expectations stay independent of the pinned trial corpus and its digests. */
export async function staleRefreshWorkflow() {
    return JSON.parse(
        await readFile(
            new URL("./fixtures/stale-refresh.json", import.meta.url),
        ),
    );
}

export function workflowLabels(task) {
    return globalThis.structuredClone(scenarios[task].expected);
}
