import {
    mkdir,
    mkdtemp,
    readdir,
    readFile,
    rm,
    writeFile,
} from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { runCleanups } from "./session.mjs";
import { copyNotes, stageGraph, throwawayWorktree } from "./worktree.mjs";

/** A fake git that records each call and answers rev-parse and merge-base with the given commits. */
const fakeGit = ({ head = "headsha", fork = "forksha" } = {}) => {
    const calls = [];
    const runGit = async (_dir, ...args) => {
        calls.push(args.join(" "));
        if (args[0] === "rev-parse") return head;
        if (args[0] === "merge-base") return fork;
        return "";
    };
    return { calls, runGit };
};

describe("throwawayWorktree's commit", () => {
    it("is HEAD unless a ref is given, and that ref when one is", async () => {
        const root = await mkdtemp(path.join(os.tmpdir(), "tree-ref-"));
        try {
            for (const [options, ref] of [
                [{}, "HEAD"],
                [{ ref: "origin/topic" }, "origin/topic"],
            ]) {
                const { calls, runGit } = fakeGit();
                const home = path.join(root, ref.replace("/", "-"));
                await throwawayWorktree(root, { home, runGit, ...options });
                expect(calls[0]).toBe(
                    `worktree add --detach ${path.join(home, "knossos")} ${ref}`,
                );
            }
        } finally {
            await runCleanups();
            await rm(root, { recursive: true, force: true });
        }
    });
});

describe("stageGraph with a base", () => {
    it("refuses a checkout that has not left the default branch, before it scans anything", async () => {
        const root = await mkdtemp(path.join(os.tmpdir(), "stage-base-"));
        const source = path.join(root, "real");
        await mkdir(source);
        const scans = [];
        const { calls, runGit } = fakeGit({ head: "same", fork: "same" });
        try {
            await expect(
                stageGraph("/w/knossos", {
                    source,
                    realDataDir: source,
                    tmpRoot: root,
                    base: true,
                    copyNotes: async () => {},
                    runScan: async (args) => void scans.push(args),
                    runGit,
                }),
            ).rejects.toThrow(/--ref=<a branch ahead of the default branch>/);
            expect(scans).toEqual([]);
            expect(calls.some((c) => c.startsWith("checkout"))).toBe(false);
        } finally {
            await runCleanups();
            await rm(root, { recursive: true, force: true });
        }
    });
});

describe("copyNotes", () => {
    it("copies every note of one project onto another in the stage's database, keeping any the target has", async () => {
        const { DatabaseSync } = await import("node:sqlite");
        const root = await mkdtemp(path.join(os.tmpdir(), "notes-"));
        try {
            const file = path.join(root, "knossos.sqlite");
            const db = new DatabaseSync(file);
            db.exec(
                "CREATE TABLE projects (id TEXT PRIMARY KEY, root_realpath TEXT)",
            );
            db.exec(
                "CREATE TABLE annotations (project_id TEXT, canonical_name TEXT, kind TEXT, value TEXT, author TEXT, created_at TEXT, updated_at TEXT, basis_json TEXT, PRIMARY KEY (project_id, canonical_name, kind, author))",
            );
            db.exec(
                "INSERT INTO projects VALUES ('p-real', '" +
                    root +
                    "'), ('p-copy', '" +
                    path.join(root, "copy") +
                    "')",
            );
            db.exec(
                "INSERT INTO annotations VALUES ('p-real', 'App\\A', 'note', 'About A.', 'model', 't0', 't1', '[]'), ('p-real', 'App\\B', 'note', 'Mine.', 'user', 't0', 't1', NULL), ('p-copy', 'App\\A', 'note', 'Kept.', 'model', 't2', 't3', '[]')",
            );
            db.close();
            await copyNotes(root, root, path.join(root, "copy"));
            const after = new DatabaseSync(file, { readOnly: true });
            const rows = after
                .prepare(
                    "SELECT canonical_name, author, value FROM annotations WHERE project_id = 'p-copy' ORDER BY canonical_name",
                )
                .all()
                .map((r) => [r.canonical_name, r.author, r.value]);
            after.close();
            expect(rows).toEqual([
                ["App\\A", "model", "Kept."],
                ["App\\B", "user", "Mine."],
            ]);
        } finally {
            await rm(root, { recursive: true, force: true });
        }
    });

    it("takes the notes from another graph without writing to it, older columns and all", async () => {
        const { DatabaseSync } = await import("node:sqlite");
        const root = await mkdtemp(path.join(os.tmpdir(), "notes-"));
        try {
            const graph = async (name, id, columns) => {
                await mkdir(path.join(root, name));
                const db = new DatabaseSync(
                    path.join(root, name, "knossos.sqlite"),
                );
                db.exec(
                    `CREATE TABLE projects (id TEXT, root_realpath TEXT); CREATE TABLE annotations (${columns}); INSERT INTO projects VALUES ('${id}', '${path.join(root, id)}')`,
                );
                return db;
            };
            const real = await graph("real", "mine", "project_id, value");
            real.exec("INSERT INTO annotations VALUES ('mine', 'About A.')");
            real.close();
            (await graph("stage", "copy", "project_id, value, added")).close();
            const before = await readFile(
                path.join(root, "real", "knossos.sqlite"),
            );
            await copyNotes(
                path.join(root, "stage"),
                path.join(root, "mine"),
                path.join(root, "copy"),
                path.join(root, "real"),
            );
            const after = new DatabaseSync(
                path.join(root, "stage", "knossos.sqlite"),
                { readOnly: true },
            );
            const rows = after.prepare("SELECT * FROM annotations").all();
            after.close();
            expect(rows.map((r) => ({ ...r }))).toEqual([
                { project_id: "copy", value: "About A.", added: null },
            ]);
            expect(
                await readFile(path.join(root, "real", "knossos.sqlite")),
            ).toEqual(before);
        } finally {
            await rm(root, { recursive: true, force: true });
        }
    });
});

describe("stageGraph", () => {
    it("scans the worktree into a stage of its own, never the real data dir", async () => {
        const root = await mkdtemp(path.join(os.tmpdir(), "stage-"));
        const source = path.join(root, "real");
        await mkdir(source);
        await writeFile(path.join(source, "roots.json"), '{"roots":["/a"]}');
        const scans = [];
        const refreshes = [];
        const gits = [];
        const copied = [];
        try {
            const stage = await stageGraph("/w/knossos", {
                source,
                realDataDir: source,
                tmpRoot: root,
                base: true,
                notesFrom: "/home/me/knossos",
                historyPause: 0,
                copyNotes: async (...args) => void copied.push(args),
                runScan: async (args, options) => {
                    if (args[0] === "history-refresh") {
                        refreshes.push(options.env.KNOSSOS_DATA_DIR);
                        return {
                            stdout: `{"status":"${refreshes.length < 3 ? "busy" : "current"}"}`,
                        };
                    }
                    scans.push({ args, env: options.env });
                },
                runGit: async (_dir, ...args) => {
                    gits.push(args.join(" "));
                    return args[0] === "rev-parse"
                        ? "headsha"
                        : args[0] === "merge-base"
                          ? "forksha"
                          : "";
                },
            });
            expect(path.dirname(stage)).toBe(root);
            // The base, HEAD, and HEAD again once the notes are in: a note on a file no worker scans makes that file a component only in a scan.
            expect(scans).toHaveLength(3);
            // Read on until the history is whole.
            expect(refreshes).toEqual([stage, stage, stage]);
            // After the scans the worktree is a project, and the checkout's notes are copied onto it, in the stage only.
            expect(copied).toEqual([
                [stage, "/home/me/knossos", "/w/knossos", source],
            ]);
            for (const scan of scans) {
                expect(scan.args).toEqual([
                    "scan",
                    "/w/knossos",
                    "--snapshot-retention=5",
                ]);
                expect(scan.env.KNOSSOS_DATA_DIR).toBe(stage);
                expect(scan.env.KNOSSOS_ROOTS_FILE).toBe(
                    path.join(stage, "roots.json"),
                );
            }
            expect(gits).toEqual([
                "rev-parse HEAD",
                "symbolic-ref --short refs/remotes/origin/HEAD",
                "merge-base HEAD main",
                "checkout --quiet --detach forksha",
                "checkout --quiet --detach headsha",
            ]);
            expect(
                JSON.parse(
                    await readFile(path.join(stage, "roots.json"), "utf8"),
                ).roots,
            ).toEqual(["/w/knossos"]);
            expect(
                await readFile(path.join(source, "roots.json"), "utf8"),
            ).toBe('{"roots":["/a"]}');
        } finally {
            await runCleanups();
            await rm(root, { recursive: true, force: true });
        }
    });
    it("refuses a stage inside the real data dir before it makes anything", async () => {
        const root = await mkdtemp(path.join(os.tmpdir(), "stage-"));
        let scanned = false;
        try {
            await expect(
                stageGraph("/w/knossos", {
                    source: root,
                    realDataDir: root,
                    tmpRoot: root,
                    runScan: async () => {
                        scanned = true;
                    },
                }),
            ).rejects.toThrow(/real data dir/);
            expect(scanned).toBe(false);
            expect(await readdir(root)).toEqual([]);
        } finally {
            await rm(root, { recursive: true, force: true });
        }
    });
});
