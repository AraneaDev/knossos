import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";

import { afterEach, beforeEach, describe, expect, it } from "vitest";

import {
    SCRATCH_DIRECTORIES,
    allPages,
    brokenIndexLinks,
    readIndex,
    routeOf,
    sidebarOf,
    unlistedPages,
} from "./navigation.mjs";

const README = [
    "# Docs",
    "",
    "## Get started",
    "",
    "- [Install](get-started/install.md): how.",
    "- [Install, step two](get-started/install.md#two)",
    "- not a link item",
    "",
    "## Reference",
    "",
    "```md",
    "## Fenced heading",
    "- [Fenced](fenced.md)",
    "```",
    "",
    "- [Examples](examples/)",
    "- [Missing](gone.md)",
    "",
    "## Empty group",
    "",
].join("\n");

let docs;

function write(relative, text = "# page\n") {
    const full = path.join(docs, relative);
    fs.mkdirSync(path.dirname(full), { recursive: true });
    fs.writeFileSync(full, text);
}

beforeEach(() => {
    docs = fs.mkdtempSync(path.join(os.tmpdir(), "knossos-stale-nav-"));
    write("README.md", README);
    write("index.md");
    write("get-started/install.md");
    write("examples/readme.md");
    write("orphan.md");
    write("superpowers/plan.md");
    write("audits/x.md");
});

afterEach(() => {
    fs.rmSync(docs, { recursive: true, force: true });
});

describe("allPages", () => {
    it("lists Markdown pages sorted, with forward slashes, without scratch directories", () => {
        expect(allPages(docs)).toEqual([
            "README.md",
            "examples/readme.md",
            "get-started/install.md",
            "index.md",
            "orphan.md",
        ]);
        expect(SCRATCH_DIRECTORIES).toEqual(["superpowers", "audits"]);
    });
});

describe("readIndex", () => {
    it("reads the groups, the links that start an item, and the page each names", () => {
        expect(readIndex(docs)).toEqual([
            {
                title: "Get started",
                items: [
                    {
                        text: "Install",
                        link: "get-started/install.md",
                        page: "get-started/install.md",
                    },
                    {
                        text: "Install, step two",
                        link: "get-started/install.md#two",
                        page: "get-started/install.md",
                    },
                ],
            },
            {
                title: "Reference",
                items: [
                    {
                        text: "Examples",
                        link: "examples/",
                        page: null,
                    },
                    { text: "Missing", link: "gone.md", page: "gone.md" },
                ],
            },
        ]);
    });
});

describe("unlistedPages and brokenIndexLinks", () => {
    it("names a page the index does not link to, but not index.md or README.md", () => {
        const groups = readIndex(docs);

        expect(unlistedPages(docs, groups)).toEqual([
            "examples/readme.md",
            "orphan.md",
        ]);
    });

    it("names a link to a page that does not exist", () => {
        expect(brokenIndexLinks(docs, readIndex(docs))).toEqual(["gone.md"]);
    });
});

describe("routeOf", () => {
    it("maps pages to site routes", () => {
        expect(routeOf("a/b.md")).toBe("/a/b");
        expect(routeOf("a/index.md")).toBe("/a/");
        expect(routeOf("index.md")).toBe("/");
    });
});

describe("sidebarOf", () => {
    it("builds one collapsed group per heading, placing a page once", () => {
        expect(sidebarOf(readIndex(docs), "https://gh/tree/v1")).toEqual([
            {
                text: "Get started",
                collapsed: true,
                items: [{ text: "Install", link: "/get-started/install" }],
            },
            {
                text: "Reference",
                collapsed: true,
                items: [
                    {
                        text: "Examples",
                        link: "https://gh/tree/v1/docs/examples/",
                    },
                    { text: "Missing", link: "/gone" },
                ],
            },
        ]);
    });

    it("leaves out a group whose pages were all placed earlier", () => {
        const item = { text: "A", link: "a.md", page: "a.md" };
        const sidebar = sidebarOf(
            [
                { title: "One", items: [item] },
                { title: "Two", items: [item] },
            ],
            "t",
        );

        expect(sidebar.map((group) => group.text)).toEqual(["One"]);
    });
});

describe("the real docs/ tree", () => {
    // Mirrors tests/phpunit/Cli/DocumentationIndexTest.php, which asserts the same from PHP.
    const real = fileURLToPath(new URL("../../docs", import.meta.url));

    it("lists exactly the pages that exist, with no broken link", () => {
        const groups = readIndex(real);

        expect(unlistedPages(real, groups)).toEqual([]);
        expect(brokenIndexLinks(real, groups)).toEqual([]);
        const titles = groups.map((group) => group.title);
        for (const title of [
            "Get started",
            "Claude Code",
            "Guides",
            "Reference",
        ]) {
            expect(titles).toContain(title);
        }
    });
});
