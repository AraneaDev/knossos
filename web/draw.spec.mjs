import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";
import {
    cardCells,
    cardPixels,
    cardSeat,
    drawCards,
    drawRows,
    patchPlan,
    rowHtml,
} from "./public/draw.mjs";

const HERE = dirname(fileURLToPath(import.meta.url));

/** A ready segment: its text in no look of its own unless given one. */
const seg = (text, more = {}) => ({ text, look: {}, ...more });

describe("rowHtml", () => {
    it("keeps Unicode names, drawing glyphs and fields in their allocated cells, skipping hidden hotkeys", () => {
        const html = rowHtml({
            key: "table",
            segments: [
                seg("", {
                    hidden: true,
                    press: { id: "key", label: "", title: "key", hotkey: "k" },
                }),
                seg("漢字", { columns: 4 }),
                seg("e\u0301", { columns: 1 }),
                seg("👩‍💻", { columns: 2 }),
                seg("██▁", { columns: 3 }),
                seg("", {
                    columns: 0,
                    field: {
                        id: "find",
                        value: "x",
                        placeholder: "",
                        width: 12,
                    },
                }),
            ],
        });
        expect(html).toContain(
            'style="grid-template-columns:4ch 1ch 2ch 3ch 12ch"',
        );
        expect(html).toContain("漢字");
        expect(html).toContain('data-field="find"');
    });

    it("draws a press as a button with its id, hotkey and full name, a hidden twin out of sight", () => {
        const html = rowHtml({
            key: "tabs",
            segments: [
                seg("", {
                    hidden: true,
                    press: {
                        id: "tabkey:hubs",
                        label: "",
                        title: "Hubs",
                        hotkey: "2",
                    },
                }),
                seg("Hubs", {
                    look: { background: "#373737" },
                    press: { id: "tab:hubs", label: "Hubs", title: "Hubs" },
                }),
            ],
        });
        expect(html).toMatch(/^<div class="row" data-key="tabs" style=/);
        expect(html).toContain(
            '<button class="hidden" data-press="tabkey:hubs" data-hotkey="2" tabindex="-1" aria-label="Hubs"></button>',
        );
        expect(html).toContain(
            '<button data-press="tab:hubs" title="Hubs" style="background:#373737">Hubs</button>',
        );
    });

    it("marks a panel's edge, which the page draws as one line down the rows", () => {
        const html = rowHtml({
            key: "r",
            segments: [seg("▎", { look: { color: "#b8a8ff" } }), seg("Page")],
        });
        expect(html).toContain(
            '<span class="edge" style="color:#b8a8ff">▎</span><span>Page</span>',
        );
    });

    it("draws a hotkey before the label it is given, the hotkey in the accent", () => {
        const html = rowHtml({
            key: "r",
            segments: [
                seg("r: resc…", {
                    dim: true,
                    press: {
                        id: "rescan",
                        label: "resc…",
                        title: "rescan",
                        hotkey: "r",
                        dim: true,
                    },
                }),
            ],
        });
        expect(html).toContain(
            '<button class="dim" data-press="rescan" data-hotkey="r" title="rescan"><span class="hot">r</span>: resc…</button>',
        );
    });

    it("draws each segment in the look it is given, and decides none itself", () => {
        const html = rowHtml({
            key: "a",
            segments: [
                seg("dim", { dim: true, look: { color: "#999999" } }),
                seg("plain"),
                seg("bold", { look: { bold: true } }),
            ],
        });
        expect(html).toContain('<span style="color:#999999">dim</span>');
        expect(html).toContain("<span>plain</span>");
        expect(html).toContain('<span style="font-weight:bold">bold</span>');
    });

    it("draws a field as an input keyed by its id, as wide as its room", () => {
        const html = rowHtml({
            key: "find",
            segments: [
                seg("find "),
                seg("", {
                    field: {
                        id: "finder",
                        value: 'a"b',
                        placeholder: "a name",
                        width: 23,
                    },
                }),
            ],
        });
        expect(html).toContain(
            '<input data-field="finder" value="a&quot;b" placeholder="a name" spellcheck="false" autocomplete="off" style="width:23ch">',
        );
    });

    it("draws a diff row as its numbered lines on their grounds", () => {
        const html = rowHtml({
            key: "diff-0",
            segments: [],
            gutter: { color: "#999999" },
            lines: [
                {
                    gutter: " 9",
                    text: "+ added",
                    look: { background: "#225c2b" },
                },
                { gutter: "10", text: "  kept", look: {} },
            ],
        });
        expect(html).toBe(
            '<div class="code" data-key="diff-0"><div class="line" style="background:#225c2b"><span class="gutter" style="color:#999999"> 9 </span>+ added</div><div class="line"><span class="gutter" style="color:#999999">10 </span>  kept</div></div>',
        );
    });

    it("keeps text as text: a name with markup in it is escaped", () => {
        const html = rowHtml({
            key: "<k>",
            segments: [seg("<script>alert(1)</script>")],
        });
        expect(html).not.toContain("<script>");
        expect(html).toContain("&lt;script&gt;alert(1)&lt;/script&gt;");
        expect(html).toContain('data-key="&lt;k&gt;"');
    });
});

describe("cards", () => {
    const rows = [
        {
            key: "hub-0",
            segments: [
                seg("Router", {
                    card: {
                        key: "card-0",
                        width: 30,
                        lines: ["Router", "12 dependents"],
                    },
                }),
            ],
        },
    ];

    it("marks the segment a card hangs from, and draws the card apart, in the cards' layer, not inside its row", () => {
        const row = rowHtml(rows[0]);
        expect(row).toBe(
            '<div class="row" data-key="hub-0" style="grid-template-columns:6ch"><span class="hover" data-card="card-0"><span>Router</span></span></div>',
        );
        expect(drawCards(rows)).toEqual([
            {
                key: "card-0",
                html: '<div class="card" data-card="card-0" style="width:30ch"><div class="line">Router</div><div class="line">12 dependents</div></div>',
            },
        ]);
        // The page puts rows and cards in separate containers, so the card
        // is in no row's HTML.
        expect(
            drawRows(rows)
                .map((e) => e.html)
                .join(""),
        ).not.toContain('class="card"');
    });

    it("turns a segment's box, a card's box and the window into cells for the shared rule, and its cell back into pixels", () => {
        const cell = { width: 8, height: 18 };
        expect(
            cardSeat({ top: 200, left: 100 }, cell, {
                width: 800,
                height: 600,
            }),
        ).toEqual({ row: 11, column: 12, pane: { rows: 33, columns: 100 } });
        expect(cardCells({ width: 193, height: 36 }, cell)).toEqual({
            rows: 2,
            columns: 25,
        });
        expect(cardPixels({ row: 7, column: 2 }, cell)).toEqual({
            top: 126,
            left: 16,
        });
    });

    it("states no placement rule of its own, nor does the app", () => {
        for (const file of ["draw.mjs", "app.mjs"]) {
            const text = readFileSync(join(HERE, "public", file), "utf8");
            expect(text, file).not.toMatch(/function cardPlace/);
        }
    });
});

describe("patchPlan", () => {
    it("reuses every node whose row is as it was, draws the changed and the new ones, in the new order", () => {
        const old = drawRows([
            { key: "a", segments: [seg("one")] },
            { key: "b", segments: [seg("two")] },
            { key: "c", segments: [seg("three")] },
        ]);
        const next = drawRows([
            { key: "a", segments: [seg("one")] },
            { key: "c", segments: [seg("three, changed")] },
            { key: "d", segments: [seg("four")] },
        ]);
        expect(
            patchPlan(old, next).map(({ key, reuse }) => [key, reuse]),
        ).toEqual([
            ["a", true],
            ["c", false],
            ["d", false],
        ]);
    });

    it("gives a key seen twice a key of its own, so each row is one node", () => {
        const twice = drawRows([
            { key: "x", segments: [seg("1")] },
            { key: "x", segments: [seg("2")] },
        ]);
        expect(twice.map((e) => e.key)).toEqual(["x", "x#2"]);
        expect(patchPlan(twice, twice).every((step) => step.reuse)).toBe(true);
    });
});

describe("drawRows", () => {
    it("draws the body and the footer as rows of their own, with no card where none hangs", () => {
        const body = [{ key: "b", segments: [seg("body")] }];
        const footer = [{ key: "f", segments: [seg("foot")] }];
        expect(drawRows(body)).toEqual([
            {
                key: "b",
                html: '<div class="row" data-key="b" style="grid-template-columns:4ch"><span>body</span></div>',
            },
        ]);
        expect(drawRows(footer)).toEqual([
            {
                key: "f",
                html: '<div class="row" data-key="f" style="grid-template-columns:4ch"><span>foot</span></div>',
            },
        ]);
        expect(drawCards([...body, ...footer])).toEqual([]);
    });
});

describe("style.css", () => {
    const css = readFileSync(join(HERE, "public/style.css"), "utf8");

    it("keeps pane colours from the frame while browser chrome has its own palette", () => {
        expect(css).toContain("background: var(--ground)");
        expect(css).toContain("color: var(--text)");
        expect(css).toContain("color: var(--suggestion)");
        expect(css).toContain("background: var(--card)");
        expect(css).not.toMatch(/!important/);
    });

    it("draws cards in a layer of their own, which no row's clipping reaches", () => {
        expect(css).toMatch(/#cards > \.card \{[^}]*position: fixed/);
        expect(css).not.toMatch(/\.hover > \.card/);
    });
});
