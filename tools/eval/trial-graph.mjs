// A stdio boundary for the workflow trials. Filtering discovery alone cannot
// prevent a client from calling a hidden tool or refreshing a stale graph.
import { spawn } from "node:child_process";
import { compact } from "./compact-view.mjs";
import { Buffer } from "node:buffer";
import { isDeepStrictEqual } from "node:util";
import { appendFileSync, writeFileSync } from "node:fs";
import path from "node:path";
import { createInterface } from "node:readline";
import { fileURLToPath } from "node:url";

export const GRAPH_TOOLS = [
    "list_projects",
    "find_component",
    "inspect_component",
    "list_usages",
    "file_context",
    "change_impact",
    "changed_files_impact",
    "test_impact",
    "audit_tests",
    "verify_test_doubles",
    "review_diff",
    "explain_flow",
    "impact_analysis",
];

export function restrict(message, project) {
    if (
        [
            "initialize",
            "notifications/initialized",
            "notifications/cancelled",
            "ping",
            "tools/list",
        ].includes(message.method)
    )
        return message;
    if (message.method !== "tools/call") return null;
    const { name, arguments: args = {} } = message.params ?? {};
    if (!GRAPH_TOOLS.includes(name)) return null;
    if (name === "list_projects") {
        if (
            Object.hasOwn(args, "project_id") ||
            Object.hasOwn(args, "refresh_if_stale")
        )
            return null;
        return message;
    }
    if (args.project_id !== project) return null;
    return {
        ...message,
        params: { name, arguments: { ...args, refresh_if_stale: false } },
    };
}

// Exclusively enabled by a separate diagnostic runner. A normal trial keeps
// the original content, discovery and receipt unchanged.
export function experimentReply(mode, name, result) {
    if (
        mode !== "compact" ||
        result?.isError ||
        !result?.structuredContent ||
        result.content?.length !== 1 ||
        result.content[0]?.type !== "text"
    )
        return result;
    const original = result.structuredContent;
    let text;
    try {
        text = JSON.parse(result.content[0].text);
    } catch {
        return result;
    }
    if (!isDeepStrictEqual(original, text)) return result;
    const view = compact(name, original);
    if (view === original) return result;
    return {
        ...result,
        structuredContent: view,
        content: [{ ...result.content[0], text: JSON.stringify(view) }],
    };
}

function serve([checkout, root, project, data, receipt, mode]) {
    const pending = new Map();
    const measure = mode === "compact" || mode === "default";
    const server = spawn(
        path.join(checkout, "tools/mcp-serve"),
        ["--allow-root=" + root],
        {
            cwd: checkout,
            env: {
                PATH: process.env.PATH,
                HOME: data,
                KNOSSOS_DATA_DIR: data,
                KNOSSOS_NO_WARM: "1",
                GIT_CONFIG_NOSYSTEM: "1",
                GIT_CONFIG_GLOBAL: "/dev/null",
            },
            stdio: ["pipe", "pipe", "ignore"],
        },
    );
    const send = (stream, msg) => stream.write(JSON.stringify(msg) + "\n");
    const client = createInterface({ input: process.stdin });
    client.on("line", (line) => {
        const msg = JSON.parse(line);
        const request = restrict(msg, project);
        if (
            measure &&
            request?.method === "tools/call" &&
            request.id !== undefined
        )
            pending.set(request.id, request.params.name);
        if (request) send(server.stdin, request);
        else if (msg.id !== undefined)
            send(process.stdout, {
                jsonrpc: "2.0",
                id: msg.id,
                error: { code: -32601, message: "Outside trial scope" },
            });
    });
    client.on("close", () => server.stdin.end());
    server.on("close", () => process.exit(0));
    createInterface({ input: server.stdout }).on("line", (line) => {
        const msg = JSON.parse(line);
        const info =
            msg.result?.serverInfo ??
            msg.result?._meta?.["io.modelcontextprotocol/serverInfo"];
        if (info?.name === "knossos" && typeof info.version === "string")
            writeFileSync(receipt, info.version);
        if (msg.result?.tools) {
            msg.result.tools = msg.result.tools.filter((tool) =>
                GRAPH_TOOLS.includes(tool.name),
            );
            for (const tool of msg.result.tools)
                delete tool.inputSchema.properties.refresh_if_stale;
        }
        if (pending.has(msg.id)) {
            const name = pending.get(msg.id);
            pending.delete(msg.id);
            const bytes = () =>
                Buffer.byteLength(msg.result?.content?.[0]?.text ?? "");
            const before = bytes();
            if (msg.result)
                msg.result = experimentReply(mode, name, msg.result);
            // Only a tool from the allowlist and aggregate sizes. Never save payloads.
            appendFileSync(
                receipt + ".sizes",
                JSON.stringify({ name, before, after: bytes() }) + "\n",
                { mode: 0o600 },
            );
        }
        send(process.stdout, msg);
    });
}

if (process.argv[1] === fileURLToPath(import.meta.url))
    serve(process.argv.slice(2));
