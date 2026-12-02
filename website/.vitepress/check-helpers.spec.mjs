import { Buffer } from "node:buffer";
import { spawnSync } from "node:child_process";
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import os from "node:os";
import path from "node:path";
import { fileURLToPath, URL } from "node:url";

import { afterEach, beforeEach, describe, expect, it } from "vitest";

import {
    builtFile,
    htmlFilesUnder,
    idIndex,
    metaOf,
    pngSize,
    prose,
    unescape,
} from "./check-helpers.mjs";

const checkScript = fileURLToPath(new URL("../check.mjs", import.meta.url));

let root;

function put(relative, value) {
    const full = path.join(root, relative);
    mkdirSync(path.dirname(full), { recursive: true });
    writeFileSync(full, value);
    return full;
}

beforeEach(() => {
    root = mkdtempSync(path.join(os.tmpdir(), "check-helpers-"));
});

afterEach(() => {
    rmSync(root, { recursive: true, force: true });
});

describe("builtFile", () => {
    it("builds the index from README.md to all-pages.html", () => {
        expect(builtFile("/d", "README.md")).toBe("/d/all-pages.html");
    });

    it("maps a page to its html file, keeping its directory", () => {
        expect(builtFile("/d", "reference/tools.md")).toBe(
            "/d/reference/tools.html",
        );
    });

    it("only rewrites a trailing .md", () => {
        expect(builtFile("/d", "a.md.md")).toBe("/d/a.md.html");
    });
});

describe("prose", () => {
    it("drops a fenced block and keeps the text around it", () => {
        expect(prose("a [x](y)\n```sh\n[z](w)\n```\nb\n")).toBe(
            "a [x](y)\n\nb\n",
        );
    });

    it("keeps the prose between two fenced blocks", () => {
        expect(prose("```\na\n```\nkeep\n```\nb\n```\n")).toBe("\nkeep\n\n");
    });

    it("closes a fence only with the same marker, longer fences included", () => {
        const source = "````\n```\n[in](x)\n```\n````\n[out](y)\n";
        expect(prose(source)).toBe("\n[out](y)\n");
    });

    it("handles tilde fences and leaves an unclosed fence alone", () => {
        expect(prose("~~~\n[a](b)\n~~~\nz\n")).toBe("\nz\n");
        expect(prose("```\n[a](b)\n")).toBe("```\n[a](b)\n");
    });
});

describe("htmlFilesUnder", () => {
    it("lists html files at any depth, skipping the assets directory and other files", () => {
        const index = put("index.html", "");
        const nested = put("a/b/page.html", "");
        put("assets/skip.html", "");
        put("sitemap.xml", "");
        put("a/readme.txt", "");
        expect(htmlFilesUnder(root).sort()).toEqual([nested, index].sort());
    });

    it("skips only the top-level assets directory", () => {
        const deep = put("a/assets/keep.html", "");
        expect(htmlFilesUnder(root)).toEqual([deep]);
    });

    it("throws when the directory is missing", () => {
        expect(() => htmlFilesUnder(path.join(root, "nope"))).toThrow(/ENOENT/);
    });
});

describe("idIndex", () => {
    it("gives the ids of a file and reads it once", () => {
        const file = put(
            "p.html",
            '<h2 id="one">x</h2><p id="two">y</p><a href="#z">',
        );
        const idsOf = idIndex();
        const first = idsOf(file);
        expect([...first].sort()).toEqual(["one", "two"]);
        writeFileSync(file, '<h2 id="changed">');
        expect(idsOf(file)).toBe(first);
    });

    it("keeps each file's ids apart, and ignores attributes merely ending in id", () => {
        const a = put("a.html", '<p id="a1"><i data-id="no">');
        const b = put("b.html", "<p>none</p>");
        const idsOf = idIndex();
        expect([...idsOf(a)]).toEqual(["a1"]);
        expect(idsOf(b).size).toBe(0);
    });
});

describe("unescape", () => {
    it("reverses the five entities the build writes", () => {
        expect(unescape("&lt;a href=&quot;x&quot;&gt; &amp; it&#39;s")).toBe(
            '<a href="x"> & it\'s',
        );
    });

    it("decodes &amp; last, so an escaped entity stays itself", () => {
        expect(unescape("&amp;lt;")).toBe("&lt;");
    });
});

describe("metaOf", () => {
    const built =
        '<meta name="description" content="A &amp; B"><meta property="og:image" content="u1"><meta property="og:image" content="u2"><meta name="other" content="o">';

    it("returns every matching tag's unescaped content, in order", () => {
        expect(metaOf(built, "property", "og:image")).toEqual(["u1", "u2"]);
        expect(metaOf(built, "name", "description")).toEqual(["A & B"]);
    });

    it("returns nothing for an absent tag or the wrong key", () => {
        expect(metaOf(built, "name", "og:image")).toEqual([]);
        expect(metaOf(built, "name", "missing")).toEqual([]);
    });
});

describe("pngSize", () => {
    function png(width, height) {
        const bytes = Buffer.alloc(24);
        Buffer.from([0x89, 0x50, 0x4e, 0x47]).copy(bytes);
        bytes.writeUInt32BE(width, 16);
        bytes.writeUInt32BE(height, 20);
        return bytes;
    }

    it("reads the width and height from the header", () => {
        const file = put("c.png", png(1200, 630));
        expect(pngSize(file)).toEqual({ width: 1200, height: 630 });
    });

    it("is null for a file that is not a PNG", () => {
        expect(pngSize(put("c.jpg", Buffer.alloc(24, 1)))).toBeNull();
        expect(
            pngSize(put("t.txt", "plain text file, long enough")),
        ).toBeNull();
    });
});

describe("check.mjs", () => {
    const run = (dist) =>
        spawnSync(process.execPath, [checkScript, `--dist=${dist}`], {
            encoding: "utf8",
            env: { ...process.env, KNOSSOS_DOCS_REF: "" },
        });

    it("exits 2 and asks for a build when the dist is missing", () => {
        const result = run(path.join(root, "nope"));
        expect(result.status).toBe(2);
        expect(result.stderr).toContain("run npm run build first");
    });

    it("exits 1 and names each page the build lacks when the dist is empty", () => {
        mkdirSync(path.join(root, "assets"));
        const result = run(root);
        expect(result.status).toBe(1);
        expect(result.stderr).toMatch(/not built \(.*\.html is missing\)/);
        expect(result.stderr).toContain("no local search index");
    });
});
