import { afterEach, describe, expect, it, vi } from "vitest";
import { fieldKey } from "../hooks/mod/state";
import { focuser, keyed } from "./public/dom.mjs";

afterEach(() => vi.unstubAllGlobals());

describe("keyed", () => {
    /** The selector the page looks `key` up with. */
    const asked = (key) => {
        vi.stubGlobal("CSS", { escape: (s) => s });
        return keyed({ querySelector: (selector) => selector }, key);
    };

    it("finds a field by the key the pane moves the focus with, which is not its bare id", () => {
        expect(asked(fieldKey("finder"))).toContain('[data-field="finder"]');
    });

    it("finds a press and a field by their own ids, and nothing without a key", () => {
        expect(asked("row:0")).toBe(
            '[data-press="row:0"], [data-field="row:0"]',
        );
        expect(asked(null)).toBeNull();
    });
});

describe("focuser", () => {
    /** A page that holds what `there` says, and the keys the focus went to. */
    const page = () => {
        vi.stubGlobal("CSS", { escape: (s) => s });
        const there = new Set();
        const went = [];
        let clock = 0;
        const root = {
            querySelector: (selector) => {
                const id = [...there].find((k) => selector.includes(`"${k}"`));
                return id === undefined ? null : { focus: () => went.push(id) };
            },
        };
        const focus = focuser(root, () => clock);
        return { focus, there, went, wait: (ms) => (clock += ms) };
    };

    it("goes at once to what is drawn, and only once", () => {
        const p = page();
        p.there.add("finder");
        p.focus.to("field:finder");
        p.focus.drawn();
        expect(p.went).toEqual(["finder"]);
    });

    it("waits for the frame that draws the field", () => {
        const p = page();
        p.focus.to("field:config-from");
        p.focus.drawn();
        expect(p.went).toEqual([]);
        p.there.add("config-from");
        p.focus.drawn();
        expect(p.went).toEqual(["config-from"]);
    });

    it("puts the caret after the text a field opens with", () => {
        vi.stubGlobal("CSS", { escape: (s) => s });
        const field = {
            value: "5000",
            focus: () => undefined,
            setSelectionRange: vi.fn(),
        };
        focuser({ querySelector: () => field }).to("field:config-value");
        expect(field.setSelectionRange).toHaveBeenCalledWith(4, 4);
    });

    it("gives up after a second, so it never takes the focus later", () => {
        const p = page();
        p.focus.to("field:config-from");
        p.wait(1001);
        p.there.add("config-from");
        p.focus.drawn();
        expect(p.went).toEqual([]);
    });
});
