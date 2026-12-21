import { createHash } from "node:crypto";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
import { lstat, realpath, readdir, mkdtemp, rm } from "node:fs/promises";
import os from "node:os";
import path from "node:path";

// Use a dedicated owner-provisioned configuration directly. Never read or
// copy credential contents, import a login from HOME, or inherit provider env.
export async function subscriptionOptions(args, env) {
    const dir = args["subscription-profile"];
    if (dir === undefined && args["confirm-credits-off"] === undefined)
        return null;
    if (!dir || !path.isAbsolute(dir))
        throw Error("Expected absolute --subscription-profile");
    if (!args["confirm-credits-off"])
        throw Error("Require --confirm-credits-off");
    if (
        Object.keys(env).some((k) =>
            /^(ANTHROPIC_|CLAUDE_CODE_USE_|CLAUDE_CODE_OAUTH_TOKEN|CLAUDE_CONFIG_DIR)/.test(
                k,
            ),
        )
    )
        throw Error("Remove inherited Claude/provider variables");
    const canonical = await realpath(dir);
    const info = await lstat(dir);
    if (
        canonical !== dir ||
        path.dirname(dir) !== "/tmp" ||
        !path.basename(dir).startsWith("knossos-subscription-") ||
        !info.isDirectory() ||
        info.uid !== process.getuid() ||
        info.mode & 0o077 ||
        dir === os.homedir()
    )
        throw Error(
            "Expected private isolated subscription profile under /tmp/knossos-subscription-*",
        );
    const fingerprint = createHash("sha256")
        .update([dir, info.dev, info.ino].join(":"))
        .digest("hex");
    return { dir, fingerprint };
}

async function inspect(profile, env, exec, cwd) {
    const fresh = await subscriptionOptions(
        { "subscription-profile": profile.dir, "confirm-credits-off": true },
        {},
    );
    if (fresh.fingerprint !== profile.fingerprint)
        throw Error("Subscription profile changed");
    if (
        cwd === profile.dir ||
        cwd.startsWith(profile.dir + "/") ||
        profile.dir.startsWith(cwd + "/")
    )
        throw Error("Profile overlaps fixture");
    const entries = await readdir(profile.dir, {
        recursive: true,
        withFileTypes: true,
    });
    if (
        entries.some(
            (entry) =>
                entry.isSymbolicLink() ||
                /^(CLAUDE\.md|settings(\.local)?\.json|\.mcp\.json|hooks|agents|skills|commands)$/i.test(
                    entry.name,
                ),
        )
    )
        throw Error("Unexpected subscription profile settings");
    const credential = await lstat(path.join(profile.dir, ".credentials.json"));
    if (
        !credential.isFile() ||
        credential.nlink !== 1 ||
        credential.uid !== process.getuid() ||
        credential.mode & 0o077
    )
        throw Error("Expected isolated subscription credentials");
    const scoped = {
        ...env,
        CLAUDE_CONFIG_DIR: profile.dir,
        CLAUDE_CODE_DISABLE_AUTO_MEMORY: "1",
        CLAUDE_CODE_DISABLE_BACKGROUND_TASKS: "1",
    };
    let auth;
    try {
        const { stdout } = await exec("claude", ["auth", "status", "--json"], {
            cwd,
            env: scoped,
            timeout: 10000,
        });
        auth = JSON.parse(stdout);
    } catch {
        throw Error("Subscription unavailable");
    }
    if (
        auth?.loggedIn !== true ||
        auth.authMethod !== "claude.ai" ||
        auth.apiProvider !== "firstParty" ||
        (auth.apiKeySource && auth.apiKeySource !== "none") ||
        !["pro", "max"].includes(auth.subscriptionType)
    )
        throw Error("Subscription unavailable");
    // Never persist status output, email or organization. Salt the digest
    // with the private, per-block profile fingerprint.
    if (typeof auth.email !== "string" || !/^\S+@\S+\.\S+$/.test(auth.email))
        throw Error("Subscription identity unavailable");
    const account = createHash("sha256")
        .update(
            JSON.stringify([
                profile.fingerprint,
                auth.email,
                auth.accountUuid,
                auth.accountId,
                auth.orgId,
                auth.subscriptionType,
            ]),
        )
        .digest("hex");
    return { account, scoped };
}

export async function pinSubscription(profile, exec = promisify(execFile)) {
    const cwd = await mkdtemp("/tmp/knossos-auth-");
    try {
        const { account } = await inspect(
            profile,
            {
                HOME: cwd,
                PATH: process.env.PATH,
                DISABLE_AUTOUPDATER: "1",
                CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC: "1",
                ENABLE_CLAUDEAI_MCP_SERVERS: "false",
            },
            exec,
            cwd,
        );
        return { ...profile, account };
    } finally {
        await rm(cwd, { recursive: true, force: true });
    }
}

export async function subscriptionEnv(profile, env, exec, cwd) {
    const { account, scoped } = await inspect(profile, env, exec, cwd);
    if (profile.account !== account)
        throw Error("Subscription identity changed");
    return scoped;
}
