// Diagnostic stdio client for an already scanned, isolated workflow fixture.
// The only authority for the project and snapshot is the parent harness.
import { Buffer } from "node:buffer";
import { appendFileSync, writeFileSync } from "node:fs";
import { createInterface } from "node:readline";
import { fileURLToPath } from "node:url";
import { traceCallers } from "./dependency-trace.mjs";
import { resolveSymbol } from "./corpus-query.mjs";
import { wholeRows } from "./rows.mjs";
import { connect, legacy } from "./probe-client.mjs";

export const tool = {
    name: "inspect_change",
    description:
        "Use symbol with caller_depth 2 for callers across two hops. Prefer native search for simple lookups and direct imports. Check partial results in source. Optional declaration disambiguates names. PHP doubles for Class::method. Affected tests for relative files.",
    inputSchema: {
        type: "object",
        additionalProperties: false,
        properties: {
            caller_depth: { type: "integer", enum: [1, 2] },
            declaration: {
                type: "object",
                properties: {
                    path: { type: "string" },
                    line: { type: "integer", minimum: 1 },
                },
                required: ["path", "line"],
                additionalProperties: false,
            },
            symbol: { type: "string", minLength: 1 },
            files: {
                type: "array",
                items: { type: "string" },
                maxItems: 50,
                minItems: 1,
            },
            max_depth: { type: "integer", minimum: 1, maximum: 12 },
        },
    },
};

function validFile(file) {
    return (
        typeof file === "string" &&
        file.length <= 1024 &&
        !/[\\:\0]/.test(file) &&
        file.split("/").every((x) => x && x !== ".." && x !== ".")
    );
}
function check(args) {
    if (
        !args ||
        typeof args !== "object" ||
        Array.isArray(args) ||
        Object.keys(args).some(
            (k) => !Object.hasOwn(tool.inputSchema.properties, k),
        )
    )
        throw Error("Invalid arguments");
    const { symbol, files, declaration, max_depth = 12 } = args;
    if (
        args.caller_depth !== undefined &&
        (!symbol ||
            ![1, 2].includes(args.caller_depth) ||
            (args.caller_depth === 2 && files !== undefined))
    )
        throw Error("Invalid caller depth");
    if (
        declaration !== undefined &&
        (!symbol ||
            !validFile(declaration?.path) ||
            !Number.isSafeInteger(declaration.line) ||
            declaration.line < 1 ||
            Object.keys(declaration).length !== 2)
    )
        throw Error("Invalid declaration");
    if (
        (symbol === undefined && files === undefined) ||
        (symbol !== undefined &&
            (typeof symbol !== "string" ||
                !symbol.trim() ||
                symbol.length > 512)) ||
        (files !== undefined &&
            (!Array.isArray(files) ||
                !files.length ||
                files.length > 50 ||
                !files.every(validFile))) ||
        !Number.isInteger(max_depth) ||
        max_depth < 1 ||
        max_depth > 12
    )
        throw Error("Invalid query");
}

export async function inspect(
    args,
    { project, snapshot, leftOut, callerFile },
    call,
) {
    check(args);
    if (callerFile !== undefined && !validFile(callerFile))
        throw Error("Invalid caller file");
    if (!project || !snapshot) throw Error("Missing scope");
    const { symbol, max_depth = 12 } = args;
    let { files } = args;
    const result = { project_id: project, snapshot_id: snapshot };
    const warnings = new Set();
    let prior = 0;
    async function request(name, options) {
        prior++;
        const r = await call(name, {
            ...options,
            project_id: project,
            refresh_if_stale: false,
        });
        if (
            r?.project_id !== project ||
            r.snapshot_id !== snapshot ||
            r.freshness?.state !== "fresh" ||
            !r.answer?.state ||
            !r.data ||
            r.error
        )
            throw Error("Unverified graph");
        return r;
    }
    async function query(key, name, options) {
        const r = await request(name, options);
        const part = { state: r.answer.state };
        result[key] = part;
        if (r.answer.state !== "complete") {
            part.reasons = r.answer.reasons;
            part.summary = r.summary;
        }
        const skipped = Object.entries(r.presentation ?? {}).filter(
            ([, p]) => p.more,
        );
        if (skipped.length)
            part.omitted = Object.fromEntries(
                skipped.map(([k, p]) => [k, p.found - p.shown]),
            );
        for (const w of r.warnings ?? []) warnings.add(w);
        return wholeRows(r.data);
    }
    if (symbol) {
        const resolved = args.declaration
            ? await resolveSymbol(
                  { name: symbol, ...args.declaration },
                  (name, options) =>
                      request(name, { ...options, response_profile: "full" }),
              )
            : { symbol };
        if (!resolved.symbol) {
            result.callers = {
                state: "inconclusive",
                reasons: [resolved.status],
            };
        } else if (args.caller_depth === 2) {
            result.callers = await traceCallers(
                resolved.symbol,
                {
                    prior,
                    callerFile,
                    leftOut,
                    rootId: args.declaration ? resolved.symbol : undefined,
                },
                request,
            );
        } else {
            const u = await query("callers", "list_usages", {
                symbol: resolved.symbol,
                edge_kinds: ["calls"],
                response_profile: "full",
            });
            if (u.usages)
                result.callers.usages = u.usages.map(
                    ({
                        path,
                        start_line,
                        end_line,
                        kind,
                        source,
                        confidence,
                        test,
                    }) => ({
                        path,
                        start_line,
                        end_line,
                        kind,
                        source,
                        confidence,
                        test,
                    }),
                );
            else result.callers.candidates = u.candidates;
        }
        // Only type names are valid test-double targets. A plain function
        // or a Rust module path must not invalidate useful caller evidence.
        if (
            args.caller_depth !== 2 &&
            resolved.symbol &&
            (!args.declaration || args.declaration.path.endsWith(".php")) &&
            (symbol.includes("\\") || /^[A-Z][A-Za-z0-9_]*::/.test(symbol))
        ) {
            const owner = symbol.split("::")[0];
            try {
                const m = await query("mocks", "verify_test_doubles", {
                    symbol: owner,
                });
                result.mocks.doubles = m.doubles;
                result.mocks.owner = owner;
                if (!files && validFile(m.resolved?.file))
                    files = [m.resolved.file];
            } catch (error) {
                if (error.code !== "KNOSSOS_INVALID_ARGUMENT") throw error;
                result.mocks = {
                    owner,
                    state: "inconclusive",
                    reasons: ["unresolved_type"],
                };
            }
        }
    }
    if (files) {
        const t = await query("tests", "test_impact", { files, max_depth });
        const sites = (rows) =>
            rows?.map(({ path, distance, path_confidence, reason_code }) => ({
                path,
                distance,
                path_confidence,
                reason_code,
            }));
        Object.assign(result.tests, {
            max_depth,
            changed_files: t.changed_files,
            unresolved_files: t.unresolved_files,
            test_files: sites(t.test_files),
            test_files_via_wiring: sites(t.test_files_via_wiring),
        });
    } else if (result.mocks) warnings.add("Supply files for test impact.");
    if (warnings.size) result.warnings = [...warnings];
    return result;
}

// Group identical row layouts only when this saves wire bytes. Preserve
// ordering and repeated locations, including multiple calls on one line.
export function present(body) {
    const view = globalThis.structuredClone(body);
    for (const [section, key] of [
        [view.callers, "usages"],
        [view.callers, "leads"],
        [view.tests, "test_files"],
        [view.tests, "test_files_via_wiring"],
    ]) {
        const entries = section?.[key];
        if (!entries || entries.length < 2) continue;
        const columns = Object.keys(entries[0]);
        if (
            !entries.every(
                (row) =>
                    Object.keys(row).length === columns.length &&
                    columns.every(
                        (k) => Object.hasOwn(row, k) && row[k] !== undefined,
                    ),
            )
        )
            continue;
        const table = {
            columns,
            rows: entries.map((row) => columns.map((k) => row[k])),
        };
        if (
            Buffer.byteLength(JSON.stringify(table)) <
            Buffer.byteLength(JSON.stringify(entries))
        )
            section[key] = table;
    }
    return view;
}

async function serve([
    checkout,
    projectRoot,
    project,
    dataDir,
    receipt,
    snapshot,
    coverage,
    mode,
]) {
    const traceOnly = mode === "trace_callers";
    const active = traceOnly
        ? {
              name: "trace_callers",
              description:
                  "Find functions calling a symbol and all callers of those functions across files in one lookup. Returns both hops with paths and line numbers. Check partial results in source.",
              inputSchema: {
                  type: "object",
                  additionalProperties: false,
                  required: ["symbol"],
                  properties: {
                      caller_file: {
                          type: "string",
                          description:
                              "Restrict both hops to this repository-relative file.",
                      },
                      symbol: tool.inputSchema.properties.symbol,
                      declaration: tool.inputSchema.properties.declaration,
                  },
              },
          }
        : tool;
    const ctx = {
        checkout,
        project: projectRoot,
        dataDir,
        transport: legacy,
        timeoutMs: 15000,
    };
    await connect(ctx, "stdio", async ({ request, discovery }) => {
        if (discovery.serverInfo?.name !== "knossos")
            throw Error("Unexpected upstream");
        let seq = 0;
        const lines = createInterface({ input: process.stdin });
        for await (const line of lines) {
            const { id, method, params } = JSON.parse(line);
            if (id === undefined) continue;
            const reply = { jsonrpc: "2.0", id };
            try {
                if (method === "initialize") {
                    reply.result = {
                        protocolVersion: legacy,
                        capabilities: { tools: {} },
                        serverInfo: discovery.serverInfo,
                        instructions: traceOnly
                            ? "Use trace_callers for two-hop dependency questions. Use native search for simple lookups."
                            : "The scanned project is already selected. Use inspect_change directly. Results are static evidence only.",
                    };
                    if (receipt)
                        writeFileSync(receipt, discovery.serverInfo.version);
                } else if (method === "ping") reply.result = {};
                else if (method === "tools/list")
                    reply.result = { tools: [active] };
                else if (
                    method === "tools/call" &&
                    params?.name === active.name
                ) {
                    let before = 0;
                    const start = seq;
                    if (
                        traceOnly &&
                        Object.keys(params.arguments).some(
                            (k) =>
                                !Object.hasOwn(
                                    active.inputSchema.properties,
                                    k,
                                ),
                        )
                    )
                        throw Error("Invalid trace arguments");
                    const evidence = await inspect(
                        traceOnly
                            ? {
                                  symbol: params.arguments.symbol,
                                  declaration: params.arguments.declaration,
                                  caller_depth: 2,
                              }
                            : params.arguments,
                        {
                            project,
                            snapshot,
                            callerFile: traceOnly
                                ? params.arguments.caller_file
                                : undefined,
                            leftOut:
                                coverage === undefined || coverage === "unknown"
                                    ? undefined
                                    : Number(coverage),
                        },
                        async (name, args) => {
                            const r = (
                                await request(++seq, "tools/call", {
                                    name,
                                    arguments: args,
                                })
                            ).result;
                            before += Buffer.byteLength(r.content[0].text);
                            return r.structuredContent;
                        },
                    );
                    const body = present(evidence);
                    // An interactive trace has no benchmark receipt. The client
                    // already knows the scope and needs only one copy of the answer.
                    const compact = traceOnly && !receipt;
                    const text = JSON.stringify(compact ? body.callers : body);
                    if (receipt)
                        appendFileSync(
                            receipt + ".sizes",
                            JSON.stringify({
                                name: active.name,
                                before,
                                after: Buffer.byteLength(text),
                                queries: seq - start,
                            }) + "\n",
                            { mode: 0o600 },
                        );
                    reply.result = {
                        content: [{ type: "text", text }],
                        ...(!compact && { structuredContent: body }),
                    };
                } else
                    reply.error = {
                        code: -32601,
                        message: "Outside trial scope",
                    };
            } catch {
                reply.error = {
                    code: -32602,
                    message: "Invalid request or unverified graph evidence",
                };
            }
            process.stdout.write(JSON.stringify(reply) + "\n");
        }
    });
}
if (process.argv[1] === fileURLToPath(import.meta.url))
    await serve(process.argv.slice(2));
