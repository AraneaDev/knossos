import { readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { paneFocused } from "./focus.mjs";
import { TABS } from "../../hooks/lib/chrome.ts";
import { topRow } from "../../hooks/lib/cards.ts";
import { ringsBlock, ringsInput } from "../../hooks/lib/rings.ts";
import { rawText } from "../../hooks/lib/__tests__/plain-text.ts";
import {
    checkStill,
    keepPartial,
    lapse,
    parseArgs,
    promptText,
    shown,
    STEP_HANDLERS,
} from "./shoot.mjs";
import {
    CARD_FILLED,
    CARD_PROMPT,
    COMMAND_LIST,
    COMMAND_LISTED,
    FILE_LOADED,
    FIXTURE,
    NEVER_SHOWN,
    PLANT,
    RINGS_LOADED,
    SHOTS,
    STEP_KINDS,
    THIS_SESSION,
    WAIT_BUDGET_MS,
    marked,
    markedRow,
} from "./shots.mjs";
import { chromePath, outFor } from "./options.mjs";
import { REPO } from "./worktree.mjs";

/** The shots played in a terminal, step by step: all but the browser's. */
const entries = Object.entries(SHOTS).filter(
    ([, shot]) => shot.kind !== "browser",
);

describe("SHOTS", () => {
    it("takes a still of every tab past the first two, pressing the key chrome.ts gives it", () => {
        const pressed = new Set(
            entries.flatMap(([, shot]) =>
                shot.steps.filter((s) => s.do === "press").map((s) => s.key),
            ),
        );
        for (const tab of TABS.slice(2))
            expect(pressed, tab.id).toContain(tab.hotkey);
    });
    it("shoots the Issues tab by its key, on the over-budget rule the repository's budgets set", () => {
        const issues = TABS.find((t) => t.id === "issues");
        const shot = SHOTS.issues;
        expect(shot.steps).toContainEqual(
            expect.objectContaining({ do: "press", key: issues.hotkey }),
        );
        const wait = shot.steps.find(
            (s) => s.do === "wait" && s.fixture === "overBudget",
        );
        expect(new RegExp(wait.match).test(FIXTURE.overBudget)).toBe(true);
        const budgets = JSON.parse(
            readFileSync(
                new URL("../../maintainability-budgets.json", import.meta.url),
                "utf8",
            ),
        );
        expect(FIXTURE.overBudget).toBe(
            `functions over ${budgets.max_php_function_lines} lines`,
        );
        expect(shot.steps.at(-1)).toEqual({ do: "still", name: "issues" });
    });
    it("starts the session card from files of its own, and names only those its turn may edit", () => {
        const files = Object.keys(PLANT);
        for (const file of files) expect(path.isAbsolute(file)).toBe(false);
        const named = CARD_PROMPT.match(/\S+\.php/g);
        expect(named).toHaveLength(2);
        for (const file of named) expect(files).toContain(file);
        expect(CARD_PROMPT).not.toMatch(new RegExp(CARD_FILLED, "m"));
        expect("THIS SESSION\nworse  a\nbetter  b").toMatch(
            new RegExp(CARD_FILLED, "m"),
        );
        expect("THIS SESSION\nworse  a").not.toMatch(
            new RegExp(CARD_FILLED, "m"),
        );
    });

    it("gives every shot a terminal size and a theme Claude Code has", () => {
        for (const [, shot] of entries) {
            expect(shot.size).toHaveLength(2);
            const [cols, rows] = shot.size;
            expect(Number.isInteger(cols) && cols >= 80 && cols <= 320).toBe(
                true,
            );
            expect(Number.isInteger(rows) && rows >= 24 && rows <= 100).toBe(
                true,
            );
            expect(["dark", "light"]).toContain(shot.theme);
        }
    });
    it("has a handler in shoot.mjs for every step kind, and no other", () => {
        expect(Object.keys(STEP_HANDLERS).sort()).toEqual(
            [...STEP_KINDS].sort(),
        );
    });
    it("uses only the step kinds shoot.mjs knows", () => {
        for (const [, shot] of entries) {
            for (const step of shot.steps)
                expect(STEP_KINDS).toContain(step.do);
        }
    });
    it("names every wait and gives it a pattern", () => {
        for (const [, shot] of entries) {
            for (const step of shot.steps.filter((s) => s.do === "wait")) {
                expect(typeof step.step).toBe("string");
                expect(step.step).not.toBe("");
                expect(typeof step.match).toBe("string");
                expect(() => new RegExp(step.match, "m")).not.toThrow();
            }
        }
    });
    it("ends every still shot on a still, and names each still once", () => {
        const names = entries.flatMap(([, shot]) =>
            shot.steps.filter((s) => s.do === "still").map((s) => s.name),
        );
        expect(new Set(names).size).toBe(names.length);
        for (const [, shot] of entries.filter(([, s]) => s.gif !== true)) {
            expect(shot.steps.at(-1).do).toBe("still");
        }
    });
    // The holds and waits alone: typing, the pane's own drawing and the model's turn add about ten seconds
    // more to what the GIF plays, which shoot.mjs holds to HERO_MAX_MS.
    it("keeps the hero's recorded part, with no still in it, between 18 and 30 seconds", () => {
        const { steps } = SHOTS.hero;
        const end = steps.findIndex((s) => s.do === "cut" || s.do === "still");
        const run = end === -1 ? steps : steps.slice(0, end);
        expect(run.some((s) => s.do === "still")).toBe(false);
        const ms = run.reduce(
            (sum, s) =>
                sum +
                (s.do === "hold" ? s.ms : 0) +
                (s.do === "wait" ? WAIT_BUDGET_MS : 0),
            0,
        );
        expect(ms).toBeGreaterThanOrEqual(18000);
        expect(ms).toBeLessThanOrEqual(30000);
    });
    it("shoots the light theme for the overview and the hubs detail", () => {
        expect(SHOTS["overview-light"].theme).toBe("light");
        expect(SHOTS["hubs-detail-light"].theme).toBe("light");
    });
});

describe("markedRow", () => {
    // The Hubs list as the terminal shows it: Claude Code on the left, the pane after its border.
    const list = (at) =>
        [
            "❯ /knossos   │       NAME                 BOUNDARY      IN OUT CROSS",
            ...["Alpha", "Beta", "Gamma"].map(
                (n, i) =>
                    `               │  ${i === at ? "▎" : " "}  C ${n}     ■ Core       9   1     0  ▎  the detail beside it`,
            ),
            "               │     12 more ↓",
        ].join("\n");
    it("finds the marker on the row it counts down to, and on no other", () => {
        for (let at = 0; at < 3; at += 1)
            for (let index = 0; index < 3; index += 1)
                expect(
                    new RegExp(markedRow(index), "m").test(list(at)),
                    `${at} ${index}`,
                ).toBe(at === index);
    });
    it("syncs every j the Hubs shots press on the row it should reach", () => {
        for (const name of ["hero", "hubs-detail", "hubs-detail-light"]) {
            const js = SHOTS[name].steps.filter(
                (s) => s.do === "press" && s.key === "j",
            );
            expect(
                js.map((s) => s.until),
                name,
            ).toEqual(
                Array.from({ length: FIXTURE.hubRank - 1 }, (_, i) =>
                    markedRow(i + 1),
                ),
            );
        }
    });
});

describe("RINGS_LOADED", () => {
    const NAME = "App\\Result\\Envelope";
    const answer = {
        status: "ok",
        component: {
            name: "Envelope",
            canonical_name: NAME,
            kind: "class",
            boundary: "core",
        },
        truncated: true,
        rings: [1, 2, 3].map((hop) => ({
            hop,
            count: 40 * hop,
            tested: 40 * hop,
            items: [
                {
                    name: `Caller${hop}`,
                    canonical_name: `App\\Caller${hop}`,
                    kind: "class",
                    path: null,
                    boundary: "core",
                    tested: true,
                },
            ],
            tests: { count: 1, items: [{ path: "tests/CallerTest.php", hop }] },
        })),
    };
    // The card's top edge as the pane draws it at the hero's pane width.
    const title = (state) =>
        rawText(
            topRow(
                ringsBlock(ringsInput(state, NAME, "/work"), 0, 0).make(94),
                94,
            ),
        );
    it("matches the blast radius title only once the rings have loaded", () => {
        const re = new RegExp(RINGS_LOADED);
        expect(
            re.test(
                title({ name: NAME, snapshot: "s1", phase: "done", answer }),
            ),
        ).toBe(true);
        expect(
            re.test(
                title({
                    name: NAME,
                    snapshot: "s1",
                    phase: "loading",
                    answer: null,
                }),
            ),
        ).toBe(false);
        // Loaded once, read again for a newer snapshot: the count follows `reading…`, and the page may still grow.
        expect(
            re.test(
                title({ name: NAME, snapshot: "s1", phase: "loading", answer }),
            ),
        ).toBe(false);
    });
    it("is waited for before every End, or a file's dependents are, so End scrolls the whole page", () => {
        for (const [name, shot] of entries) {
            shot.steps.forEach((step, i) => {
                if (step.do !== "press" || step.key !== "End") return;
                // The last step before it that waits on the screen, as a beat or as a key's sync.
                const before = shot.steps
                    .slice(0, i)
                    .findLast((s) => s.do === "wait" || s.until !== undefined);
                expect([RINGS_LOADED, FILE_LOADED], name).toContain(
                    before?.match ?? before?.until,
                );
            });
        }
    });
});

describe("chromePath", () => {
    it("takes KNOSSOS_CAPTURE_CHROME and falls back to google-chrome", () => {
        expect(
            chromePath({ KNOSSOS_CAPTURE_CHROME: "/usr/bin/chromium" }),
        ).toBe("/usr/bin/chromium");
        expect(chromePath({ KNOSSOS_CAPTURE_CHROME: "" })).toBe(
            "/usr/bin/google-chrome",
        );
        expect(chromePath({})).toBe("/usr/bin/google-chrome");
    });
});

describe("parseArgs", () => {
    it("reads --only and --out, and refuses an unknown shot or option", () => {
        const { only, out } = parseArgs(["--only=hero,overview", "--out=x/y"]);
        expect(only).toEqual(["hero", "overview"]);
        expect(out.endsWith("x/y")).toBe(true);
        expect(() => parseArgs(["--only=nope"])).toThrow(/unknown shot/);
        expect(() => parseArgs(["--fast"])).toThrow(/unknown option/);
    });
    it("reads --ref and --plugin, HEAD and this checkout's .plugin when left out", () => {
        const plain = parseArgs([]);
        expect(plain.ref).toBe("HEAD");
        expect(plain.plugin).toBe(path.join(REPO, ".plugin"));
        expect(plain.notes).toBe(REPO);
        expect(parseArgs(["--notes=/p"]).notes).toBe("/p");
        const given = parseArgs(["--ref=origin/topic", "--plugin=/p/.plugin"]);
        expect(given.ref).toBe("origin/topic");
        expect(given.plugin).toBe("/p/.plugin");
        expect(() => parseArgs(["--ref="])).toThrow(/unknown option/);
    });
    it("writes a browser shot to web-client and every other to claude-code, unless --out says where", () => {
        const images = path.join(REPO, "docs", "images");
        expect(outFor(SHOTS["web-overview"], null)).toBe(
            path.join(images, "web-client"),
        );
        expect(outFor(SHOTS.terminal, null)).toBe(
            path.join(images, "claude-code"),
        );
        expect(outFor(SHOTS.branch, null)).toBe(
            path.join(images, "claude-code"),
        );
        expect(outFor(SHOTS["web-overview"], "/x")).toBe("/x");
    });
});

describe("the terminal and browser shots", () => {
    it("plays the terminal pane on the Hubs tab with a key sent straight to it, at a width that puts the detail beside the list", () => {
        const shot = SHOTS.terminal;
        expect(shot.kind).toBe("terminal");
        // No press: that gives Claude Code's pane the keyboard first, and the terminal pane has it already.
        expect(shot.steps.map((s) => s.do)).not.toContain("press");
        const hubs = TABS.find((t) => t.id === "hubs");
        expect(shot.steps).toContainEqual(
            expect.objectContaining({ do: "send", keys: [hubs.hotkey] }),
        );
        expect(shot.size[0]).toBeGreaterThan(130);
        const beside = new RegExp(shot.steps.at(-2).match, "m");
        const list = `   NAME\n ▎ C ${FIXTURE.firstHub} ■ Query`;
        expect(beside.test(`${list}  ◇ x\n ⇄ DEPENDENCIES  used by 3`)).toBe(
            true,
        );
        expect(beside.test(list)).toBe(false);
        expect(shot.steps.at(-1)).toEqual({ do: "still", name: "terminal" });
    });
    it("shoots the browser's Overview, dark, at 1440 CSS pixels, once its flows card is drawn", () => {
        const shot = SHOTS["web-overview"];
        expect(shot).toMatchObject({
            kind: "browser",
            theme: "dark",
            still: "overview",
        });
        expect(shot.size[0]).toBe(1440);
        expect(shot.steps).toBeUndefined();
        expect(new RegExp(shot.match, "m").test("⇄ CROSS-BOUNDARY FLOWS")).toBe(
            true,
        );
    });
});

describe("paneFocused", () => {
    it("reads the pane's border: dim while the prompt has the keyboard, coloured when the pane has it", () => {
        const dim = "   \u001b[2m\u001b[48;2;38;38;38m│\u001b[0m  ✕";
        const lit =
            "   \u001b[38;2;177;185;249m\u001b[48;2;38;38;38m│\u001b[39m  ✕";
        expect(paneFocused(`${dim}\nrest`)).toBe(false);
        expect(paneFocused(`${lit}\nrest`)).toBe(true);
        expect(paneFocused("\u001b[2mdim\u001b[22m │")).toBe(true);
        expect(paneFocused("no pane here")).toBe(false);
    });
});

describe("lapse", () => {
    it("keeps at most n frames, evenly spread, ending on the last", () => {
        const frames = Array.from({ length: 40 }, (_, i) => i);
        const kept = lapse(frames, 4);
        expect(kept).toHaveLength(4);
        expect(kept.at(-1)).toBe(39);
        expect(lapse([1, 2], 4)).toEqual([1, 2]);
    });
});

describe("promptText", () => {
    it("reads the last prompt line, without its marker", () => {
        const screen = "❯ /knossos\n  ⎿  opened\n────\n❯ 6\n────\n  footer";
        expect(promptText(screen)).toBe("6");
        expect(promptText("no prompt")).toBe("");
    });
});

describe("THIS_SESSION", () => {
    const re = new RegExp(THIS_SESSION, "m");
    it("needs one scan or more from the session itself", () => {
        expect(re.test("scans ● 1 this session")).toBe(true);
        expect(re.test("scans ●● 12 this session · 1 outside")).toBe(true);
        expect(re.test("scans ● 0 this session · 1 outside")).toBe(false);
        expect(re.test("scans ●● 10 outside · 0 this session")).toBe(false);
    });
    it("takes the Changes still in the hero's session, after its turn", () => {
        const steps = SHOTS.hero.steps;
        const turn = steps.findIndex((s) => s.do === "submit");
        const still = steps.findIndex(
            (s) => s.do === "still" && s.name === "changes-diff",
        );
        expect(turn).toBeGreaterThan(-1);
        expect(still).toBeGreaterThan(turn);
        expect(
            steps.slice(turn, still).some((s) => s.match === THIS_SESSION),
        ).toBe(true);
    });
});

describe("shown", () => {
    it("leaves out a frame with the spinner's token count, and keeps the rest", () => {
        const frames = [
            "✶ Churning… (2s · \u001b[2m↓ 82 tokens)\u001b[0m",
            "· Wibbling… (12s · ↑ 1.2k tokens)",
            "✻ Brewed for 6s · done",
            "knossos · 1 file → 2 dependents",
        ];
        expect(shown(frames)).toEqual(frames.slice(2));
    });
});

describe("NEVER_SHOWN", () => {
    const re = new RegExp(NEVER_SHOWN);
    it("matches the spinner's token counts", () => {
        for (const text of [
            "· Wibbling… (2s · ↓ 82 tokens)",
            "✶ Churning… (12s · ↑ 1,204 tokens)",
            "(40s · ↓1.2k tokens)",
            "(1m 3s · 2.4k tokens)",
        ])
            expect(re.test(text), text).toBe(true);
    });
    it("leaves a plain count in the pane alone", () => {
        for (const text of [
            "budget: 12 tokens left",
            "8,000 tokens per brief",
            "tokens: 12",
        ])
            expect(re.test(text), text).toBe(false);
    });
});

describe("checkStill", () => {
    it("returns a clean still as it is", () => {
        const frame = "knossos · 12 tokens in the brief";
        expect(checkStill(frame, "band")).toBe(frame);
    });
    it("fails a still with the spinner's token count, naming it and keeping the frame", () => {
        const frame = "\u001b[2m· Wibbling… (2s · ↓ 82 tokens)\u001b[0m";
        let error = null;
        try {
            checkStill(frame, "changes-diff");
        } catch (e) {
            error = e;
        }
        expect(error?.message).toMatch(
            /still changes-diff shows "↓ 82 tokens"/,
        );
        expect(error?.lastFrame).toBe("· Wibbling… (2s · ↓ 82 tokens)");
    });
});

describe("keepPartial", () => {
    const shot = { gif: true };
    const view = { cols: 160, rows: 48, theme: "dark" };
    const failed = (partial) =>
        Object.assign(new Error('step "band" timed out'), {
            lastFrame: "the last frame",
            partial,
        });
    it("writes a cut shot's partial to its own dir only, never to --out, and says where", async () => {
        const writes = [];
        const lines = [];
        const error = failed({ frames: ["a"], stills: {}, cut: true });
        const dir = await keepPartial("hero", shot, error, {
            view,
            write: async (...args) => writes.push(args),
            log: (line) => lines.push(line),
        });
        expect(writes).toHaveLength(1);
        expect(writes[0][3]).toEqual({ out: null, view });
        expect(dir).toMatch(/tools\/capture\/out\/hero$/);
        expect(lines).toEqual([
            `partial hero kept in ${dir} (not copied to --out)`,
        ]);
    });
    it("writes nothing for a shot that failed before its cut", async () => {
        const writes = [];
        const error = failed({ frames: ["a"], stills: {}, cut: false });
        expect(
            await keepPartial("hero", shot, error, {
                view,
                write: async (...args) => writes.push(args),
                log: () => {},
            }),
        ).toBeNull();
        expect(writes).toEqual([]);
    });
    it("leaves the shot's own error as it was when keeping the partial fails too", async () => {
        const lines = [];
        const error = failed({ frames: ["a"], stills: {}, cut: true });
        await expect(
            keepPartial("hero", shot, error, {
                view,
                write: async () => {
                    throw new Error("disk full");
                },
                log: (line) => lines.push(line),
            }),
        ).resolves.toBeNull();
        expect(error.message).toBe('step "band" timed out');
        expect(error.lastFrame).toBe("the last frame");
        expect(lines).toEqual(["partial hero not kept: disk full"]);
    });
});

describe("the slash command list", () => {
    const rows = (text) =>
        text.split("\n").filter((l) => new RegExp(COMMAND_LIST).test(l));
    it("is read with its selected row marked or not, and never from the prompt", () => {
        const open =
            "  ❯ /knossos                    Toggle the Knossos architecture pane\n    /knossos:graph              (Knossos) Use when\n";
        expect(rows(open)).toHaveLength(2);
        expect(rows(open.replace("❯", " "))).toHaveLength(2);
        expect(rows("❯ /knossos \n")).toEqual([]);
        // A `/knossos` the transcript keeps, with the pane's border beside it: not a row.
        expect(
            new RegExp(COMMAND_LIST, "m").test(
                "❯ /knossos          │  Overview\n",
            ),
        ).toBe(false);
        // The prompt with its space typed, over the rule under it: not a row.
        const prompt = "❯ /knossos  \n────────\n  ⏸ manual mode on\n";
        expect(new RegExp(COMMAND_LIST, "m").test(prompt)).toBe(false);
        expect(new RegExp(COMMAND_LISTED, "m").test(prompt)).toBe(false);
        expect(new RegExp(COMMAND_LISTED, "m").test(open)).toBe(true);
        expect(
            new RegExp(COMMAND_LISTED, "m").test(open.replace("❯", " ")),
        ).toBe(true);
        expect(new RegExp(COMMAND_LISTED, "m").test("❯ /knossos \n")).toBe(
            false,
        );
    });
});

describe("a marked row", () => {
    it("matches the name after the marker, with or without a one-glyph mark before it", () => {
        const re = new RegExp(marked("StableId"), "m");
        expect(re.test("  ▎  C StableId                 ■ Store")).toBe(true);
        expect(re.test("  ▎  StableId                   ■ Store")).toBe(true);
        // A change's mark sits against the marker.
        expect(
            new RegExp(marked("hooks/lib/paths.ts"), "m").test(
                "  ▎~ hooks/lib/paths.ts ■ hooks",
            ),
        ).toBe(true);
        // The edge of a panel headed by the name is no marker.
        expect(re.test("  ▎◇ StableId                   ■ Store")).toBe(false);
        expect(re.test("  ▎  C StableIdMap              ■ Store")).toBe(false);
        expect(re.test("     C StableId                 ■ Store")).toBe(false);
    });
});
