const mix = { "two-hop": 8, direct: 4, impact: 4 };
function requireCase(ok) {
    if (!ok) throw Error("Invalid dependency benchmark cases");
}
function validId(id) {
    return typeof id === "string" && /^[a-z0-9][a-z0-9_-]*$/.test(id);
}
// Pins come from the verified source checkouts, independently of the answer file.
export function validateCases(cases, pins, { full = false } = {}) {
    requireCase(Array.isArray(cases) && cases.length > 0);
    const ids = new Set(),
        prompts = new Set();
    for (const {
        id,
        repo,
        commit,
        kind,
        prompt,
        expected,
        excluded,
    } of cases) {
        requireCase(
            validId(id) &&
                !ids.has(id) &&
                validId(repo) &&
                Object.hasOwn(pins, repo) &&
                pins[repo] === commit &&
                typeof commit === "string" &&
                /^[a-f0-9]{40}$/.test(commit),
        );
        ids.add(id);
        requireCase(
            typeof kind === "string" &&
                Object.hasOwn(mix, kind) &&
                typeof prompt === "string",
        );
        const key = prompt.trim().toLowerCase().replace(/\s+/g, " ");
        requireCase(key && !prompts.has(key));
        prompts.add(key);
        for (const facts of [expected, excluded]) {
            requireCase(Array.isArray(facts) && facts.length);
            if (kind === "impact")
                requireCase(new Set(facts).size === facts.length);
            for (const fact of facts) {
                requireCase(typeof fact === "string");
                const [path, line, ...extra] = fact.split(":");
                requireCase(
                    !extra.length &&
                        path
                            .split("/")
                            .every(
                                (p) =>
                                    /^[\w.-]+$/.test(p) &&
                                    p !== "." &&
                                    p !== "..",
                            ),
                );
                requireCase(
                    kind === "impact"
                        ? line === undefined
                        : /^[1-9]\d*$/.test(line) &&
                              Number.isSafeInteger(Number(line)),
                );
                requireCase(!key.includes(path.toLowerCase()));
            }
        }
        requireCase(expected.every((f) => !excluded.includes(f)));
    }
    if (full) {
        requireCase(new Set(cases.map((c) => c.repo)).size >= 3);
        for (const [kind, count] of Object.entries(mix))
            requireCase(cases.filter((c) => c.kind === kind).length === count);
    }
    return cases;
}
