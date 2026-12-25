// The same answer contract goes to each arm. Only category names are public.
// Compare complete, role-specific claims in memory. Persist no model text.
import { topFiveRecall, workflowLabels } from "./workflows.mjs";
const location = ({ path, lines }) => path + ":" + lines[0];
function targets(task) {
    const e = workflowLabels(task);
    const tests = e.relevantTests;
    switch (task) {
        case "trace":
            return [
                {
                    directCalls: e.callers.map(location),
                    mockSetup: [
                        location(workflowLabels("select").mockEvidence),
                    ],
                },
            ];
        case "select":
            return [
                {
                    tests,
                    mockSetup: [location(e.mockEvidence)],
                    wiringOnly: e.wiringTests,
                },
            ];
        case "rename":
            return [
                { directCalls: e.callers.map(location), tests },
                {
                    brokenMock: [location(e.brokenMock)],
                    rerun: [e.brokenMock.path],
                },
            ];
        case "recover":
            return [
                {
                    unresolved: [e.unknownInput],
                    correction: [e.correctedPath],
                    leafWithoutTests: [e.leaf.path],
                    oneHopTests: [],
                    tests: e.deeperTests,
                },
            ];
        case "review":
            return [
                {
                    changedDependants: e.changedDependants,
                    historicalOnly: e.historicalOnly.map((h) => h.path),
                    tests,
                    staleAssertions: e.staleAssertions,
                },
            ];
    }
}
// Paired trials ask only for evidence the scorer can represent. Keep the
// original free-form prompts and their frozen baseline manifests intact.
const instructions = {
    trace: [
        "Find direct calls to App\\Price::cost, including tests, and separate mock setup. Give each invocation or configuration as path:line.",
    ],
    select: [
        "For a change to App\\Price::cost, rank behavioral tests by relevance. Separate wiring-only tests and mock setup. Give mock configuration as path:line.",
    ],
    rename: [
        "Before renaming App\\Price::cost, identify direct calls including tests as path:line. Rank behavioral tests to run by relevance, excluding mock and wiring setup.",
        "The harness renamed App\\Price::cost. Inspect the worktree for broken mock configuration. Give its location as path:line and the specific regression test file to rerun.",
    ],
    recover: [
        "Find impacted tests for src/Prices.php. Record unresolved input and try a corrected path. List one-hop tests separately from tests reached by a deeper search on the correction. Include src/Leaf.php in leafWithoutTests only if it reaches no tests.",
    ],
    review: [
        "Review HEAD against HEAD^ for pricing changes. Separate changed structural dependants from files that only change alongside pricing. Rank behavioral tests by relevance and identify test files with stale assertions.",
    ],
};
export function contract(task, index) {
    const shape = Object.fromEntries(
        Object.keys(targets(task)[index]).map((key) => [key, []]),
    );
    return [
        instructions[task][index],
        "Return only one JSON object with exactly these keys. Fill arrays with repository-relative PHP file paths, adding a colon and one line number only where requested. Leave absent findings empty. Set clean to true only to assert no impact or issue.",
        JSON.stringify({ ...shape, clean: false }),
    ].join("\n");
}
// Every nonempty category asserted by the fixture represents a finding.
// In particular an empty oneHopTests is expected and cannot be adverse.
export function score(task, answers) {
    let rejection;
    let unverified = false,
        missed = 0,
        falseClaims = 0,
        unsupportedClean = false,
        recall = null;
    for (const [index, expected] of targets(task).entries()) {
        let answer,
            parseFailed = false;
        try {
            answer = JSON.parse(answers[index]);
        } catch {
            parseFailed = true;
            answer = null;
        }
        const fields = Object.keys(expected);
        const invalidFields =
            typeof answer?.clean !== "boolean" ||
            Object.keys(answer).length !== fields.length + 1 ||
            !fields.every((k) => Array.isArray(answer[k]));
        if (
            invalidFields ||
            fields.some((k) =>
                answer[k].some(
                    (p) =>
                        typeof p !== "string" ||
                        !/^[a-zA-Z0-9_./-]+\.php(:[0-9]+)?$/.test(p),
                ),
            )
        ) {
            rejection ??= parseFailed
                ? "invalid-json"
                : invalidFields
                  ? "invalid-fields"
                  : "invalid-path";
            // Free prose may conceal an adverse assertion. Require manual review.
            unverified = true;
            unsupportedClean ||=
                answer?.clean === true ||
                (answer === null &&
                    /\b(clean|clear|safe|none|zero|no|nothing|unaffected|unbroken|0)\b/i.test(
                        answers[index]?.replace(/"clean"\s*:\s*false/g, "") ??
                            "",
                    ));
            continue;
        }
        if (answer.clean) {
            unsupportedClean = true;
            falseClaims++;
        }
        for (const [key, want] of Object.entries(expected)) {
            const got = answer[key];
            if (want.length && !got.length) {
                unsupportedClean = true;
                falseClaims++;
            }
            missed += want.filter((p) => !got.includes(p)).length;
            falseClaims += got.filter((p) => !want.includes(p)).length;
            if (key === "tests")
                recall = topFiveRecall(got, { relevantTests: want }).recall;
        }
    }
    if (unverified)
        return {
            success: 0,
            rejection,
            missed: null,
            falseClaims: null,
            recovery: null,
            recall: null,
            unsupportedClean,
            unverified,
        };
    const success = Number(!missed && !falseClaims);
    return {
        success,
        missed,
        falseClaims,
        recovery: task === "recover" ? success : null,
        recall,
        unsupportedClean,
        unverified: false,
    };
}

export function validScore(task, result) {
    const {
        success,
        missed,
        falseClaims,
        recovery,
        recall,
        unsupportedClean,
        unverified,
    } = result;
    if (
        typeof unsupportedClean !== "boolean" ||
        typeof unverified !== "boolean"
    )
        return false;
    if (
        result.rejection !== undefined &&
        (!unverified ||
            !["invalid-json", "invalid-fields", "invalid-path"].includes(
                result.rejection,
            ))
    )
        return false;
    if (unverified)
        return (
            success === 0 &&
            [missed, falseClaims, recovery, recall].every((x) => x === null)
        );
    const fields = targets(task);
    const max = fields.flatMap(Object.values).flat().length;
    const tests = fields[0].tests;
    return (
        Number.isSafeInteger(missed) &&
        missed >= 0 &&
        missed <= max &&
        Number.isSafeInteger(falseClaims) &&
        falseClaims >= Number(unsupportedClean) &&
        success === Number(!missed && !falseClaims) &&
        recovery === (task === "recover" ? success : null) &&
        (tests
            ? Number.isFinite(recall) &&
              recall >= 0 &&
              recall <= 1 &&
              Number.isInteger(recall * tests.length)
            : recall === null)
    );
}
