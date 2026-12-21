import { it, expect } from "vitest";
import { scan } from "./support/test-case-facts.mjs";

it.each(["utf8", "utf16le"])(
    "reports %s call end bytes for nested calls and constructors",
    (encoding) => {
        const source =
            "\uFEFF// 🌿\r\nclass Box {}\r\nfunction f(x: number){return x}\r\n" +
            'function g(){const v="🌿";f(f(1));f(\r\n 2);new Box();new Box()}';
        const bytes = Buffer.from(source, encoding);
        const file = scan({ "box.ts": bytes });
        const ends = file.edges
            .filter((edge) => ["calls", "constructs"].includes(edge.kind))
            .map((edge) => edge.attributes._call_end)
            .sort((a, b) => a - b);
        expect(ends).toEqual(
            [...bytes]
                .flatMap((byte, i) =>
                    byte === 41 ? [encoding === "utf8" ? i : i + 1] : [],
                )
                .slice(2),
        );
    },
);

it("measures original component text before virtual rewrites", () => {
    const source =
        '<template>🌿</template>\n<script setup lang="ts">function f(){} f(); f()</script>';
    const { edges } = scan({ "box.vue": source }, () => true);
    expect(
        edges
            .filter((edge) => edge.kind === "calls")
            .map((edge) => edge.attributes._call_end),
    ).toEqual([
        Buffer.from(source).indexOf("f();") + 2,
        Buffer.from(source).lastIndexOf("f()") + 2,
    ]);
});

it("positions inferred calls at the invocation, including parentheses", () => {
    const source =
        "export function g({cb}){cb();(cb)()} export function h(){g({cb(){return 1}})}";
    const { edges } = scan({ "box.ts": source });
    expect(
        edges
            .filter((edge) => edge.attributes.inferred_from === "call_argument")
            .map((edge) => edge.attributes._call_end),
    ).toEqual([source.indexOf("cb();") + 3, source.indexOf("(cb)()") + 5]);
});

it("keeps calls without invented offsets after malformed UTF-8", () => {
    const source = Buffer.from("// é\nfunction f(){} f(); f()", "latin1");
    const { edges } = scan({ "box.ts": source });
    const calls = edges.filter((edge) => edge.kind === "calls");
    expect(calls).toHaveLength(2);
    for (const call of calls)
        expect(call.attributes).not.toHaveProperty("_call_end");
});

it("distinguishes a builder declaration from explicit calls", () => {
    const source =
        "export const select = (() => { function inner() { return 1; } inner(); inner(); return inner; })();";
    const { edges } = scan({ "builder.ts": source });
    expect(
        edges.filter((edge) => edge.kind === "calls").map((e) => e.attributes),
    ).toEqual([{ _call_inferred: true }, { _call_end: 68 }, { _call_end: 77 }]);
});
