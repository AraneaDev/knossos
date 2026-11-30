import { afterEach, describe, expect, it } from "vitest";
import fs from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";

import { TypeScriptScanner } from "../scanner.js";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

// A process a file starts runs a file of the project: the code naming it
// launches that file, whichever language the file is in.

const created = [];

afterEach(() => {
    while (created.length > 0) {
        fs.rmSync(created.pop(), { recursive: true, force: true });
    }
});

function launched(source) {
    const root = fs.realpathSync(
        fs.mkdtempSync(join(tmpdir(), "knossos-ts-launches-")),
    );
    created.push(root);
    fs.mkdirSync(dirname(join(root, "src/runner.js")), { recursive: true });
    fs.writeFileSync(join(root, "src/runner.js"), source);
    const contributions = [];
    new TypeScriptScanner().scan(
        { limits: SCAN_LIMITS, root, files: ["src/runner.js"] },
        (c) => contributions.push(c),
    );
    return contributions
        .flatMap((c) => c.edges)
        .filter((e) => e.kind === "launches");
}

describe("launches", () => {
    it("are read from the argv a process is started with", () => {
        const edges = launched(
            [
                'import { spawn, execFile, fork } from "node:child_process";',
                'import path from "node:path";',
                "export function start(root) {",
                '    spawn(process.execPath, ["--expose-gc", path.join(root, "workers/run.js")]);',
                '    execFile("python3", ["-I", "tools/run.py"]);',
                '    fork(path.join(__dirname, "child.js"));',
                '    const argv = [`${root}/bin/tool`, "--quiet"];',
                '    spawn("node", ["--version"]);',
                '    const labels = ["--flag", "not/an/argv.txt"];',
                "}",
                "",
            ].join("\n"),
        );
        expect(
            edges.map((e) => [e.source, e.target, e.confidence]).sort(),
        ).toEqual([
            [
                "ts:function:src/runner.js#start",
                "ts:launched_file:bin/tool",
                "probable",
            ],
            [
                "ts:function:src/runner.js#start",
                "ts:launched_file:child.js",
                "probable",
            ],
            [
                "ts:function:src/runner.js#start",
                "ts:launched_file:tools/run.py",
                "probable",
            ],
            [
                "ts:function:src/runner.js#start",
                "ts:launched_file:workers/run.js",
                "probable",
            ],
        ]);
        expect(edges.every((e) => e.attributes.speculative === true)).toBe(
            true,
        );
    });
});

describe("const resolution is limited to starter arguments", () => {
    it("resolves consts only where a starter takes them", () => {
        const edges = launched(
            [
                'import { execFile, spawn } from "node:child_process";',
                'import path from "node:path";',
                "const ROOT = process.cwd();",
                'const DOC = path.join(ROOT, "docs/x.md");',
                'const PROGRAM = path.join(ROOT, "tools", "prog.php");',
                'const HELPER = path.join(ROOT, "tools", "helper.php");',
                'const ARG = "tools/arg.js";',
                'const list = [DOC, "y"];',
                "export function go() {",
                '    spawn(PROGRAM, [ARG, "-q"]);',
                "    execFile(HELPER, []);",
                "}",
                "",
            ].join("\n"),
        );
        expect(edges.map((e) => e.target).sort()).toEqual([
            "ts:launched_file:tools/helper.php",
            "ts:launched_file:tools/prog.php",
        ]);
    });
});

describe("launches through starters, consts and prefixes", () => {
    it("follow promisified starters, const-held programs and argv prefixes", () => {
        const edges = launched(
            [
                'import { execFile, spawn } from "node:child_process";',
                'import path from "node:path";',
                'import util, { promisify } from "node:util";',
                "const REPO = process.cwd();",
                "const run = promisify(execFile);",
                "const start = util.promisify(spawn);",
                "const wait = promisify(setTimeout);",
                'const HELPER = path.join(REPO, "tools", "eval", "annotations.php");',
                'const SCRIPT = "tools/s.mjs";',
                'let LATER = path.join(REPO, "tools", "later.php");',
                "let runLater = promisify(execFile);",
                'const box = { program: path.join(REPO, "tools", "boxed.php"), run };',
                "export async function go(dynamic) {",
                '    spawn(dynamic, ["node", "tools/v.js"]);',
                '    await run(HELPER, ["export"]);',
                '    start("node", [SCRIPT]);',
                '    execFile("env", ["A=1", "node", "tools/x.mjs"]);',
                '    spawn("env", ["-i", "A=1", "B=2", "timeout", "5", "nice", "php", "tools/t.php"]);',
                '    const argv = ["nohup", "env", "C=3", "node", "tools/u.mjs"];',
                '    wait(HELPER, ["x"]);',
                "    run(LATER, []);",
                '    runLater(path.join(REPO, "tools", "direct.php"), []);',
                "    run(box.program, []);",
                '    box.run(path.join(REPO, "tools", "boxrun.php"), []);',
                '    execFile("env", []);',
                '    const bare = ["env"];',
                "}",
                "function shadowed(HELPER) {",
                "    run(HELPER, []);",
                "}",
                "",
            ].join("\n"),
        );
        expect(
            edges
                .map((e) => [e.source, e.target, e.attributes.suffix === true])
                .sort(),
        ).toEqual([
            [
                "ts:function:src/runner.js#go",
                "ts:launched_file:tools/eval/annotations.php",
                true,
            ],
            [
                "ts:function:src/runner.js#go",
                "ts:launched_file:tools/s.mjs",
                false,
            ],
            [
                "ts:function:src/runner.js#go",
                "ts:launched_file:tools/t.php",
                false,
            ],
            [
                "ts:function:src/runner.js#go",
                "ts:launched_file:tools/u.mjs",
                false,
            ],
            [
                "ts:function:src/runner.js#go",
                "ts:launched_file:tools/v.js",
                false,
            ],
            [
                "ts:function:src/runner.js#go",
                "ts:launched_file:tools/x.mjs",
                false,
            ],
        ]);
    });
});
