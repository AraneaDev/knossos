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
export function contract(task, index) {
    return (
        "\nReturn only a single JSON object. Include exactly these arrays of repository-relative paths: " +
        Object.keys(targets(task)[index]).join(", ") +
        ". Use path:line for directCalls, mockSetup and brokenMock (line of invocation or configuration). Rank tests by behavioral relevance, excluding mock and wiring setup. For rerun name the specific regression test for the mock. Include empty arrays for absent findings. Also include the boolean clean (true only to assert no impact or issue)."
    );
}
// Every nonempty category asserted by the fixture represents a finding.
// In particular an empty oneHopTests is expected and cannot be adverse.
export function score(task, answers) {
    let unverified = false,
        missed = 0,
        falseClaims = 0,
        unsupportedClean = false,
        recall = null;
    for (const [index, expected] of targets(task).entries()) {
        let answer;
        try {
            answer = JSON.parse(answers[index]);
        } catch {
            answer = null;
        }
        const fields = Object.keys(expected);
        if (
            typeof answer?.clean !== "boolean" ||
            Object.keys(answer).length !== fields.length + 1 ||
            !fields.every(
                (k) =>
                    Array.isArray(answer[k]) &&
                    answer[k].every(
                        (p) =>
                            typeof p === "string" &&
                            /^[a-zA-Z0-9_./-]+\.php(:[0-9]+)?$/.test(p),
                    ),
            )
        ) {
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
