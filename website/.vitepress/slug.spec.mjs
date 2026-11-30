import { describe, expect, it } from "vitest";

import { githubSlug } from "./slug.mjs";

describe("githubSlug", () => {
    it("lower-cases and turns each space into a hyphen", () => {
        expect(githubSlug("One File's Context")).toBe("one-files-context");
    });

    it("drops punctuation but keeps hyphens and underscores", () => {
        expect(githubSlug("`file_context` (v2): a-b!")).toBe(
            "file_context-v2-a-b",
        );
    });

    it("keeps letters and numbers of any script", () => {
        expect(githubSlug("Über Café 2")).toBe("über-café-2");
        expect(githubSlug("日本語 ガイド")).toBe("日本語-ガイド");
    });

    it("keeps a combining mark", () => {
        expect(githubSlug("é")).toBe("é");
    });

    it("turns a doubled space into two hyphens, as GitHub does", () => {
        expect(githubSlug("a  b")).toBe("a--b");
    });

    it("leaves an emoji out", () => {
        expect(githubSlug("Hello 🚀 World")).toBe("hello--world");
    });

    // tools/documentation-check.php applies the same rule (letters, combining
    // marks, numbers, `_`, space, `-`); these are shared cases.
    it.each([
        ["Get started", "get-started"],
        ["What's new?", "whats-new"],
        ["snake_case_name", "snake_case_name"],
        ["A & B", "a--b"],
        ["Über", "über"],
        ["Cafe\u0301 Guide", "cafe\u0301-guide"],
    ])("agrees with the PHP rule on %s", (text, slug) => {
        expect(githubSlug(text)).toBe(slug);
    });
});
