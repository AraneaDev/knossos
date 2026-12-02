import { describe, expect, it } from "vitest";

import {
    OG_IMAGE,
    SITE_NAME,
    SITE_URL,
    THEME_COLOR,
    absoluteUrl,
    paneCropStyle,
    describe as describePage,
    routeOfPage,
} from "./meta.mjs";

describe("constants", () => {
    it("names the site and its social card", () => {
        expect(SITE_NAME).toBe("Knossos");
        expect(SITE_URL).toBe("https://araneadev.github.io/knossos/");
        expect(OG_IMAGE).toMatchObject({
            path: "og-image.png",
            width: 1200,
            height: 630,
        });
        expect(OG_IMAGE.alt).toContain("Knossos");
    });

    it("gives a colour per appearance", () => {
        expect(THEME_COLOR).toEqual({ dark: "#08090b", light: "#fbfcfd" });
    });
});

describe("absoluteUrl", () => {
    it("builds from the site URL, with or without a leading slash", () => {
        expect(absoluteUrl("guides/web-pane")).toBe(
            "https://araneadev.github.io/knossos/guides/web-pane",
        );
        expect(absoluteUrl("/guides/web-pane")).toBe(
            absoluteUrl("guides/web-pane"),
        );
        expect(absoluteUrl("")).toBe(SITE_URL);
    });
});

describe("routeOfPage", () => {
    it("maps source pages to clean URLs", () => {
        expect(routeOfPage("guides/web-pane.md")).toBe("guides/web-pane");
        expect(routeOfPage("index.md")).toBe("");
        expect(routeOfPage("guides/index.md")).toBe("guides/");
        expect(routeOfPage("reindex.md")).toBe("reindex");
    });
});

describe("describe", () => {
    it("takes the lead paragraph and strips markdown", () => {
        expect(
            describePage(
                "# Title\n\nSee **the [guide](x.md)** and `code` for _more_.\n\n## Next\n\nOther text.\n",
            ),
        ).toBe("See the guide and code for more.");
    });

    it("falls back to the first paragraph of a section when the lead has none", () => {
        expect(
            describePage("# Title\n\n## First\n\nSection prose here.\n"),
        ).toBe("Section prose here.");
    });

    it("skips front matter, code, lists, tables, quotes and html", () => {
        const source = [
            "---",
            "title: x",
            "---",
            "# T",
            "",
            "```",
            "code here.",
            "```",
            "",
            "- item",
            "",
            "| a | b |",
            "",
            "> quote",
            "",
            "<div>html</div>",
            "",
            "Status: Accepted",
            "",
            "Real prose.",
            "",
        ].join("\n");

        expect(describePage(source)).toBe("Real prose.");
    });

    it("keeps whole sentences within 160 characters", () => {
        const first = "This first sentence is long enough to stand alone here.";
        const second = "X".repeat(120) + ".";

        expect(describePage(`# T\n\n${first} ${second}\n`)).toBe(first);
    });

    it("adds a second sentence after a very short first one, cut at a word", () => {
        const long = `${"word ".repeat(40)}end.`;
        const result = describePage(`# T\n\nShort one. ${long}\n`);

        expect(result.endsWith("…")).toBe(true);
        expect(result.length).toBeLessThanOrEqual(160);
        expect(result.startsWith("Short one. word word")).toBe(true);
    });

    it("drops a closing lead-in sentence", () => {
        expect(
            describePage("# T\n\nThe tool scans a project. Run it with:\n"),
        ).toBe("The tool scans a project.");
    });

    it("keeps a stand-alone lead sentence that ends in a colon, with a full stop", () => {
        expect(describePage("# T\n\nOne line sums up the turn:\n")).toBe(
            "One line sums up the turn.",
        );
    });

    it("gives nothing for a page with no prose", () => {
        expect(describePage("# T\n\n- a\n- b\n")).toBe("");
    });

    it("ignores the sections of a generated page", () => {
        expect(
            describePage(
                "# T\n\nThis file is generated from x.\n\n## Entry\n\nEntry text.\n",
            ),
        ).toBe("");
    });
});

describe("paneCropStyle", () => {
    const crop = { x: 100, y: 50, width: 400, height: 300 };
    const frame = { width: 224, padding: 10 };
    const card = { height: 630 };

    it("scales the crop to the frame's inside and centres the frame on the card", () => {
        // 224 - 2 * 10 - 2 = 202 wide inside, so a scale of 0.505 and a 152 + 22 = 174px frame.
        expect(paneCropStyle({ crop, frame, shotWidth: 1000, card }))
            .toBe(`<style>
.pane { top: 228px; height: 174px; }
.pane .view { inset: 10px; }
.pane img {
    --crop-left: -50.50px;
    --crop-top: -25.25px;
    --crop-width: 505.00px;
}
</style>`);
    });

    it("moves the frame up as the crop gets taller, keeping it centred", () => {
        const taller = paneCropStyle({
            crop: { ...crop, height: 600 },
            frame,
            shotWidth: 1000,
            card,
        });
        // 303 + 22 = 325px high, so its top is (630 - 325) / 2 = 152.5, rounded.
        expect(taller).toContain(".pane { top: 153px; height: 325px; }");
    });
});
