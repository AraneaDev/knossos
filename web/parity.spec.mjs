import { failedDashboard } from "../hooks/__tests__/recovery";
import { pressOrder } from "./public/app.mjs";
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

it.each([60, 100])("retry is reachable at narrow width (%i columns)", async (columns) => {
    const p = await failedDashboard();
    mod.session.host = "web";
    const hub = new Hub();
    hub.attach(p.io);
    const frames = [];
    hub.connect("a", { columns, rows: 30 }, (e) => frames.push(e));
    await vi.waitFor(() => expect(frames).toHaveLength(1));
    const html = () => drawRows(frames.at(-1).body).map((r) => r.html).join("");
    expect(html()).toMatch(/refresh failed.*13s/);
    const retry = html().match(/data-press="(retry:dashboard)"/)?.[1];
    expect(retry).toBe("retry:dashboard");
    expect(pressOrder(frames[0])).toContain(retry);
    await p.activate(retry);
    expect(p.ran("dashboard")).toHaveLength(2);
    hub.changed();
    await vi.waitFor(() => expect(frames).toHaveLength(2));
    expect(html()).not.toMatch(/refresh failed|Retry|Partial/);
    p.values.set("dashboard", { ...p.graph, freshness: { state: "stale" } });
    hub.changed();
    await vi.waitFor(() => expect(frames).toHaveLength(3));
    expect(pressOrder(frames[2])).toContain("refresh");
    hub.disconnect("a");
});
