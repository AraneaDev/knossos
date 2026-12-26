import { mkdtemp, readFile, rm } from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { afterEach, beforeEach, expect, test } from "vitest";
import { withPlanted } from "./plant.mjs";

let worktree;
let calls;
let steps;

beforeEach(async () => {
    worktree = await mkdtemp(path.join(os.tmpdir(), "knossos-plant-"));
    calls = [];
    steps = {
        reset: async () => void calls.push("reset"),
        scan: async (_, stage) => void calls.push(`scan ${stage}`),
    };
});

afterEach(() => rm(worktree, { recursive: true, force: true }));

test("a shot with files of its own finds them scanned, and the next shot does not", async () => {
    const taken = await withPlanted(
        { worktree, stage: "graph" },
        { "src/Invoice/Invoice.php": "<?php\n" },
        async () => {
            calls.push("shoot");
            return readFile(
                path.join(worktree, "src/Invoice/Invoice.php"),
                "utf8",
            );
        },
        steps,
    );
    expect(taken).toBe("<?php\n");
    expect(calls).toEqual([
        "reset",
        "scan graph",
        "shoot",
        "reset",
        "scan graph",
    ]);
});

test("a planted shot that fails still leaves the project as it was", async () => {
    await expect(
        withPlanted(
            { worktree, stage: "graph" },
            { "a.php": "" },
            () => Promise.reject(new Error("no card")),
            steps,
        ),
    ).rejects.toThrow("no card");
    expect(calls).toEqual(["reset", "scan graph", "reset", "scan graph"]);
});

test("a shot without files of its own scans nothing again", async () => {
    await withPlanted({ worktree, stage: "graph" }, undefined, () => 1, steps);
    expect(calls).toEqual(["reset"]);
});
