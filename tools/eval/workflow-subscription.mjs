import { createHash } from "node:crypto";
import { lstat, realpath, readdir } from "node:fs/promises";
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

export async function subscriptionEnv(profile, env, exec, cwd) {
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
    const { stdout } = await exec("claude", ["auth", "status", "--json"], {
        cwd,
        env: scoped,
        timeout: 10000,
    });
    const auth = JSON.parse(stdout);
    if (
        auth.loggedIn !== true ||
        auth.authMethod !== "claude.ai" ||
        auth.apiProvider !== "firstParty" ||
        (auth.apiKeySource && auth.apiKeySource !== "none") ||
        !["pro", "max"].includes(auth.subscriptionType)
    )
        throw Error("Subscription unavailable");
    return scoped;
}
