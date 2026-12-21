/**
 * Dev-only. Loads and validates the eval corpus: the pinned repos and the
 * questions asked about them, each with a hand-verified answer key.
 */
import { constants } from "node:fs";
import { createHash } from "node:crypto";
import {
    cp,
    copyFile,
    lstat,
    mkdir,
    mkdtemp,
    open,
    readdir,
    readFile,
    readlink,
    realpath,
    rm,
} from "node:fs/promises";
import path from "node:path";
import { Buffer } from "node:buffer";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
import { validateKeys } from "./corpus-keys.mjs";

export const CATEGORIES = [
    "callers",
    "impact",
    "location",
    "flow",
    "dependents",
];
/** How hard a task is meant to be; a task without one is `easy`. */
export const TIERS = ["easy", "hard"];

/** A task's tier, `easy` when the file names none. */
export const tierOf = (task) => task.tier ?? "easy";

export const LANGUAGES = ["php", "typescript", "python", "rust"];
const UNITS = ["symbol", "file"];
const NAME = /^[a-z0-9-]+$/;

export function validateRepo(name, repo) {
    const errors = [];
    const fail = (m) => errors.push(`repo ${name}: ${m}`);
    if (!NAME.test(name))
        fail("name must be lower-case letters, digits and dashes");
    if (typeof repo.url !== "string" || repo.url === "")
        fail("url is required");
    if (!/^[0-9a-f]{40}$/.test(repo.commit ?? ""))
        fail("commit must be a full 40-character SHA");
    if (!LANGUAGES.includes(repo.language))
        fail(`language must be one of ${LANGUAGES.join(", ")}`);
    return errors;
}

const DAY_MS = 24 * 60 * 60 * 1000;

/** True when `value` is a real calendar date written YYYY-MM-DD. */
function isCalendarDate(value) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
    const date = new Date(`${value}T00:00:00Z`);
    return (
        !Number.isNaN(date.getTime()) && date.toISOString().startsWith(value)
    );
}

export function validateTask(task, repos, now = new Date()) {
    const errors = [];
    const fail = (m) => errors.push(`task ${task.id ?? "(no id)"}: ${m}`);
    if (!NAME.test(task.id ?? ""))
        fail("id must be lower-case letters, digits and dashes");
    if (!Object.hasOwn(repos, task.repo ?? ""))
        fail(`unknown repo ${task.repo}`);
    if (task.kind !== "question")
        fail(`kind ${task.kind} is not supported yet, only question`);
    if (!CATEGORIES.includes(task.category))
        fail(`category must be one of ${CATEGORIES.join(", ")}`);
    if (task.tier !== undefined && !TIERS.includes(task.tier))
        fail(`tier must be one of ${TIERS.join(", ")}`);
    for (const field of ["subject", "prompt"]) {
        if (typeof task[field] !== "string" || task[field].trim() === "")
            fail(`${field} is required`);
    }
    if (!UNITS.includes(task.answer?.unit))
        fail("answer.unit must be symbol or file");
    const excludes = task.answer?.excludesSubjectFile;
    if (excludes !== undefined && typeof excludes !== "boolean")
        fail("answer.excludesSubjectFile must be true or false");
    if (excludes === true && task.answer?.unit !== "file")
        fail("answer.excludesSubjectFile only applies to file answers");
    const expected = task.answer?.expected;
    if (
        !Array.isArray(expected) ||
        expected.length === 0 ||
        expected.some((e) => typeof e !== "string" || e === "")
    ) {
        fail("answer.expected must be a non-empty list of strings");
    }
    if (typeof task.verified !== "string" || !isCalendarDate(task.verified)) {
        fail("verified must be a real calendar date written YYYY-MM-DD");
    } else if (
        // One day of slack so a verifier ahead of UTC is not rejected.
        Date.parse(`${task.verified}T00:00:00Z`) >
        now.getTime() + DAY_MS
    ) {
        fail("verified must not be in the future");
    }
    return errors;
}

const isObject = (value) =>
    typeof value === "object" && value !== null && !Array.isArray(value);

/** Reads one JSON file, recording a problem in `errors` instead of throwing. */
async function readJson(file, errors) {
    try {
        return JSON.parse(await readFile(file, "utf8"));
    } catch (error) {
        errors.push(`${file}: ${error.message}`);
        return undefined;
    }
}

export async function loadCorpus(dir) {
    const errors = [];
    const reposFile = path.join(dir, "repos.json");
    const parsed = await readJson(reposFile, errors);
    let repos = {};
    if (parsed !== undefined) {
        if (isObject(parsed?.repos)) repos = parsed.repos;
        else errors.push(`${reposFile}: must hold a "repos" object`);
    }
    for (const [name, repo] of Object.entries(repos)) {
        if (isObject(repo)) errors.push(...validateRepo(name, repo));
        else errors.push(`repo ${name}: must be an object`);
    }
    const tasks = [];
    const tasksDir = path.join(dir, "tasks");
    let repoDirs = [];
    try {
        repoDirs = (await readdir(tasksDir, { withFileTypes: true }))
            .filter((e) => e.isDirectory())
            .map((e) => e.name)
            .sort();
    } catch (error) {
        errors.push(`${tasksDir}: ${error.message}`);
    }
    for (const repoDir of repoDirs) {
        let files = [];
        try {
            files = (await readdir(path.join(tasksDir, repoDir)))
                .filter((f) => f.endsWith(".json"))
                .sort();
        } catch (error) {
            errors.push(`${path.join(tasksDir, repoDir)}: ${error.message}`);
        }
        for (const file of files) {
            const where = path.join(tasksDir, repoDir, file);
            const task = await readJson(where, errors);
            if (task === undefined) continue;
            if (!isObject(task)) {
                errors.push(`${where}: a task must be a JSON object`);
                continue;
            }
            errors.push(...validateTask(task, repos));
            if (task.repo !== repoDir)
                errors.push(
                    `task ${task.id}: lies under tasks/${repoDir} but names repo ${task.repo}`,
                );
            if (`${task.id}.json` !== file)
                errors.push(
                    `task ${task.id}: file ${repoDir}/${file} must be named ${task.id}.json`,
                );
            tasks.push(task);
        }
    }
    const seen = new Set();
    for (const t of tasks) {
        if (seen.has(t.id)) errors.push(`task ${t.id}: duplicate id`);
        seen.add(t.id);
    }
    if (errors.length > 0)
        throw new Error(`invalid corpus ${dir}:\n${errors.join("\n")}`);
    return { repos, tasks };
}

/** JSON with object keys sorted recursively, so key order never changes a hash. */
export function canonicalJson(value) {
    if (Array.isArray(value)) return `[${value.map(canonicalJson).join(",")}]`;
    if (isObject(value)) {
        const keys = Object.keys(value).sort(compareCodePoints);
        return `{${keys
            .filter((k) => value[k] !== undefined)
            .map((k) => `${JSON.stringify(k)}:${canonicalJson(value[k])}`)
            .join(",")}}`;
    }
    return JSON.stringify(value) ?? "null";
}

/** Locale-independent string order by Unicode code point (not by UTF-16 code unit). */
export function compareCodePoints(a, b) {
    const left = Array.from(a, (c) => c.codePointAt(0));
    const right = Array.from(b, (c) => c.codePointAt(0));
    const n = Math.min(left.length, right.length);
    for (let i = 0; i < n; i += 1) {
        if (left[i] !== right[i]) return left[i] < right[i] ? -1 : 1;
    }
    return left.length - right.length;
}

/** The hash scheme `start` writes into meta as `corpusHashVersion`. */
export const CORPUS_HASH_VERSION = 2;

/** A fingerprint of everything a run's results depend on: the repos and every task, order-independent. */
export function corpusHash({ repos, tasks }) {
    const sorted = [...tasks].sort((a, b) => compareCodePoints(a.id, b.id));
    return createHash("sha256")
        .update(canonicalJson({ repos, tasks: sorted }))
        .digest("hex");
}

/**
 * The scheme runs used before `corpusHashVersion` existed: locale order and
 * insertion-order JSON. Tasks are hashed without `answer.excludesSubjectFile`,
 * which those runs never saw, so they still verify against their corpus.
 */
export function legacyCorpusHash({ repos, tasks }) {
    const strip = (t) => {
        if (!isObject(t.answer) || !("excludesSubjectFile" in t.answer))
            return t;
        const answer = { ...t.answer };
        delete answer.excludesSubjectFile;
        return { ...t, answer };
    };
    const sorted = tasks.map(strip).sort((a, b) => a.id.localeCompare(b.id));
    return createHash("sha256")
        .update(JSON.stringify({ repos, tasks: sorted }))
        .digest("hex");
}

/**
 * The part of a corpus a run planned: its repos and the tasks it named, in
 * corpus order. A run is checked against this, not the whole corpus, so a
 * task added later leaves every earlier run open. A run that planned every
 * task, as all runs before tiers did, hashes exactly as it did then.
 */
export function plannedCorpus({ repos, tasks }, taskIds) {
    const ids = new Set(taskIds);
    return { repos, tasks: tasks.filter((t) => ids.has(t.id)) };
}

/** The corpus hash in the scheme a run's meta was written with. */
export function corpusHashFor(corpus, meta) {
    return (meta.corpusHashVersion ?? 1) >= 2
        ? corpusHash(corpus)
        : legacyCorpusHash(corpus);
}

const runFile = promisify(execFile);
const nonblank = (value) =>
    typeof value === "string" && value.trim().length > 0;
const labels = (value) => Array.isArray(value) && value.every(nonblank);

/** Run Git locally without inherited repository overrides, hooks or lazy fetch. */
export async function localGit(dir, ...args) {
    const { stdout } = await runFile(
        "git",
        [
            "--no-optional-locks",
            "--no-replace-objects",
            "-c",
            "core.fsmonitor=false",
            "-c",
            "core.hooksPath=/dev/null",
            "-C",
            dir,
            ...args,
        ],
        {
            env: {
                PATH: process.env.PATH,
                GIT_CONFIG_GLOBAL: "/dev/null",
                GIT_CONFIG_NOSYSTEM: "1",
                GIT_ALLOW_PROTOCOL: "",
                GIT_NO_LAZY_FETCH: "1",
            },
            maxBuffer: 64 * 1024 * 1024,
        },
    );
    return stdout;
}

/** Require a specific, authorized target, including an independently pinned replay base. */
function checkTarget(target) {
    if (!isObject(target) || !nonblank(target.id) || !NAME.test(target.id))
        throw Error("invalid target id");
    if (!nonblank(target.path) || !path.isAbsolute(target.path))
        throw Error("invalid target path");
    for (const field of ["commit", "parent"])
        if (!nonblank(target[field]) || !/^[a-f0-9]{40}$/.test(target[field]))
            throw Error("invalid " + field);
    if (target.parent === target.commit)
        throw Error("parent must precede commit");
    for (const field of ["size", "layout", "permission"])
        if (!nonblank(target[field])) throw Error("invalid " + field);
    for (const field of ["languages", "features"])
        if (!labels(target[field]) || !target[field].length)
            throw Error("invalid " + field);
    if (!Number.isSafeInteger(target.historyDepth) || target.historyDepth < 1)
        throw Error("invalid historyDepth");
}

/** Reject links leading out of the scan, including links into repository metadata. */
async function checkLink(dir, file) {
    const link = await readlink(file);
    const resolved = path.relative(dir, await realpath(file));
    if (
        path.isAbsolute(link) ||
        !resolved ||
        resolved.split(path.sep).some((p) => p === ".." || p === ".git")
    )
        throw Error("unsafe symlink");
    return link;
}

/** Rehash actual bytes as Git blobs independently of filters, index flags and stat caches. */
async function checkWorktree(dir, entries, relative = "") {
    const dirty = () => {
        throw Error("dirty snapshot worktree");
    };
    for (const entry of await readdir(path.join(dir, relative), {
        withFileTypes: true,
    })) {
        if (!relative && entry.name === ".git") continue;
        const name = path.join(relative, entry.name);
        if (entry.isDirectory()) {
            await checkWorktree(dir, entries, name);
            continue;
        }
        if (!entries.has(name)) dirty();
        const file = path.join(dir, name);
        const hash = createHash("sha1");
        let mode;
        if (entry.isSymbolicLink()) {
            const link = await checkLink(dir, file);
            hash.update("blob " + Buffer.byteLength(link) + "\0" + link);
            mode = "120000";
        } else if (entry.isFile()) {
            const bytes = await readFile(file);
            hash.update("blob " + bytes.length + "\0").update(bytes);
            mode = (await lstat(file)).mode & 0o100 ? "100755" : "100644";
        } else dirty();
        if (entries.get(name) !== mode + " " + hash.digest("hex")) dirty();
        entries.delete(name);
    }
    if (!relative && entries.size) dirty();
}

/** Compare HEAD, tree, stage-zero index and all files, including ignored extras. */
async function inspect(dir, commit) {
    if (!(await lstat(path.join(dir, ".git"))).isDirectory())
        throw Error("standalone Git snapshot required");
    const git = (...args) => localGit(dir, ...args);
    if ((await git("rev-parse", "HEAD")).trim() !== commit)
        throw Error("HEAD differs from pin");
    const tree = (await git("rev-parse", commit + "^{tree}")).trim();
    const entries = new Map();
    for (const record of (await git("ls-tree", "-rz", tree)).split("\0")) {
        if (!record) continue;
        const i = record.indexOf("\t");
        const [mode, type, oid] = record.slice(0, i).split(" ");
        if (type !== "blob") throw Error("unsupported snapshot entry");
        entries.set(record.slice(i + 1), mode + " " + oid);
    }
    const index = (await git("ls-files", "--stage", "-z")).split("\0");
    index.pop();
    if (
        index.length !== entries.size ||
        index.some((record) => {
            const i = record.indexOf("\t");
            return (
                record.slice(0, i) !== entries.get(record.slice(i + 1)) + " 0"
            );
        })
    )
        throw Error("dirty snapshot index");
    await checkWorktree(dir, entries);
    return tree;
}

/** Validate a clean local snapshot and require the base within available history. */
async function sourceTree({ path: dir, commit, parent }) {
    const tree = await inspect(dir, commit);
    if ((await localGit(dir, "cat-file", "-t", parent)).trim() !== "commit")
        throw Error("parent must be a commit");
    await localGit(dir, "merge-base", "--is-ancestor", parent, commit).catch(
        (error) => {
            if (error.code === 1)
                throw Error("parent is outside pinned history");
            throw error;
        },
    );
    return tree;
}

/** Read private metadata, retaining optional evidence references for the local runner. */
export async function loadPrivateCorpus(file) {
    const manifest = JSON.parse(await readFile(file, "utf8"));
    if (
        !Array.isArray(manifest?.targets) ||
        !manifest.targets.length ||
        !labels(manifest.gaps)
    )
        throw Error("expected targets and gaps");
    const ids = new Set();
    const paths = new Set();
    const commits = new Set();
    for (const target of manifest.targets) {
        checkTarget(target);
        target.path = await realpath(target.path);
        if (
            ids.has(target.id) ||
            paths.has(target.path) ||
            commits.has(target.commit)
        )
            throw Error("duplicate target");
        ids.add(target.id);
        paths.add(target.path);
        commits.add(target.commit);
        await sourceTree(target);
    }
    return manifest;
}

/** Ignore absent optional metadata only. */
function missing(error) {
    if (error.code !== "ENOENT") throw error;
}

/** Copy independent objects and shallow boundary only. Never reuse hooks, config or refs. */
async function copyHistory(source, checkout) {
    await mkdir(checkout);
    await localGit(checkout, "init", "--quiet", "--template=");
    const objects = path.join(source, ".git", "objects");
    await cp(objects, path.join(checkout, ".git", "objects"), {
        recursive: true,
        filter: async (file) => {
            const stat = await lstat(file);
            if (
                (!stat.isDirectory() && !stat.isFile()) ||
                path.basename(file) === "alternates"
            )
                throw Error("nonlocal object store");
            return true;
        },
    });
    const shallow = path.join(source, ".git", "shallow");
    const stat = await lstat(shallow).catch(missing);
    if (stat) {
        if (!stat.isFile()) throw Error("invalid shallow boundary");
        await copyFile(shallow, path.join(checkout, ".git", "shallow"));
    }
}

/** Require a private output or scratch directory outside source control. */
export async function outsideGit(scratchDir) {
    const scratch = await realpath(scratchDir);
    for (let dir = scratch; ; dir = path.dirname(dir)) {
        const meta = path.join(dir, ".git");
        const stat = await lstat(meta).catch(missing);
        if (
            stat &&
            (!stat.isDirectory() ||
                (await lstat(path.join(meta, "HEAD")).catch(missing)))
        )
            throw Error("scratch must be outside Git");
        if (dir === path.dirname(dir)) break;
    }
    return scratch;
}

/** Run one scan on a fresh checkout and data directory. Verify both trees even on failure. */
export async function withSnapshot(
    target,
    scratchDir,
    run,
    { incremental = false } = {},
) {
    checkTarget(target);
    const source = { ...target, path: await realpath(target.path) };
    const pinned = await sourceTree(source);
    const scratch = await outsideGit(scratchDir);
    // The analyzer derives project and symbol IDs from the canonical checkout path.
    // Exclusive creation reserves it. A collision never enters cleanup.
    const root = path.join(scratch, ".knossos-replay-" + target.id);
    await mkdir(root, { mode: 0o700 });
    const held = await open(root, constants.O_DIRECTORY | constants.O_NOFOLLOW);
    const checkOwnership = async () => {
        const owned = await held.stat({ bigint: true });
        const current = await lstat(root, { bigint: true }).catch(missing);
        if (
            !current?.isDirectory() ||
            current.dev !== owned.dev ||
            current.ino !== owned.ino
        )
            throw Error("snapshot directory ownership changed");
    };
    const checkout = path.join(root, "checkout");
    try {
        const dataRoot = await mkdtemp(path.join(root, "data-"));
        await copyHistory(source.path, checkout);
        let commit = incremental ? source.parent : source.commit;
        let tree;
        const switchTo = async (pin) => {
            await localGit(checkout, "checkout", "--quiet", "--detach", pin);
            tree = await inspect(checkout, pin);
            commit = pin;
        };
        const verify = async () => {
            await checkOwnership();
            if (
                (await inspect(source.path, source.commit)) !== pinned ||
                (await inspect(checkout, commit)) !== tree
            )
                throw Error("snapshot tree changed");
        };
        const advance = async () => {
            if (commit !== source.parent) throw Error("already at tip");
            await verify();
            await switchTo(source.commit);
        };
        await switchTo(commit);
        try {
            return await run({
                checkout,
                dataRoot,
                get tree() {
                    return tree;
                },
                verify,
                advance,
            });
        } finally {
            await verify();
        }
    } finally {
        try {
            await checkOwnership();
            await rm(root, { recursive: true });
        } finally {
            await held.close();
        }
    }
}

/** Load a byte-pinned answer key beside a previously validated private manifest. */
export async function loadPrivateKeys(file, manifest) {
    const { keys, targets } = manifest;
    if (
        !nonblank(keys?.path) ||
        !nonblank(keys.sha256) ||
        !/^[a-f0-9]{64}$/.test(keys.sha256)
    )
        throw Error("invalid key path or hash");
    const bytes = await readFile(path.resolve(path.dirname(file), keys.path));
    if (createHash("sha256").update(bytes).digest("hex") !== keys.sha256)
        throw Error("answer key hash mismatch");
    const data = JSON.parse(bytes.toString("utf8"));
    await validateKeys(data, targets, localGit);
    return data;
}

if (import.meta.main) {
    void import("./corpus-replay.mjs").then(({ main }) => main());
}

/** Logical file sizes after shutdown. Cache pages are a subset of SQLite storage. */
export async function storageBytes(dir) {
    let sqliteBytes = 0,
        pageStoreBytes = 0,
        totalBytes = 0;
    for (const name of await readdir(dir, { recursive: true })) {
        const info = await lstat(path.join(dir, name));
        if (!info.isFile()) continue;
        totalBytes += info.size;
        if (/\.sqlite(?:-(?:wal|shm|journal))?$/.test(name))
            sqliteBytes += info.size;
        if (/\.pages\.sqlite(?:-(?:wal|shm|journal))?$/.test(name))
            pageStoreBytes += info.size;
    }
    return { sqliteBytes, pageStoreBytes, totalBytes };
}
