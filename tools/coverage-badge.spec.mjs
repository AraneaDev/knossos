import { spawnSync } from "node:child_process";
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import os from "node:os";
import path from "node:path";
import { fileURLToPath, URL } from "node:url";

import { afterEach, beforeEach, describe, expect, it } from "vitest";

const script = fileURLToPath(new URL("./coverage-badge.mjs", import.meta.url));

let root;

function put(relative, value) {
    const full = path.join(root, relative);
    mkdirSync(path.dirname(full), { recursive: true });
    writeFileSync(
        full,
        typeof value === "string" ? value : JSON.stringify(value),
    );
}

/** Writes the four summaries, each with the same counts unless overridden. */
function summaries({ covered = 80, total = 100, php, js, python, rust } = {}) {
    put(
        "coverage/php/summary.json",
        php ?? { lines: { covered, valid: total } },
    );
    put(
        "coverage/js/coverage-summary.json",
        js ?? { total: { lines: { covered, total } } },
    );
    put(
        "coverage/python/coverage.json",
        python ?? { totals: { covered_lines: covered, num_statements: total } },
    );
    put(
        "coverage/rust/coverage.json",
        rust ?? { data: [{ totals: { lines: { covered, count: total } } }] },
    );
}

function run() {
    const result = spawnSync(process.execPath, [script], {
        cwd: root,
        encoding: "utf8",
    });

    return { status: result.status, out: result.stdout, err: result.stderr };
}

beforeEach(() => {
    root = mkdtempSync(path.join(os.tmpdir(), "knossos-stale-badge-"));
});

afterEach(() => {
    rmSync(root, { recursive: true, force: true });
});

describe("coverage-badge", () => {
    it("writes a shields endpoint with the summed percentage", () => {
        summaries({
            php: { lines: { covered: 90, valid: 100 } },
            js: { total: { lines: { covered: 50, total: 100 } } },
            python: { totals: { covered_lines: 10, num_statements: 100 } },
            rust: {
                data: [{ totals: { lines: { covered: 10, count: 100 } } }],
            },
        });

        const { status, out } = run();

        expect(status).toBe(0);
        expect(JSON.parse(out)).toEqual({
            schemaVersion: 1,
            label: "coverage",
            message: "40%",
            color: "red",
        });
    });

    it("rounds to one decimal", () => {
        summaries({
            php: { lines: { covered: 1, valid: 3 } },
            js: { total: { lines: { covered: 0, total: 0 } } },
            python: { totals: { covered_lines: 0, num_statements: 0 } },
            rust: { data: [{ totals: { lines: { covered: 0, count: 0 } } }] },
        });

        expect(JSON.parse(run().out).message).toBe("33.3%");
    });

    it.each([
        [95, "brightgreen"],
        [90, "brightgreen"],
        [85, "green"],
        [80, "green"],
        [75, "yellowgreen"],
        [70, "yellowgreen"],
        [65, "yellow"],
        [60, "yellow"],
        [55, "orange"],
        [50, "orange"],
        [49, "red"],
    ])("colours %i%% %s", (covered, colour) => {
        summaries({ covered });

        const { status, out } = run();

        expect(status).toBe(0);
        expect(JSON.parse(out)).toMatchObject({
            message: `${covered}%`,
            color: colour,
        });
    });

    it("refuses a missing summary and says which", () => {
        summaries();
        rmSync(path.join(root, "coverage/rust/coverage.json"));

        const { status, out, err } = run();

        expect(status).toBe(1);
        expect(out).toBe("");
        expect(err).toContain("cannot read");
        expect(err).toContain("coverage/rust/coverage.json");
        expect(err).toContain("Run tools/coverage first");
    });

    it("refuses a summary that is not JSON", () => {
        summaries();
        put("coverage/php/summary.json", "not json");

        const { status, err } = run();

        expect(status).toBe(1);
        expect(err).toContain("coverage/php/summary.json");
    });

    it("refuses a summary without usable line counts", () => {
        summaries({ python: { totals: {} } });

        const { status, err } = run();

        expect(status).toBe(1);
        expect(err).toContain("python summary has no usable line counts");
    });

    it("refuses when no language has a measurable line", () => {
        summaries({ covered: 0, total: 0 });

        const { status, err } = run();

        expect(status).toBe(1);
        expect(err).toContain("no measurable lines");
    });
});
