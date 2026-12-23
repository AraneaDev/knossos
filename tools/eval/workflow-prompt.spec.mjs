import { expect, it } from "vitest";
import { contract, score } from "./workflow-score.mjs";

it.each([
    ["trace", 0, ["directCalls", "mockSetup"]],
    ["select", 0, ["tests", "mockSetup", "wiringOnly"]],
    ["rename", 0, ["directCalls", "tests"]],
    ["rename", 1, ["brokenMock", "rerun"]],
    [
        "recover",
        0,
        [
            "unresolved",
            "correction",
            "leafWithoutTests",
            "oneHopTests",
            "tests",
        ],
    ],
    [
        "review",
        0,
        ["changedDependants", "historicalOnly", "tests", "staleAssertions"],
    ],
])(
    "gives %s turn %i a task-specific, parseable answer shape",
    (task, index, fields) => {
        const prompt = contract(task, index);
        expect(prompt).not.toMatch(/explain|line range|\bundefined\b/i);
        const example = JSON.parse(prompt.split("\n").at(-1));
        expect(example).toEqual({
            ...Object.fromEntries(fields.map((k) => [k, []])),
            clean: false,
        });
        const answers =
            task === "rename"
                ? [0, 1].map((i) => contract(task, i).split("\n").at(-1))
                : [JSON.stringify(example)];
        expect(score(task, answers)).toMatchObject({
            unverified: false,
            success: 0,
        });
        expect(prompt).not.toMatch(
            /PriceMockTest|DeepTest|CartTest|PriceTest|QuoteTest/,
        );
    },
);

it.each([
    ["private response", "invalid-json"],
    ['{"clean":false}', "invalid-fields"],
    [
        '{"clean":false,"directCalls":["private data"],"mockSetup":[]}',
        "invalid-path",
    ],
])(
    "classifies rejected answers without retaining text (%#)",
    (text, reason) => {
        const outcome = score("trace", [text]);
        expect(outcome).toMatchObject({
            unverified: true,
            success: 0,
            rejection: reason,
        });
        expect(JSON.stringify(outcome)).not.toContain("private");
    },
);

import { checkedTrace } from "./workflow-trace.mjs";
const name = "mcp__knossos__inspect_change";
function optionalTrace({
    optionalBound = true,
    status = "connected",
    graph,
    failed = false,
    native = true,
} = {}) {
    const init = {
        type: "system",
        subtype: "init",
        session_id: "s1",
        plugins: [],
        tools: ["Read", name],
        mcp_servers: [{ name: "knossos", status }],
    };
    const events = [init];
    function use(id, tool, result, is_error) {
        events.push(
            {
                type: "assistant",
                message: {
                    model: "m",
                    content: [{ type: "tool_use", id, name: tool, input: {} }],
                },
            },
            {
                type: "user",
                message: {
                    content: [
                        {
                            type: "tool_result",
                            tool_use_id: id,
                            content: result,
                            is_error,
                        },
                    ],
                },
            },
        );
    }
    if (native) use("read", "Read", "file contents", false);
    if (graph) use("graph", name, JSON.stringify(graph), failed);
    events.push({ type: "result" });
    return checkedTrace(events, init, {
        model: "m",
        project: "p",
        boundSnapshot: "s",
        optionalBound,
    });
}
it("accepts verified native evidence with optional connected Knossos", () => {
    expect(optionalTrace()).toMatch(/^[a-f0-9]{64}$/);
    expect(optionalTrace({ status: "failed" })).toBeNull();
    expect(optionalTrace({ optionalBound: false })).toBeNull();
    expect(optionalTrace({ native: false })).toBeNull();
});
it("never hides an invalid graph result behind successful native evidence", () => {
    const graph = {
        project_id: "p",
        snapshot_id: "s",
        callers: { state: "complete" },
    };
    expect(optionalTrace({ graph, native: false })).toBeTruthy();
    expect(optionalTrace({ graph, failed: true })).toBeNull();
    expect(
        optionalTrace({ graph: { ...graph, snapshot_id: "old" } }),
    ).toBeNull();
});
