import fs from "node:fs";
import os from "node:os";
import path from "node:path";

import { afterEach, beforeEach, describe, expect, it } from "vitest";

import {
    REPOSITORY,
    indexRoute,
    repositoryLink,
    repositoryLinks,
} from "./links.mjs";

let root;
let docs;
let page;

beforeEach(() => {
    root = fs.mkdtempSync(path.join(os.tmpdir(), "knossos-stale-links-"));
    docs = path.join(root, "docs");
    fs.mkdirSync(path.join(docs, "guides"), { recursive: true });
    fs.mkdirSync(path.join(docs, "examples", "ci"), { recursive: true });
    fs.mkdirSync(path.join(docs, "section"), { recursive: true });
    fs.mkdirSync(path.join(root, "schemas"));
    fs.writeFileSync(path.join(docs, "README.md"), "# index\n");
    fs.writeFileSync(path.join(docs, "guides", "a.md"), "# a\n");
    fs.writeFileSync(path.join(docs, "guides", "b.md"), "# b\n");
    fs.writeFileSync(path.join(docs, "section", "index.md"), "# s\n");
    fs.writeFileSync(path.join(docs, "examples", "ci", "x.yml"), "x: 1\n");
    fs.writeFileSync(path.join(root, "schemas", "my file.json"), "{}\n");
    fs.writeFileSync(path.join(root, "README.md"), "# root\n");
    page = path.join(docs, "guides", "a.md");
});

afterEach(() => {
    fs.rmSync(root, { recursive: true, force: true });
});

describe("repositoryLink", () => {
    it("points a file outside docs/ at its blob URL, encoding the path", () => {
        expect(
            repositoryLink("../../schemas/my file.json", page, docs, "v1"),
        ).toBe(`${REPOSITORY}/blob/v1/schemas/my%20file.json`);
    });

    it("keeps an anchor and a query on the rewritten link", () => {
        expect(
            repositoryLink("../../README.md#install", page, docs, "main"),
        ).toBe(`${REPOSITORY}/blob/main/README.md#install`);
        expect(
            repositoryLink("../../schemas/my%20file.json?x=1", page, docs, "m"),
        ).toBe(`${REPOSITORY}/blob/m/schemas/my%20file.json?x=1`);
    });

    it("points a directory at its tree URL", () => {
        expect(repositoryLink("../../schemas", page, docs, "v1")).toBe(
            `${REPOSITORY}/tree/v1/schemas`,
        );
        expect(repositoryLink("../examples/ci", page, docs, "v1")).toBe(
            `${REPOSITORY}/tree/v1/docs/examples/ci`,
        );
    });

    it("points a non-page file inside docs/ at the repository", () => {
        expect(repositoryLink("../examples/ci/x.yml", page, docs, "v1")).toBe(
            `${REPOSITORY}/blob/v1/docs/examples/ci/x.yml`,
        );
    });

    it("leaves pages, page directories and same-page anchors to VitePress", () => {
        expect(repositoryLink("b.md", page, docs, "v1")).toBeNull();
        expect(repositoryLink("b.md#top", page, docs, "v1")).toBeNull();
        expect(repositoryLink("../section", page, docs, "v1")).toBeNull();
        expect(repositoryLink("#top", page, docs, "v1")).toBeNull();
        expect(repositoryLink("", page, docs, "v1")).toBeNull();
    });

    it("leaves external links alone", () => {
        for (const href of [
            "https://example.com/x",
            "mailto:a@b.c",
            "//cdn.example.com/x",
        ]) {
            expect(repositoryLink(href, page, docs, "v1")).toBeNull();
        }
    });

    it("keeps a missing target inside docs/ for VitePress to flag", () => {
        expect(repositoryLink("missing.md", page, docs, "v1")).toBeNull();
    });

    it("throws for a missing target outside docs/", () => {
        expect(() =>
            repositoryLink("../../nope/x.json", page, docs, "v1"),
        ).toThrow(/points outside docs\/ at a path that does not exist/);
    });
});

describe("indexRoute", () => {
    it("routes a link to docs/README.md to /all-pages and keeps the anchor", () => {
        expect(indexRoute("../README.md", page, docs)).toBe("/all-pages");
        expect(indexRoute("../README.md#x", page, docs)).toBe("/all-pages#x");
    });

    it("returns null for other links, anchors and external targets", () => {
        expect(indexRoute("b.md", page, docs)).toBeNull();
        expect(indexRoute("#x", page, docs)).toBeNull();
        expect(indexRoute("https://e.com/README.md", page, docs)).toBeNull();
    });
});

describe("repositoryLinks", () => {
    /** A markdown-it stand-in: one block holding the given link tokens. */
    function render(hrefs, env) {
        const tokens = hrefs.map((href) => {
            const attrs = new Map([["href", href]]);

            return {
                type: "link_open",
                attrGet: (name) => attrs.get(name) ?? null,
                attrSet: (name, value) => attrs.set(name, value),
                attrs,
            };
        });
        const text = { type: "text" };
        const plain = { type: "paragraph_open" };
        let rule;
        repositoryLinks({ docsDir: docs, ref: "v1" })({
            core: { ruler: { push: (_name, fn) => (rule = fn) } },
        });
        rule({
            env,
            tokens: [{ children: [text, ...tokens] }, plain],
        });

        return tokens.map((token) => token.attrs.get("href"));
    }

    it("rewrites each link of a page, by its real path", () => {
        expect(
            render(["../../README.md", "b.md", "../README.md"], {
                realPath: page,
            }),
        ).toEqual([`${REPOSITORY}/blob/v1/README.md`, "b.md", "/all-pages"]);
    });

    it("falls back to env.path when there is no realPath", () => {
        expect(render(["../../schemas"], { path: page })).toEqual([
            `${REPOSITORY}/tree/v1/schemas`,
        ]);
    });
});
