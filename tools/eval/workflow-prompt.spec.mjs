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
