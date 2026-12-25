/** Dev-only. Who has the keyboard in a capture session, the pane or the prompt, and how to hand it over. */
import { setTimeout as sleep } from "node:timers/promises";
import { cursor, plain, send, snap } from "./driver.mjs";

// eslint-disable-next-line no-control-regex -- matching escape sequences is the point
const SGR = /\u001b\[([0-9;]*)m/gy;

/**
 * Whether the pane has the keyboard: Claude Code draws a plugin pane's left
 * border dim while the prompt has it, and in the accent colour when the pane
 * does. Read from the first row, at the first `│`.
 */
export function paneFocused(ansi) {
    const row = ansi.split("\n")[0] ?? "";
    let dim = false;
    for (let i = 0; i < row.length;) {
        SGR.lastIndex = i;
        const m = SGR.exec(row);
        if (m !== null) {
            const codes = m[1] === "" ? ["0"] : m[1].split(";");
            for (let c = 0; c < codes.length; c += 1) {
                const code = codes[c];
                // 38, 48 and 58 carry a colour: `5;n` or `2;r;g;b`, never a dim.
                if (["38", "48", "58"].includes(code))
                    c += codes[c + 1] === "5" ? 2 : 4;
                else if (code === "0" || code === "22") dim = false;
                else if (code === "2") dim = true;
            }
            i = SGR.lastIndex;
            continue;
        }
        if (row[i] === "│") return !dim;
        i += 1;
    }
    return false;
}

/** The pane's left border column, from the first row's plain text. */
export const borderColumn = (ansi) =>
    [...plain(ansi).split("\n")[0]].indexOf("│");

/**
 * Gives the pane the keyboard with ctrl+x tab, which Claude Code toggles: it
 * is sent only while the pane (or, with `field`, a field in it, where the
 * terminal cursor then stands) does not have it, and checked again after.
 */
export async function focusPane(
    session,
    { field = false, prompt = false } = {},
) {
    const has = async () => {
        const frame = await snap(session);
        if (prompt) return !paneFocused(frame);
        if (!field) return paneFocused(frame);
        return (await cursor(session)) > borderColumn(frame);
    };
    for (let attempt = 0; attempt < 4; attempt += 1) {
        if (await has()) return;
        if (prompt) {
            // Escape is the one key a pane cannot keep: it hands the keyboard back.
            await send(session, "Escape");
        } else {
            await send(session, "C-x");
            await sleep(100);
            await send(session, "Tab");
        }
        const end = Date.now() + 1500;
        while (Date.now() < end) {
            await sleep(150);
            if (await has()) return;
        }
    }
    const error = new Error(
        prompt
            ? "the prompt never got the keyboard back"
            : `the pane never got the keyboard${field ? " in its field" : ""}`,
    );
    error.lastFrame = plain(await snap(session));
    throw error;
}
