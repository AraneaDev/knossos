import { expect, it } from "vitest";
import { experimentReply } from "./trial-graph.mjs";
const body = {
    schema_version: 2,
    answer: { state: "complete", reasons: [] },
    freshness: { state: "fresh" },
    presentation: { usages: { more: false } },
    data: {
        target: "A",
        usages: [
            {
                path: "src/A.php",
                start_line: 2,
                end_line: 2,
                source: "f",
                kind: "calls",
                confidence: "certain",
            },
        ],
        component_legend: { A: "x".repeat(200) },
    },
};
const result = {
    content: [{ type: "text", text: JSON.stringify(body) }],
    structuredContent: body,
};
it("only rewrites matching duplicate representations in the compact experiment", () => {
    const view = experimentReply("compact", "list_usages", result);
    expect(view.structuredContent.data.component_legend).toBeUndefined();
    expect(view.structuredContent.data.usages).toEqual(body.data.usages);
    expect(JSON.parse(view.content[0].text)).toEqual(view.structuredContent);
    expect(experimentReply("default", "list_usages", result)).toBe(result);
    expect(experimentReply(undefined, "list_usages", result)).toBe(result);
    expect(experimentReply("compact", "unknown", result)).toBe(result);
    for (const changed of [
        { isError: true },
        { content: [{ type: "text", text: "different" }] },
        { content: [...result.content, ...result.content] },
        { structuredContent: undefined },
    ]) {
        const original = { ...result, ...changed };
        expect(experimentReply("compact", "list_usages", original)).toBe(
            original,
        );
    }
});

it("passes through unresolved targets and incomplete result shapes", () => {
    for (const name of ["list_usages", "test_impact", "verify_test_doubles"]) {
        const missing = {
            ...body,
            answer: { state: "inconclusive", reasons: ["unmatched_target"] },
            data: { candidates: [] },
            summary: "No match",
        };
        const input = {
            structuredContent: missing,
            content: [{ type: "text", text: JSON.stringify(missing) }],
        };
        expect(experimentReply("compact", name, input)).toBe(input);
    }
});
