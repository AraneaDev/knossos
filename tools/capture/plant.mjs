/** Files a shot brings along (`plant`), put in the throwaway worktree for that shot only. */
import { mkdir, writeFile } from "node:fs/promises";
import path from "node:path";
import { resetTree, rescan } from "./worktree.mjs";

/** Writes a shot's own files into the worktree, by their path in it. */
export async function plantFiles(worktree, plant) {
    for (const [file, content] of Object.entries(plant)) {
        const target = path.join(worktree, file);
        await mkdir(path.dirname(target), { recursive: true });
        await writeFile(target, content);
    }
}

/**
 * Runs `shoot` in the project as it is, with the shot's own files added and
 * scanned when it has any. The shots after it start without them again.
 */
export async function withPlanted(
    { worktree, stage },
    plant,
    shoot,
    { reset = resetTree, scan = rescan } = {},
) {
    await reset(worktree);
    if (plant === undefined) return shoot();
    try {
        await plantFiles(worktree, plant);
        await scan(worktree, stage);
        return await shoot();
    } finally {
        await reset(worktree);
        await scan(worktree, stage);
    }
}
