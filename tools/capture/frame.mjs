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
.shapes { position: absolute; inset: 0; }
.xterm-rows { position: relative; }
.xterm-rows .xterm-bg-257, .xterm-rows span[style*="background-color"] { background-color: transparent !important; }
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
    const write = (what) => new Promise((resolve) => term.write(what + "\\u001b[?25l", resolve));
    await write(text);
    // The grounds and the edges of blocks are drawn as shapes on the grid of the cells. As text
    // they follow the font, which leaves gaps between the rows and a fringe beside an edge.
    const screen = document.querySelector(".xterm-screen");
    const { width, height } = screen.getBoundingClientRect();
    const cell = { width: width / term.cols, height: height / term.rows };
    const shapes = document.createElement("div");
    shapes.className = "shapes";
    const snap = (n) => Math.round(n * devicePixelRatio) / devicePixelRatio;
    const draw = (x, y, cells, colour) => {
        const shape = document.createElement("div");
        const left = snap(x * cell.width);
        const top = snap(y * cell.height);
        shape.style.cssText = "position:absolute;left:" + left + "px;top:" + top + "px;width:" + (cells < 1 ? snap(cells * cell.width) : snap((x + cells) * cell.width) - left) + "px;height:" + (snap((y + 1) * cell.height) - top) + "px;background:" + colour;
        shapes.append(shape);
    };
    const hex = (n) => "#" + n.toString(16).padStart(6, "0");
    const groundOf = (at) => {
        if (!at.isInverse()) return at.isBgRGB() ? hex(at.getBgColor()) : null;
        return at.isFgRGB() ? hex(at.getFgColor()) : at.isFgDefault() ? options.theme.foreground : null;
    };
    for (let y = 0; y < term.rows; y += 1) {
        const line = term.buffer.active.getLine(term.buffer.active.viewportY + y);
        const at = Array.from({ length: term.cols }, (_, x) => line?.getCell(x));
        for (let x = 0; x < term.cols; ) {
            const colour = at[x] ? groundOf(at[x]) : null;
            let end = x + 1;
            while (end < term.cols && at[end] && groundOf(at[end]) === colour) end += 1;
            if (colour !== null) draw(x, y, end - x, colour);
            x = end;
        }
        at.forEach((c, x) => {
            if (c?.getChars() === "▎" && c.isFgRGB()) draw(x, y, 1 / 4, hex(c.getFgColor()));
        });
    }
    // The same screen once more, without the glyphs that are shapes now.
    term.reset();
    await write(text.replaceAll("▎", " "));
    screen.prepend(shapes);
    // xterm draws a write on the next frame.
    await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    window.ready = true;
})();
</script>
</body>
</html>
`;
}
