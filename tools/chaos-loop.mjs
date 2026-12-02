#!/usr/bin/env node
// tools/chaos-loop.mjs
// Drive chaos-mcp over MCP-over-stdio. Used by the `tools/chaos-loop`
// shell wrapper. Paths resolve from CHAOS_MCP_ROOT (or CHAOS_MCP_BIN) so
// the driver is portable beyond /root/Chaos-MCP.
//
// Usage:
//   tools/chaos-loop estimate <filePath>
//   tools/chaos-loop audit   <filePath> [--timeoutMs <ms>] [--maxSurvivors <n>] [--verbose] [--refresh]
//   tools/chaos-loop verify  <filePath> --runId <id> [--refresh]
//
// Env:
//   CHAOS_MCP_ROOT  Chaos-MCP checkout root (default: derives from CHAOS_MCP_BIN, else /root/Chaos-MCP)
//   CHAOS_MCP_BIN   chaos-mcp entry (default: <CHAOS_MCP_ROOT>/build/index.js)
//   CHAOS_MCP_CWD   workspace root chaos-mcp runs against (default: cwd)
//
// Flags:
//   --refresh   Delete /tmp/chaos-mcp-runs before connecting so a stale runId
//               baseline does not silently regress the close-the-loop evidence.
//               Strongly recommended between "add tests" and "verify" steps.

import { Buffer } from "node:buffer";
import { numericFlag, resolveChaosRoot } from "./chaos-loop-flags.mjs";

const CHAOS_MCP_ROOT_DEFAULT = await resolveChaosRoot(
  process.env.CHAOS_MCP_BIN,
  process.env.CHAOS_MCP_ROOT,
);

const sdkBase = `${CHAOS_MCP_ROOT_DEFAULT}/node_modules/@modelcontextprotocol/sdk/dist/esm/client`;
let Client, StdioClientTransport;
const sdkHint = [
  `set CHAOS_MCP_ROOT (or CHAOS_MCP_BIN) to the Chaos-MCP checkout root`,
  `(the directory that contains node_modules/@modelcontextprotocol/sdk).`,
  `Did you forget to run 'npm install' inside ${CHAOS_MCP_ROOT_DEFAULT}?`,
].join("\n  ");
try {
  Client = (await import(`${sdkBase}/index.js`)).Client;
} catch (e) {
  console.error(`error: chaos-mcp SDK Client not importable at ${sdkBase}/index.js: ${e?.message ?? e}`);
  console.error(`  ${sdkHint}`);
  process.exit(2);
}
try {
  StdioClientTransport = (await import(`${sdkBase}/stdio.js`)).StdioClientTransport;
} catch (e) {
  console.error(`error: chaos-mcp SDK StdioClientTransport not importable at ${sdkBase}/stdio.js: ${e?.message ?? e}`);
  console.error(`  ${sdkHint}`);
  process.exit(2);
}

const [, , cmd, file, ...rest] = process.argv;
if (!cmd || !file) {
  console.error("Usage: chaos-loop <estimate|audit|verify> <filePath> [flags]");
  process.exit(2);
}

// Node fires a timer whose delay exceeds the signed 32-bit millisecond range
// after ~1ms instead of the requested delay, so a --timeoutMs past this bound
// would make the request below give up immediately -- the opposite of what the
// flag asks for. The margin is what the client adds on top before arming the
// SDK's request timer.
const REQUEST_TIMEOUT_MARGIN_MS = 120000;
const MAX_TIMEOUT_MS = 2147483647 - REQUEST_TIMEOUT_MARGIN_MS;

let toolName, args;
if (cmd === "estimate") {
  toolName = "estimate_audit";
  args = { filePath: file };
} else if (cmd === "audit") {
  toolName = "audit_code_resilience";
  const hasMaxSurvivors = rest.includes("--maxSurvivors");
  args = {
    filePath: file,
    timeoutMs: numericFlag(rest, "timeoutMs", 600000, MAX_TIMEOUT_MS),
    outputFormat: "json",
    ...(hasMaxSurvivors ? { maxSurvivors: numericFlag(rest, "maxSurvivors", 20) } : {}),
  };
} else if (cmd === "verify") {
  const runIdIdx = rest.indexOf("--runId");
  if (runIdIdx < 0 || runIdIdx + 1 >= rest.length || rest[runIdIdx + 1].startsWith("--")) {
    console.error("error: verify requires --runId <id>");
    process.exit(2);
  }
  toolName = "audit_code_resilience";
  args = { filePath: file, runId: rest[runIdIdx + 1] };
} else {
  console.error("error: unknown command:", cmd);
  process.exit(2);
}

const passVerbose = rest.includes("--verbose");
const bin = process.env.CHAOS_MCP_BIN ?? `${CHAOS_MCP_ROOT_DEFAULT}/build/index.js`;
const cwd = process.env.CHAOS_MCP_CWD ?? process.cwd();
const spawnArgs = [bin, ...(passVerbose ? ["--verbose"] : [])];

const doRefresh = rest.includes("--refresh");
if (doRefresh) {
  const { rmSync } = await import("node:fs");
  try {
    rmSync("/tmp/chaos-mcp-runs", { recursive: true, force: true });
  } catch (e) {
    // Best-effort, but surface permission errors so the user knows the cache
    // is not actually invalidated. ENOENT is a no-op success.
    if (e?.code !== "ENOENT") {
      console.error(`warn: --refresh could not delete /tmp/chaos-mcp-runs: ${e?.message ?? e}`);
    }
  }
}

const transport = new StdioClientTransport({
  command: "node",
  args: spawnArgs,
  cwd,
  stderr: "pipe",
});

const stderrChunks = [];
if (transport.stderr && typeof transport.stderr.on === "function") {
  transport.stderr.on("data", (c) => stderrChunks.push(c));
}

const startedAt = Date.now();
const client = new Client(
  { name: "knossos-chaos-loop", version: "0.0.1" },
  { capabilities: {} }
);

try {
  await client.connect(transport);
  const t0 = Date.now();
  // The MCP SDK enforces its own per-request timeout (60s by default) on top of
  // the tool's `timeoutMs`. Without raising it here, any audit running longer
  // than a minute died as "MCP error -32001: Request timed out" however large a
  // --timeoutMs was passed — the mutation run was still going when the client
  // gave up. The margin covers sandbox provisioning, which happens before the
  // engine's own mutation budget starts.
  const requestTimeout = (args.timeoutMs ?? 600000) + 120000;
  const result = await client.callTool({ name: toolName, arguments: args }, undefined, {
    timeout: requestTimeout,
    maxTotalTimeout: requestTimeout,
  });
  const t1 = Date.now();
  process.stdout.write(
    JSON.stringify(
      {
        tool: toolName,
        arguments: args,
        elapsedMs: t1 - t0,
        totalElapsedMs: Date.now() - startedAt,
        result,
      },
      null,
      2,
    ) + "\n",
  );
} catch (err) {
  console.error("ERROR:", err?.message ?? err);
  if (stderrChunks.length) {
    console.error("---server stderr (tail)---");
    console.error(Buffer.concat(stderrChunks).toString("utf8").slice(-4000));
  }
  process.exitCode = 1;
} finally {
  await client.close().catch(() => {});
}
