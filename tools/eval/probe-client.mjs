import assert from "node:assert/strict";
import { Buffer } from "node:buffer";
import { spawn } from "node:child_process";
import { randomBytes } from "node:crypto";
import { writeFile } from "node:fs/promises";
import path from "node:path";
import { createInterface } from "node:readline";
import { setTimeout as delay } from "node:timers/promises";
export const legacy = "2025-11-25";
export const current = "2026-07-28";

async function bounded(operation, ms, work) {
    let timer;
    try {
        return await Promise.race([
            work(),
            new Promise((_, reject) => {
                timer = setTimeout(
                    () =>
                        reject(
                            new Error(`${operation} timed out after ${ms} ms`),
                        ),
                    ms,
                );
            }),
        ]);
    } finally {
        clearTimeout(timer);
    }
}

// The shell wrapper has a PHP child, and a scan may have its own workers.
// Give each launch a separate process group so a deadline covers them all.
async function withProcess(ctx, command, args, work, env = {}) {
    const child = spawn(
        command === "php" ? command : path.join(ctx.checkout, command),
        args,
        {
            cwd: ctx.checkout,
            detached: true,
            env: {
                PATH: process.env.PATH,
                ...env,
                HOME: ctx.dataDir,
                KNOSSOS_DATA_DIR: ctx.dataDir,
                KNOSSOS_NO_WARM: "1",
                GIT_CONFIG_NOSYSTEM: "1",
                GIT_CONFIG_GLOBAL: "/dev/null",
            },
        },
    );
    child.stderr.resume();
    child.stdin.on("error", () => {}); // Early exit is reported by close or EOF.
    const closed = new Promise((resolve) => {
        child.once("error", resolve);
        child.once("close", resolve);
    });
    try {
        return await work(child, closed);
    } finally {
        await stop(child, closed);
    }
}

async function stop(child, closed) {
    child.stdin.end();
    if (
        child.pid &&
        (await Promise.race([closed, delay(250, "hung")])) === "hung"
    ) {
        try {
            process.kill(-child.pid, "SIGKILL");
        } catch (error) {
            if (error.code !== "ESRCH") throw error;
        }
        await closed;
    }
}

export async function cli(ctx, argv, expectedExit = 0) {
    return withProcess(
        ctx,
        "bin/knossos",
        [...argv, "--json"],
        async (child, closed) => {
            child.stdin.end();
            let output = "";
            child.stdout
                .setEncoding("utf8")
                .on("data", (chunk) => (output += chunk));
            const code = await bounded(argv[0], ctx.timeoutMs, () => closed);
            if (code !== expectedExit)
                throw new Error(`${argv[0]} exited with ${code}`);
            return {
                bytes: Buffer.byteLength(output),
                envelope: JSON.parse(output),
            };
        },
    );
}

async function stdioClient(ctx, run) {
    return withProcess(
        ctx,
        "tools/mcp-serve",
        [`--allow-root=${ctx.project}`],
        async (child) => {
            const lines = createInterface({ input: child.stdout })[
                Symbol.asyncIterator
            ]();
            function send(message) {
                child.stdin.write(
                    JSON.stringify({ jsonrpc: "2.0", ...message }) + "\n",
                );
            }
            return run(async (message) => {
                send(message);
                if (message.id === undefined) return;
                const id = message.id;
                for (;;) {
                    const { done, value } = await lines.next();
                    if (done)
                        throw new Error(`Unexpected EOF for request ${id}`);
                    const reply = JSON.parse(value);
                    if (
                        reply.id === undefined &&
                        reply.method?.startsWith("notifications/")
                    )
                        continue;
                    return { ...reply, bytes: Buffer.byteLength(value) + 1 };
                }
            });
        },
    );
}

// Let PHP bind an ephemeral port itself, avoiding an unreserved interval
// between port discovery and launch. Never return credentials or session IDs.
async function httpClient(ctx, run) {
    const token = randomBytes(32).toString("hex");
    const router = path.join(ctx.dataDir, `loopback-${ctx.transport}.php`);
    await writeFile(
        router,
        `<?php
$host = "127.0.0.1:" . $_SERVER["SERVER_PORT"];
putenv("KNOSSOS_HTTP_ALLOWED_HOSTS=" . $host);
putenv("KNOSSOS_HTTP_ALLOWED_ORIGINS=http://" . $host);
require getcwd() . "/bin/http-router.php";
`,
    );
    return withProcess(
        ctx,
        "php",
        ["-S", "127.0.0.1:0", router],
        async (child) => {
            const log = createInterface({ input: child.stderr });
            const origin = await bounded(
                "loopback startup",
                ctx.timeoutMs,
                async () => {
                    for await (const line of log) {
                        const address = line.match(/http:\/\/127\.0\.0\.1:\d+/);
                        if (address) return address[0];
                    }
                    throw Error("No PHP loopback listener");
                },
            );
            child.stderr.resume();
            let session;
            const post = async (message, auth = true) => {
                const { method, params } = message;
                const headers = {
                    "Content-Type": "application/json",
                    Accept: "application/json, text/event-stream",
                    "MCP-Protocol-Version": ctx.transport,
                    Origin: origin,
                };
                if (auth) headers.Authorization = "Bearer " + token;
                if (session) headers["Mcp-Session-Id"] = session;
                if (ctx.transport === current) {
                    headers["Mcp-Method"] = method;
                    if (params.name || params.uri)
                        headers["Mcp-Name"] = params.name ?? params.uri;
                }
                const response = await globalThis.fetch(origin + "/mcp", {
                    method: "POST",
                    headers,
                    redirect: "error",
                    body: JSON.stringify(message),
                    signal: globalThis.AbortSignal.timeout(ctx.timeoutMs),
                });
                const body = await response.text();
                if (!auth) {
                    assert.equal(response.status, 401);
                    return;
                }
                assert.equal(
                    response.status,
                    message.id === undefined ? 202 : 200,
                    method + " status " + response.status,
                );
                const issued = response.headers.get("Mcp-Session-Id");
                if (method === "initialize") {
                    assert.ok(issued);
                    session = issued;
                } else if (ctx.transport === current)
                    assert.equal(issued, null);
                if (body) return JSON.parse(body);
            };
            try {
                return await run(post);
            } finally {
                child.kill();
            }
        },
        {
            KNOSSOS_ALLOWED_ROOTS: ctx.project,
            KNOSSOS_HTTP_BEARER_TOKEN: token,
        },
    );
}

export async function connect(ctx, transport, run) {
    const client = transport === "stdio" ? stdioClient : httpClient;
    return client(ctx, async (send) => {
        const modern = ctx.transport === current;
        function frame(id, method, params) {
            return {
                jsonrpc: "2.0",
                id,
                method,
                params: modern
                    ? {
                          ...params,
                          _meta: {
                              "io.modelcontextprotocol/protocolVersion":
                                  current,
                          },
                      }
                    : params,
            };
        }
        async function request(id, method, params = {}, denied = false) {
            const reply = await bounded(method, ctx.timeoutMs, () =>
                send(frame(id, method, params)),
            );
            assert.equal(reply.jsonrpc, "2.0");
            assert.equal(reply.id, id);
            if (
                reply.error ||
                !reply.result ||
                Boolean(reply.result.isError) !== denied
            )
                throw new Error(
                    `${params.name ?? method} unexpected outcome: ${reply.error?.code ?? reply.result?.structuredContent?.error?.code}`,
                );
            return reply;
        }
        if (transport === "http") await send(frame(0, "tools/list", {}), false);
        let discovery;
        if (!modern) {
            discovery = (
                await request(0, "initialize", {
                    protocolVersion: legacy,
                    capabilities: {},
                    clientInfo: { name: "workflow-probe", version: "1" },
                })
            ).result;
            assert.equal(discovery.protocolVersion, legacy);
            await send(frame(undefined, "notifications/initialized", {}));
        }
        return run({ request, discovery });
    });
}
