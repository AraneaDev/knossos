import { createHmac } from "node:crypto";
import { setTimeout as sleep } from "node:timers/promises";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import * as draw from "./public/draw.mjs";
import * as dom from "./public/dom.mjs";
import { start as startPage } from "./public/app.mjs";

// The server makes place.mjs from the hooks module's own file, so it is not in web/public.
// The page's real cell measure and row patcher need layout; the rest of dom.mjs stays real.
const modules = {
    "draw.mjs": draw,
    "place.mjs": { cardPlace: () => ({ row: 0, column: 0 }) },
    "dom.mjs": {
        ...dom,
        cellOf: () => ({ width: 10, height: 20 }),
        patcher: () => () => {},
    },
};
const start = () => startPage(async (file) => modules[file]);

const TOKEN = "t/ok&1";

/** An element that keeps what the page sets on it and listens to nothing. */
const element = (extra = {}) => ({
    children: [],
    classList: { contains: () => false, toggle() {} },
    append(...nodes) {
        this.children.push(...nodes);
    },
    addEventListener() {},
    querySelector: () => element(),
    ...extra,
});

/** A document with only what `start` reaches, and the links it adds to its head. */
function fakeDocument() {
    const ids = {
        "brand-icon": element(),
        "brand-version": element({ hidden: true }),
        view: element({ clientWidth: 100, clientHeight: 200 }),
        cards: element(),
        toasts: element(),
    };
    const favicon = element({ type: "", href: "data:," });
    return {
        ids,
        favicon,
        title: "Knossos",
        head: element(),
        documentElement: { style: { setProperty() {} } },
        createElement: () => element(),
        getElementById: (id) => ids[id],
        querySelector: (selector) =>
            selector === 'link[rel="icon"]' ? favicon : null,
        addEventListener() {},
    };
}

/** What the server answers: the proof of this port for the challenge it was sent, and the version file. */
function fakeServer({ version = "1.2.3\n", prove = true } = {}) {
    const asked = [];
    const fetch = async (url, init) => {
        asked.push(url);
        if (url === "/") {
            const challenge = init.headers["x-knossos-challenge"];
            const proof = prove
                ? createHmac("sha256", TOKEN)
                      .update(`knossos-pane:${challenge}:80`)
                      .digest("hex")
                : "0".repeat(64);
            return { headers: { get: () => proof } };
        }
        if (url.startsWith("/static/version.txt")) {
            return version === null
                ? { ok: false, text: async () => "" }
                : { ok: true, text: async () => version };
        }
        return { ok: false };
    };
    return { asked, fetch };
}

/** An event stream that records the address it was opened on. */
class Source {
    static opened = [];
    constructor(url) {
        this.url = url;
        Source.opened.push(this);
    }
    close() {}
}

/** Lets `start`'s pending promises run to the end. */
const settle = () => sleep(20);

let doc;
let server;
const globalsSet = (hash = "", search = `?t=${encodeURIComponent(TOKEN)}`) => {
    doc = fakeDocument();
    vi.stubGlobal("document", doc);
    vi.stubGlobal("location", { search, hash, port: "" });
    vi.stubGlobal("fetch", server.fetch);
    vi.stubGlobal("EventSource", Source);
    vi.stubGlobal("sessionStorage", { getItem: () => null, setItem() {} });
    vi.stubGlobal("matchMedia", () => ({
        matches: true,
        addEventListener() {},
    }));
    vi.stubGlobal("window", { addEventListener() {} });
};

/** Runs `start`, loading the stylesheet it adds as soon as it is added. */
async function started() {
    const running = start();
    doc.head.children.find((link) => link.rel === "stylesheet").onload();
    await running;
    await settle();
}

beforeEach(() => {
    Source.opened = [];
    server = fakeServer();
});
afterEach(() => vi.unstubAllGlobals());

describe("start", () => {
    it("carries the page's token on every file it asks for", async () => {
        globalsSet();
        await started();
        const encoded = encodeURIComponent(TOKEN);
        expect(doc.favicon.type).toBe("image/svg+xml");
        expect(doc.favicon.href).toBe(`/static/icon.svg?t=${encoded}`);
        expect(doc.ids["brand-icon"].src).toBe(`/static/icon.svg?t=${encoded}`);
        const links = Object.fromEntries(
            doc.head.children.map((link) => [link.rel, link.href]),
        );
        expect(links.stylesheet).toBe(`/static/style.css?t=${encoded}`);
        expect(links.manifest).toBe(`/manifest.webmanifest?t=${encoded}`);
        expect(server.asked).toContain(`/static/version.txt?t=${encoded}`);
    });

    it("shows the host's version once it has a well-formed one", async () => {
        globalsSet();
        await started();
        expect(doc.ids["brand-version"].textContent).toBe("v1.2.3");
        expect(doc.ids["brand-version"].hidden).toBe(false);
        expect(doc.title).toBe("Knossos - Architecture Explorer");
    });

    it.each([
        ["something that is not a version", "<html>oops</html>"],
        ["an empty file", ""],
        ["a missing file (an older host)", null],
    ])("leaves the version hidden for %s", async (_, version) => {
        server = fakeServer({ version });
        globalsSet();
        await started();
        expect(doc.ids["brand-version"].hidden).toBe(true);
        expect(doc.ids["brand-version"].textContent).toBeUndefined();
        expect(doc.title).toBe("Knossos");
    });

    it("rejects when the stylesheet cannot be loaded, and opens no stream", async () => {
        globalsSet();
        const running = start();
        const failed = expect(running).rejects.toThrow(
            "Could not load the interface stylesheet",
        );
        doc.head.children.find((link) => link.rel === "stylesheet").onerror();
        await failed;
        expect(Source.opened).toEqual([]);
    });

    it("opens the pane's event stream with the token, once the server proves itself", async () => {
        globalsSet();
        await started();
        expect(Source.opened).toHaveLength(1);
        const url = new URL(Source.opened[0].url, "http://pane.test");
        expect(url.pathname).toBe("/events");
        expect(url.searchParams.get("t")).toBe(TOKEN);
        expect(url.searchParams.get("cols")).toBe("10");
        expect(url.searchParams.get("rows")).toBe("10");
        expect(url.searchParams.get("theme")).toBe("light");
        expect(url.searchParams.get("id")).toMatch(/^[0-9a-f-]{36}$/);
    });

    it("sends the token nowhere when the server at the address cannot prove itself", async () => {
        server = fakeServer({ prove: false });
        globalsSet();
        await started();
        expect(Source.opened).toEqual([]);
    });

    it("draws the pane for a hash naming no view it knows", async () => {
        globalsSet("#/nothing");
        await started();
        expect(Source.opened).toHaveLength(1);
    });
});
