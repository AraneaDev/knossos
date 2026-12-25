import { execFileSync } from "node:child_process";
import * as fsp from "node:fs/promises";
import { mkdir, writeFile } from "node:fs/promises";
import path from "node:path";
import { tmp } from "./tmp.mjs";
import { loadPrivateCorpus } from "../corpus.mjs";

/** Synthetic shallow snapshot with a non-immediate replay base. */
export async function privateFixture(link = "code") {
    const scratch = await tmp("eval-private-");
    const source = path.join(scratch, "source");
    const file = path.join(scratch, "local.json");
    const git = (...args) =>
        execFileSync("git", ["-C", source, ...args], {
            encoding: "utf8",
            env: {
                PATH: process.env.PATH,
                GIT_CONFIG_NOSYSTEM: "1",
                GIT_CONFIG_GLOBAL: "/dev/null",
            },
        }).trim();
    await mkdir(source);
    git("init", "--quiet", "--template=");
    git("config", "user.name", "Example");
    git("config", "user.email", "example@example.test");
    await fsp.symlink(link, path.join(source, "alias"));
    await writeFile(path.join(source, ".gitignore"), "ignored\n");
    await writeFile(path.join(source, ".gitattributes"), "code filter=trap\n");
    const revisions = [];
    for (const text of ["old", "middle", "new"]) {
        await writeFile(path.join(source, "code"), text);
        git("add", ".");
        git("commit", "-qm", text);
        revisions.push(git("rev-parse", "HEAD"));
    }
    await writeFile(path.join(source, ".git/shallow"), revisions[0] + "\n");
    const target = {
        id: "r1",
        path: source,
        commit: revisions[2],
        parent: revisions[0],
        languages: ["php"],
        size: "small",
        layout: "flat",
        historyDepth: 3,
        features: ["history"],
        permission: "local scan",
    };
    const load = async (...targets) => {
        await writeFile(
            file,
            JSON.stringify({ targets, gaps: [], keys: "keys.json" }),
        );
        return loadPrivateCorpus(file);
    };
    return { scratch, git, target, load };
}
