// One question per session. Unrelated questions never start PHP or MCP.
import { createHash } from "node:crypto";
import { realpath, stat } from "node:fs/promises";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { cli } from "./probe-client.mjs";

const checkout = path.resolve(import.meta.dirname, "../..");
function callerChain(prompt) {
    if (typeof prompt !== "string" || prompt.length > 8192) return false;
    const q = prompt.toLowerCase().replace(/\s+/g, " ");
    // Restrict exclusions to search preferences. Instructions such as
    // "do not execute code" still allow read-only lookups.
    const nativeOnly =
        /\b(?:only (?:use )?(?:grep|rg|native)|(?:grep|rg|native(?: search)?) only)\b/;
    const excluded =
        /\b(?:don't|don’t|do not|avoid|without|skip|never|no|not)\b[^.!?;]{0,80}\b(?:knossos|mcp|graph|tools?|trace|tracing|callers?|hops?)\b/;
    if (nativeOnly.test(q) || excluded.test(q)) return false;
    return (
        /\b(?:two|2)[ -]hops? (?:callers? of|calls? to|caller (?:chain|tree) of)\b/.test(
            q,
        ) ||
        /\bcallers of (?:the )?callers of\b/.test(q) ||
        /\b(?:(?:who|what) calls|(?:functions|methods) (?:in [^.!?;]{1,60} )?(?:that )?(?:directly )?call)\b.{1,240}\b(?:(?:who|what) calls|calls to|callers of) (?:them|those (?:functions|methods|callers)|their callers)\b/.test(
            q,
        )
    );
}

async function currentIndex(root, dir) {
    const project = await realpath(root),
        dataDir = await realpath(dir);
    if (!(await stat(path.join(dataDir, "knossos.sqlite"))).isFile()) return;
    // Match ProjectScanService::projectIdOf exactly. A parent scan cannot
    // authorize a tool scoped to a nested checkout.
    const id =
        "project_" +
        createHash("sha256")
            .update(JSON.stringify(["root:" + project]))
            .digest("hex")
            .slice(0, 24);
    const { envelope: r } = await cli({ checkout, dataDir, timeoutMs: 2000 }, [
        "list-snapshots",
        project,
        "--limit=1",
        "--db=" + path.join(dataDir, "knossos.sqlite"),
    ]);
    const active = r.data?.snapshots?.[0];
    if (
        r.project_id !== id ||
        r.freshness?.state !== "fresh" ||
        !active?.active ||
        active.status !== "complete" ||
        !r.snapshot_id ||
        active.scan_id !== r.snapshot_id
    )
        return;
    return [
        checkout,
        project,
        id,
        dataDir,
        "",
        r.snapshot_id,
        "unknown",
        "trace_callers",
    ];
}

export async function selectServers(prompt, root, dir, probe = currentIndex) {
    const mcpServers = {};
    if (callerChain(prompt)) {
        const scope = await probe(root, dir).catch(() => null);
        if (scope)
            mcpServers.knossos = {
                command: process.execPath,
                args: [path.join(checkout, "tools/eval/bound.mjs"), ...scope],
            };
    }
    return { mcpServers };
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    const [, , root, dir = process.env.KNOSSOS_DATA_DIR] = process.argv;
    if (!root || !dir)
        throw Error("Supply a project root and Knossos data directory");
    process.stdin.setEncoding("utf8");
    let prompt = "";
    for await (const chunk of process.stdin)
        if (prompt.length <= 8192) prompt += chunk;
    process.stdout.write(
        JSON.stringify(await selectServers(prompt, root, dir)) + "\n",
    );
}
