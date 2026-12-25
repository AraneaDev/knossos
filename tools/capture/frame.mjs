/**
 * Dev-only. Turns one captured pane (ANSI text from tmux) into an HTML page
 * that draws it with xterm.js, for render.mjs to screenshot.
 */
import { createRequire } from "node:module";
import path from "node:path";
import { pathToFileURL } from "node:url";

const require = createRequire(import.meta.url);
const XTERM = path.dirname(path.dirname(require.resolve("@xterm/xterm")));

// Claude Code draws in truecolor and its themes name no terminal palette, so
// the 16 ANSI colours are xterm.js's own defaults. Foreground and background
// are the terminal colours tools/pane-preview.mjs draws each theme on.
const ANSI = {
    black: "#2e3436",
    red: "#cc0000",
    green: "#4e9a06",
    yellow: "#c4a000",
    blue: "#3465a4",
    magenta: "#75507b",
    cyan: "#06989a",
    white: "#d3d7cf",
    brightBlack: "#555753",
    brightRed: "#ef2929",
    brightGreen: "#8ae234",
    brightYellow: "#fce94f",
    brightBlue: "#729fcf",
    brightMagenta: "#ad7fa8",
    brightCyan: "#34e2e2",
    brightWhite: "#eeeeec",
};

// The backgrounds are the ones every AraneaDev image has.
export const THEMES = {
    dark: {
        ...ANSI,
        foreground: "#d4d4d4",
        background: "#08090b",
        cursor: "#d4d4d4",
    },
    light: {
        ...ANSI,
        foreground: "#1f1f1f",
        background: "#fbfcfd",
        cursor: "#1f1f1f",
    },
};

/** JSON that is safe inside a <script> element: no `<` can close it. */
const embed = (value) => JSON.stringify(value).replace(/</g, "\\u003c");

export function framePage(ansi, { cols, rows, theme }) {
    const colours = THEMES[theme];
    if (colours === undefined) throw new Error(`unknown theme: ${theme}`);
    const options = {
        cols,
        rows,
        theme: colours,
        // DejaVu Sans Mono has no ⏸ (U+23F8), which Claude Code's status line
        // starts with. Left to its own fallback Chromium draws it from the
        // emoji font, as a coloured box; Noto Sans Symbols 2, where installed,
        // draws it as text. Where that font is missing, Chromium skips the name
        // and falls back to the emoji box again.
        fontFamily: '"DejaVu Sans Mono", "Noto Sans Symbols 2"',
        fontSize: 14,
        allowProposedApi: true,
    };
    const lib = (file) => pathToFileURL(path.join(XTERM, file)).href;
    return `<!doctype html>
<html>
<head>
<meta charset="utf-8">
<link rel="stylesheet" href="${lib("css/xterm.css")}">
<style>
html, body { margin: 0; background: ${colours.background}; }
#terminal { display: inline-block; padding: 16px; }
</style>
<script src="${lib("lib/xterm.js")}"></script>
</head>
<body>
<div id="terminal"></div>
<script>
(async () => {
    const frame = ${embed(ansi)};
    const options = ${embed(options)};
    await document.fonts.load('14px "DejaVu Sans Mono"');
    const term = new Terminal(options);
    term.open(document.getElementById("terminal"));
    // tmux ends the last row with a newline too; writing it would scroll the first row away.
    const text = frame.replace(/\\n$/, "").replace(/\\n/g, "\\r\\n");
    term.write(text + "\\u001b[?25l", () => {
        // A block's edge is a glyph, and the font leaves gaps between the rows: a line is drawn over it.
        const screen = document.querySelector(".xterm-screen");
        const { width, height } = screen.getBoundingClientRect();
        const cell = { width: width / term.cols, height: height / term.rows };
        for (let y = 0; y < term.rows; y += 1) {
            const line = term.buffer.active.getLine(term.buffer.active.viewportY + y);
            for (let x = 0; x < term.cols; x += 1) {
                const at = line?.getCell(x);
                if (at?.getChars() !== "▎" || !at.isFgRGB()) continue;
                const edge = document.createElement("div");
                edge.style.cssText = "position:absolute;z-index:9;left:" + x * cell.width + "px;top:" + y * cell.height + "px;width:" + cell.width / 4 + "px;height:" + cell.height + "px;background:#" + at.getFgColor().toString(16).padStart(6, "0");
                screen.append(edge);
            }
        }
        window.ready = true;
    });
})();
</script>
</body>
</html>
`;
}
