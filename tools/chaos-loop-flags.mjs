// tools/chaos-loop-flags.mjs
// The root and flag helpers of tools/chaos-loop.mjs, apart so a spec can drive them.

// Resolve the Chaos-MCP checkout root from CHAOS_MCP_BIN when it lives under a
// conventional /build/<entry> layout; fall back to dirname once and warn if the
// path lacks a /build/ segment.
export async function resolveChaosRoot(binPath, envRoot) {
    if (envRoot) return envRoot;
    if (!binPath) {
        // No env, no bin path: fail fast with the same npm-install hint as the
        // SDK-not-importable error path below. We do NOT hard-code /root/Chaos-MCP
        // here because that would silently succeed on machines where the dir
        // exists by coincidence but is not the intended install.
        console.error("error: cannot resolve CHAOS_MCP_ROOT.");
        console.error(
            "  set CHAOS_MCP_ROOT (or CHAOS_MCP_BIN) to the Chaos-MCP checkout root",
        );
        console.error(
            "  (the directory that contains node_modules/@modelcontextprotocol/sdk).",
        );
        console.error(
            "  Did you forget to run 'npm install' + 'npm run build' inside the checkout?",
        );
        process.exit(2);
    }
    if (/\/build\/[^/]+$/.test(binPath)) {
        return binPath.replace(/\/build\/[^/]+$/, "");
    }
    const { dirname } = await import("node:path");
    console.warn(
        `tools/chaos-loop: CHAOS_MCP_BIN=${binPath} has no /build/ segment; ` +
            `falling back to dirname(${binPath})=… for SDK lookup. ` +
            `Set CHAOS_MCP_ROOT explicitly to silence this warning.`,
    );
    return dirname(binPath);
}

// Numeric flag helper: rejects values that aren't a number and aren't followed
// by another flag (so `--timeoutMs --maxSurvivors 50` doesn't capture
// "--maxSurvivors" as the timeout).
export function numericFlag(
    rest,
    name,
    fallback,
    max = Number.MAX_SAFE_INTEGER,
) {
    const idx = rest.indexOf(`--${name}`);
    if (idx < 0 || idx + 1 >= rest.length) return fallback;
    const next = rest[idx + 1];
    if (next.startsWith("--")) return fallback;
    const n = Number(next);
    if (!Number.isFinite(n)) {
        console.error(
            `error: --${name} expects a number, got ${JSON.stringify(next)}`,
        );
        process.exit(2);
    }
    if (n > max) {
        console.error(`error: --${name} must not exceed ${max}, got ${n}`);
        process.exit(2);
    }
    return n;
}
