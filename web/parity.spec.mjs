import { clientHarness } from "../tui/__tests__/client";
import { staleRefreshWorkflow } from "../tools/eval/workflows.mjs";
import { failedDashboard, staleRefresh } from "../hooks/__tests__/recovery";
import { pressOfKey, pressOrder, releasedOn } from "./public/app.mjs";
import { join } from "node:path";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { mod, reset } from "../hooks/mod/state";
import {
    fixtureDashboard,
    fixturePluginRoot,
    scratch,
} from "./fixtures/helpers";
import { Hub } from "./hub";
import { webPort } from "./port";
import { drawCards, drawRows } from "./public/draw.mjs";

// The shared layout, made to return whatever a spec gives it: a card or row no web code has heard of.
const laid = vi.hoisted(() => ({ next: null }));
vi.mock("../hooks/lib/layout", async (original) => {
    const real = await original();
    return {
        ...real,
        paneLayout: (...args) => laid.next ?? real.paneLayout(...args),
    };
});

beforeEach(() => {
    reset({ watch: false });
    mod.session.host = "web";
    laid.next = null;
});

describe("the web host draws whatever the shared layout lays out", () => {
    it.each([
        ["complete", [], 2, ""],
        ["partial", ["depth_horizon"], 2, "Partial · depth horizon"],
        ["complete", [], 7, "Showing 2 of 7"],
    ])(
        "projects %s coverage and %i observed items through the browser frame",
        async (state, reasons, found, text) => {
            const hub = new Hub();
            const io = webPort({
                root: "/work/app",
                pluginRoot: fixturePluginRoot(),
                storeFile: join(scratch(), "store.json"),
                hub,
            });
            hub.attach(io);
            const answer = { state, reasons };
            await io.state.dashboard.update(() => ({
                ...fixtureDashboard("/work/app"),
                answer,
                sections: { hubs: answer },
                presentation: { hubs: { found, shown: 2, more: found > 2 } },
            }));
            await io.state.view.update((v) => ({ ...v, tab: "hubs" }));
            const frames = [];
            hub.connect("a", { columns: 100, rows: 30 }, (event) => {
                if (event.type === "frame") frames.push(event);
            });
            await vi.waitFor(() => expect(frames).toHaveLength(1));
            const rows = frames[0].body.filter((row) => row.key === "coverage");
            if (!text) expect(rows).toEqual([]);
            else expect(drawRows(rows)[0].html).toContain(text);
        },
    );

    it("sends a row and a card it has never seen to the page, and the page draws both", async () => {
        laid.next = {
            body: [
                {
                    key: "orbit-head",
                    segments: [
                        { text: "Orbit", bold: true, color: "claude" },
                        { text: " · " },
                        {
                            text: "o: spin",
                            press: {
                                id: "orbit:spin",
                                label: "spin",
                                hotkey: "o",
                            },
                        },
                        {
                            text: " moons",
                            dim: true,
                            preview: {
                                key: "card-orbit",
                                width: 24,
                                rows: [
                                    {
                                        key: "c",
                                        segments: [{ text: "3 moons, 1 ring" }],
                                    },
                                ],
                            },
                        },
                    ],
                },
            ],
            footer: [],
            pinned: false,
        };
        const hub = new Hub();
        const io = webPort({
            root: "/work/app",
            pluginRoot: fixturePluginRoot(),
            storeFile: join(scratch(), "store.json"),
            hub,
        });
        hub.attach(io);
        await io.state.dashboard.update(() => fixtureDashboard("/work/app"));
        const frames = [];
        hub.connect("a", { columns: 100, rows: 30 }, (event) => {
            if (event.type === "frame") frames.push(event);
        });
        await vi.waitFor(() => expect(frames).toHaveLength(1));
        const [frame] = frames;
        expect(frame.body.map((row) => row.key)).toEqual(["orbit-head"]);
        // What the page puts in its body, footer and cards containers.
        const html = [
            ...drawRows(frame.body),
            ...drawRows(frame.footer),
            ...drawCards([...frame.body, ...frame.footer]),
        ]
            .map((entry) => entry.html)
            .join("");
        expect(html).toContain('data-key="orbit-head"');
        expect(html).toMatch(/font-weight:bold">Orbit</);
        expect(html).toContain(
            'data-press="orbit:spin" data-hotkey="o" title="spin"',
        );
        expect(html).toContain('data-card="card-orbit"');
        expect(html).toContain(
            '<div class="card" data-card="card-orbit" style="width:24ch"><div class="line">3 moons, 1 ring</div></div>',
        );
    });
});

it.each([60, 100])(
    "retry is reachable at narrow width (%i columns)",
    async (columns) => {
        const p = await failedDashboard();
        mod.session.host = "web";
        const hub = new Hub();
        hub.attach(p.io);
        const frames = [];
        hub.connect("a", { columns, rows: 30 }, (e) => frames.push(e));
        await vi.waitFor(() => expect(frames).toHaveLength(1));
        const html = () =>
            drawRows(frames.at(-1).body)
                .map((r) => r.html)
                .join("");
        expect(html()).toMatch(/refresh failed.*13s/);
        const retry = html().match(/data-press="(retry:dashboard)"/)?.[1];
        expect(retry).toBe("retry:dashboard");
        expect(pressOrder(frames[0])).toContain(retry);
        await p.activate(retry);
        expect(p.ran("dashboard")).toHaveLength(2);
        hub.changed();
        await vi.waitFor(() => expect(frames).toHaveLength(2));
        expect(html()).not.toMatch(/refresh failed|Retry|Partial/);
        p.values.set("dashboard", {
            ...p.graph,
            freshness: { state: "stale" },
        });
        hub.changed();
        await vi.waitFor(() => expect(frames).toHaveLength(3));
        expect(pressOrder(frames[2])).toContain("refresh");
        hub.disconnect("a");
    },
);

it("appends a page once and offers explicit restart after expiry", async () => {
    const p = await failedDashboard();
    await p.activate("retry:dashboard");
    const cursor = "a".repeat(64);
    const next = "b".repeat(64);
    p.values.set("dashboard", {
        ...p.graph,
        pages: { hubs: cursor },
        presentation: { hubs: { shown: 0, found: 2, more: true } },
    });
    const run = p.io.process.run;
    p.io.process.run = async (...args) => {
        const result = await run(...args);
        if (args[0][2] !== "pane-page") return result;
        const row = {
            name: "Foo",
            canonical_name: "Foo",
            kind: "class",
            in_degree: 2,
            out_degree: 1,
            cross_boundary_degree: 0,
        };
        const data = args[0].includes("--cursor=" + next)
            ? { status: "error", reason: "continuation_unavailable" }
            : {
                  ...p.graph,
                  section: "hubs",
                  offset: 0,
                  total: 2,
                  rows: [row],
                  cursor,
                  next,
              };
        return { ...result, stdout: JSON.stringify(data) };
    };
    mod.session.host = "web";
    const hub = new Hub();
    hub.attach(p.io);
    const frames = [];
    hub.connect("a", { columns: 60, rows: 30 }, (e) => frames.push(e));
    const html = () =>
        drawRows(frames.at(-1).body)
            .map((r) => r.html)
            .join("");
    await vi.waitFor(() => expect(frames).toHaveLength(1));
    const pageRow = () =>
        drawRows(frames.at(-1).body).find((row) => row.key === "page");
    const initial = pageRow();
    expect(initial).toBeDefined();
    expect(pressOrder(frames[0])).toContain("page:hubs");
    expect(pressOfKey(frames[0], { key: "g" })).toBe("page:hubs");
    expect(html()).toMatch(/data-press="page:hubs" data-hotkey="g".*Show more/);
    const terminal = clientHarness(frames[0], { columns: 60, rows: 30 });
    await terminal.settle();
    terminal.client.input("gg");
    const [first, duplicate] = terminal.sent("press");
    const deliver = (input) =>
        p.activate(input.press, hub.pageBinding("a", input.pageToken));
    await deliver(first);
    // The second POST is still in transit when the first reply commits.
    expect(p.ran("pane-page")).toHaveLength(1);
    await deliver(duplicate);
    expect(p.ran("pane-page")).toHaveLength(1);
    expect(first.pageToken).toBeTruthy();
    expect(JSON.stringify(frames[0])).not.toContain(cursor);
    const graph = p.values.get("dashboard");
    p.values.set("dashboard", {
        ...graph,
        snapshot_id: "replacement",
        pages: { hubs: cursor },
    });
    await deliver(first);
    expect(p.ran("pane-page")).toHaveLength(1);
    p.values.set("dashboard", graph);
    hub.changed();
    await vi.waitFor(() => expect(frames).toHaveLength(2));
    expect(pageRow()).toEqual(initial);
    expect(html()).toContain("Showing 1 of 2");
    expect(p.ran("pane-page")).toHaveLength(1);
    await deliver(first);
    expect(p.ran("pane-page")).toHaveLength(1);
    terminal.emit(frames[1]);
    await terminal.settle();
    terminal.client.input("g");
    await deliver(terminal.sent("press").at(-1));
    hub.changed();
    await vi.waitFor(() => expect(frames).toHaveLength(3));
    expect(html()).toMatch(/Restart.*Showing 1 of 2/);
    expect(html()).not.toContain("Show more");
    expect(p.ran("dashboard")).toHaveLength(2);
    expect(pressOfKey(frames[2], { key: "g" })).toBeNull();
    expect(pressOfKey(frames[2], { key: "b" })).toBe("restart:hubs");
    await p.activate("restart:hubs", hub.pageBinding("a", frames[2].pageToken));
    expect(p.ran("dashboard")).toHaveLength(3);
    hub.disconnect("a");
});

it("labels an unavailable cache as a bounded rerun without passing an invalid cursor", async () => {
    const p = await failedDashboard();
    await p.activate("retry:dashboard");
    p.values.set("dashboard", {
        ...p.graph,
        pages: { hubs: "--db=bad" },
        presentation: { hubs: { shown: 0, found: 5, more: true } },
    });
    mod.session.host = "web";
    const hub = new Hub();
    hub.attach(p.io);
    const frames = [];
    hub.connect("a", { columns: 60, rows: 30 }, (e) => frames.push(e));
    await vi.waitFor(() => expect(frames).toHaveLength(1));
    expect(pressOfKey(frames[0], { key: "b" })).toBe("rerun:hubs");
    expect(JSON.stringify(frames[0])).toContain("Bounded rerun");
    expect(JSON.stringify(frames[0])).not.toMatch(/Show more|--db/);
    await p.activate("page:hubs");
    expect(p.ran("pane-page")).toHaveLength(0);
    expect(p.ran("dashboard")).toHaveLength(2);
    await p.activate("rerun:hubs", hub.pageBinding("a", frames[0].pageToken));
    expect(p.ran("dashboard")).toHaveLength(3);
    hub.disconnect("a");
});

it.each([
    [null, true],
    ["a".repeat(64), true],
    ["a".repeat(64), false],
])(
    "tries hotspots after unavailable hubs (%s) before restart, retained=%s",
    async (hubs, retained) => {
        const p = await failedDashboard();
        await p.activate("retry:dashboard");
        const hotspots = "b".repeat(64);
        const cut = { shown: 0, found: 1, more: true };
        p.values.set("dashboard", {
            ...p.graph,
            pages: { hubs, hotspots },
            presentation: { hubs: cut, hotspots: cut },
        });
        const run = p.io.process.run;
        p.io.process.run = async (...args) => {
            const result = await run(...args);
            if (args[0][2] !== "pane-page") return result;
            const row = {
                name: "Foo",
                canonical_name: "Foo",
                kind: "class",
                in_degree: 1,
                out_degree: 1,
                cross_boundary_degree: 0,
                score: 2,
            };
            const data =
                retained && args[0].includes("--cursor=" + hotspots)
                    ? {
                          ...p.graph,
                          section: "hotspots",
                          offset: 0,
                          total: 1,
                          rows: [row],
                          cursor: hotspots,
                          next: null,
                      }
                    : { status: "error", reason: "continuation_unavailable" };
            return { ...result, stdout: JSON.stringify(data) };
        };
        mod.session.host = "web";
        const hub = new Hub();
        hub.attach(p.io);
        const frames = [];
        hub.connect("a", { columns: 60, rows: 30 }, (e) => frames.push(e));
        const press = async (key) => {
            const frame = frames.at(-1);
            await p.activate(
                pressOfKey(frame, { key }),
                hub.pageBinding("a", frame.pageToken),
            );
            hub.changed();
        };
        await vi.waitFor(() => expect(frames).toHaveLength(1));
        if (hubs) {
            await press("g");
            await vi.waitFor(() => expect(frames).toHaveLength(2));
        }
        expect(pressOfKey(frames.at(-1), { key: "g" })).toBe("page:hotspots");
        await press("g");
        await vi.waitFor(() =>
            expect(pressOfKey(frames.at(-1), { key: "b" })).toBe(
                hubs ? "restart:hubs" : "rerun:hubs",
            ),
        );
        expect(p.values.get("dashboard").hotspots).toHaveLength(
            retained ? 1 : 0,
        );
        expect(p.ran("dashboard")).toHaveLength(2);
        hub.disconnect("a");
    },
);

it.each([60, 100])(
    "same evidence after stale refresh via pointer at %i columns",
    async (columns) => {
        const { expected } = await staleRefreshWorkflow();
        const p = await staleRefresh();
        mod.session.host = "web";
        const hub = new Hub();
        hub.attach(p.io);
        const frames = [];
        hub.connect("a", { columns, rows: 30 }, (e) => frames.push(e));
        const html = () =>
            drawRows(frames.at(-1).body)
                .map((r) => r.html)
                .join("");
        await vi.waitFor(() => expect(frames).toHaveLength(1));
        for (const fact of expected.visible) expect(html()).toContain(fact);
        expect(html()).toContain(expected.freshness);
        const target = () =>
            html().match(/data-press="(retry:dashboard)"/)?.[1];
        const down = target();
        expect(down).toBe(expected.retry);
        expect(releasedOn(down, "refresh")).toBeNull();
        await p.activate(releasedOn(down, target()));
        expect(p.ran("dashboard")).toHaveLength(2);
        expect(p.values.get("dashboard")).toMatchObject({
            snapshot_id: expected.generation,
        });
        hub.changed();
        await vi.waitFor(() => expect(frames).toHaveLength(2));
        for (const fact of expected.visible) expect(html()).toContain(fact);
        expect(html()).toContain(expected.freshness);
        expect(html()).not.toMatch(/refresh failed|retry:dashboard/);
        hub.disconnect("a");
    },
);
